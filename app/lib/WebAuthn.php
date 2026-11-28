<?php
/**
 * Passkeys (WebAuthn) without external libraries.
 *
 * Supports ES256 (ECDSA P-256, alg -7) and RS256 (RSA PKCS#1 v1.5, alg -257),
 * which covers every mainstream passkey provider (Apple, Google, Microsoft,
 * 1Password, Bitwarden, security keys). Attestation is not requested
 * ("none"), so only the signature, challenge, origin, RP ID and flags matter.
 *
 * Challenges live in the PHP session for 5 minutes and are single-use.
 */
declare(strict_types=1);

defined('APP_ROOT') || exit;

final class WebAuthnException extends RuntimeException
{
}

final class WebAuthn
{
    private const CHALLENGE_TTL = 300;

    /* ---------------------------------------------------------------- utils */

    public static function b64uEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]*={0,2}$/', $s)) {
            throw new WebAuthnException('Invalid encoding.');
        }
        $out = base64_decode(strtr(rtrim($s, '='), '-_', '+/') . str_repeat('=', (4 - strlen(rtrim($s, '=')) % 4) % 4), true);
        if ($out === false) {
            throw new WebAuthnException('Invalid encoding.');
        }
        return $out;
    }

    /** Expected origin, e.g. https://inventory.example.com (from base_url, else the request). */
    public static function origin(): string
    {
        $configured = rtrim((string) config('base_url', ''), '/');
        if ($configured !== '') {
            $p = parse_url($configured);
            if (!empty($p['scheme']) && !empty($p['host'])) {
                return strtolower($p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
            }
        }
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if (!preg_match('/^[a-z0-9.\-]+(:\d+)?$|^\[[0-9a-f:]+\](:\d+)?$/', $host)) {
            $host = 'localhost';
        }
        return (is_https() ? 'https' : 'http') . '://' . $host;
    }

    /** Relying-party ID: the origin's host name without port. */
    public static function rpId(): string
    {
        return (string) parse_url(self::origin(), PHP_URL_HOST);
    }

    private static function newChallenge(string $purpose, array $extra = []): string
    {
        $challenge = random_bytes(32);
        $_SESSION['webauthn'] = ['purpose' => $purpose, 'challenge' => self::b64uEncode($challenge), 'expires' => time() + self::CHALLENGE_TTL] + $extra;
        return self::b64uEncode($challenge);
    }

    /** Fetch and consume the pending challenge for $purpose. */
    private static function takeChallenge(string $purpose): array
    {
        $c = $_SESSION['webauthn'] ?? null;
        unset($_SESSION['webauthn']);
        if (!is_array($c) || ($c['purpose'] ?? '') !== $purpose || (int) ($c['expires'] ?? 0) < time()) {
            throw new WebAuthnException('This passkey request has expired. Please try again.');
        }
        return $c;
    }

    /* ------------------------------------------------------- registration */

    /** Options for navigator.credentials.create() (binary fields base64url-encoded). */
    public static function registrationOptions(array $user, string $userHandle, array $existingCredentialIds): array
    {
        $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        return [
            'challenge' => self::newChallenge('register', ['user_id' => (int) $user['id']]),
            'rp'        => ['name' => (string) setting('business.name', 'RMS'), 'id' => self::rpId()],
            'user'      => ['id' => self::b64uEncode($userHandle), 'name' => (string) $user['email'], 'displayName' => $name ?: (string) $user['email']],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'timeout'   => 120000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'required'],
            'excludeCredentials' => array_map(fn ($id) => ['type' => 'public-key', 'id' => $id], $existingCredentialIds),
        ];
    }

    /**
     * Verify a registration response.
     * Returns ['credential_id' => base64url, 'public_key' => PEM, 'sign_count' => int].
     */
    public static function verifyRegistration(int $userId, string $clientDataJson, string $attestationObject): array
    {
        $pending = self::takeChallenge('register');
        if ((int) ($pending['user_id'] ?? 0) !== $userId) {
            throw new WebAuthnException('This passkey request does not belong to you.');
        }
        self::checkClientData($clientDataJson, 'webauthn.create', (string) $pending['challenge']);

        $att = Cbor::decode($attestationObject);
        if (!is_array($att) || !isset($att['authData']) || !is_string($att['authData'])) {
            throw new WebAuthnException('Malformed attestation.');
        }
        $auth = self::parseAuthData($att['authData']);
        if (!($auth['flags'] & 0x40) || $auth['credential_id'] === null) {
            throw new WebAuthnException('The authenticator did not return a credential.');
        }
        return [
            'credential_id' => self::b64uEncode($auth['credential_id']),
            'public_key'    => self::coseToPem($auth['cose_key']),
            'sign_count'    => $auth['sign_count'],
        ];
    }

    /* ----------------------------------------------------- authentication */

    /** Options for navigator.credentials.get() limited to $credentialIds (base64url). */
    public static function authenticationOptions(int $userId, array $credentials): array
    {
        return [
            'challenge'        => self::newChallenge('login', ['user_id' => $userId]),
            'rpId'             => self::rpId(),
            'timeout'          => 120000,
            'userVerification' => 'required',
            'allowCredentials' => array_map(fn ($c) => array_filter([
                'type' => 'public-key',
                'id' => $c['credential_id'],
                'transports' => $c['transports'] ? array_values(array_filter(explode(',', $c['transports']))) : null,
            ]), $credentials),
        ];
    }

    /** The user id the pending login challenge was issued for (or 0). */
    public static function pendingLoginUser(): int
    {
        $c = $_SESSION['webauthn'] ?? null;
        return is_array($c) && ($c['purpose'] ?? '') === 'login' ? (int) ($c['user_id'] ?? 0) : 0;
    }

    /**
     * Verify an assertion against the stored credential row
     * (credential_id, public_key, sign_count). Returns the new sign count.
     */
    public static function verifyAuthentication(array $credential, string $clientDataJson, string $authenticatorData, string $signature): int
    {
        $pending = self::takeChallenge('login');
        if ((int) ($pending['user_id'] ?? 0) !== (int) $credential['user_id']) {
            throw new WebAuthnException('This passkey does not belong to that account.');
        }
        self::checkClientData($clientDataJson, 'webauthn.get', (string) $pending['challenge']);
        $auth = self::parseAuthData($authenticatorData);

        $key = openssl_pkey_get_public((string) $credential['public_key']);
        if ($key === false) {
            throw new WebAuthnException('Stored passkey is unreadable.');
        }
        $ok = openssl_verify($authenticatorData . hash('sha256', $clientDataJson, true), $signature, $key, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new WebAuthnException('The passkey signature is not valid.');
        }
        $stored = (int) $credential['sign_count'];
        if (($stored > 0 || $auth['sign_count'] > 0) && $auth['sign_count'] <= $stored) {
            throw new WebAuthnException('This passkey may have been cloned; sign-in refused.');
        }
        return $auth['sign_count'];
    }

    /* ------------------------------------------------------------ parsing */

    private static function checkClientData(string $json, string $type, string $challenge): void
    {
        $cd = json_decode($json, true);
        if (!is_array($cd)) {
            throw new WebAuthnException('Malformed client data.');
        }
        if (($cd['type'] ?? '') !== $type) {
            throw new WebAuthnException('Unexpected passkey request type.');
        }
        if (!is_string($cd['challenge'] ?? null) || !hash_equals($challenge, rtrim($cd['challenge'], '='))) {
            throw new WebAuthnException('The passkey challenge does not match. Please try again.');
        }
        if (!is_string($cd['origin'] ?? null) || strtolower($cd['origin']) !== self::origin()) {
            throw new WebAuthnException('Passkey origin mismatch (' . self::origin() . ').');
        }
        if (!empty($cd['crossOrigin'])) {
            throw new WebAuthnException('Cross-origin passkey requests are not allowed.');
        }
    }

    /** Parse authenticator data; verifies RP ID hash and UP + UV flags. */
    private static function parseAuthData(string $data): array
    {
        if (strlen($data) < 37) {
            throw new WebAuthnException('Malformed authenticator data.');
        }
        if (!hash_equals(hash('sha256', self::rpId(), true), substr($data, 0, 32))) {
            throw new WebAuthnException('Passkey was created for a different site.');
        }
        $flags = ord($data[32]);
        if (!($flags & 0x01)) {
            throw new WebAuthnException('User presence was not confirmed.');
        }
        if (!($flags & 0x04)) {
            throw new WebAuthnException('User verification (PIN / biometrics) is required.');
        }
        $count = unpack('N', substr($data, 33, 4))[1];
        $out = ['flags' => $flags, 'sign_count' => (int) $count, 'credential_id' => null, 'cose_key' => null];
        if ($flags & 0x40) {
            if (strlen($data) < 55) {
                throw new WebAuthnException('Malformed credential data.');
            }
            $len = unpack('n', substr($data, 53, 2))[1];
            $out['credential_id'] = substr($data, 55, $len);
            if (strlen($out['credential_id']) !== $len || $len < 16 || $len > 255) {
                throw new WebAuthnException('Malformed credential id.');
            }
            $offset = 55 + $len;
            $out['cose_key'] = Cbor::decode($data, $offset);
            if (!is_array($out['cose_key'])) {
                throw new WebAuthnException('Malformed public key.');
            }
        }
        return $out;
    }

    /** Convert a COSE public key (EC2 P-256 / RSA) to a PEM SPKI string. */
    public static function coseToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        if ($kty === 2 && $alg === -7) {
            $x = $cose[-2] ?? '';
            $y = $cose[-3] ?? '';
            if (($cose[-1] ?? null) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new WebAuthnException('Unsupported EC key.');
            }
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
        } elseif ($kty === 3 && $alg === -257) {
            $n = $cose[-1] ?? '';
            $e = $cose[-2] ?? '';
            if (!is_string($n) || !is_string($e) || strlen($n) < 256) {
                throw new WebAuthnException('Unsupported RSA key.');
            }
            $rsa = self::der(0x30, self::derInt($n) . self::derInt($e));
            $algId = self::der(0x30, self::der(0x06, hex2bin('2a864886f70d010101')) . "\x05\x00");
            $der = self::der(0x30, $algId . self::der(0x03, "\x00" . $rsa));
        } else {
            throw new WebAuthnException('This passkey uses an unsupported algorithm.');
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($pem) === false) {
            throw new WebAuthnException('Invalid public key.');
        }
        return $pem;
    }

    private static function der(int $tag, string $body): string
    {
        $len = strlen($body);
        if ($len < 0x80) {
            $l = chr($len);
        } else {
            $b = ltrim(pack('N', $len), "\x00");
            $l = chr(0x80 | strlen($b)) . $b;
        }
        return chr($tag) . $l . $body;
    }

    private static function derInt(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || ord($bytes[0]) & 0x80) {
            $bytes = "\x00" . $bytes;
        }
        return self::der(0x02, $bytes);
    }
}

/** Minimal CBOR decoder (RFC 8949) – enough for WebAuthn attestation objects and COSE keys. */
final class Cbor
{
    public static function decode(string $data, int &$offset = 0, int $depth = 0): mixed
    {
        if ($depth > 16) {
            throw new WebAuthnException('CBOR nesting too deep.');
        }
        $byte = self::read($data, $offset, 1);
        $ib = ord($byte);
        $major = $ib >> 5;
        $info = $ib & 0x1f;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new WebAuthnException('Unsupported CBOR value.'),
            };
        }
        $val = self::length($data, $offset, $info);
        switch ($major) {
            case 0:
                return $val;
            case 1:
                return -1 - $val;
            case 2:
            case 3:
                return self::read($data, $offset, $val);
            case 4:
                $out = [];
                for ($i = 0; $i < $val; $i++) {
                    $out[] = self::decode($data, $offset, $depth + 1);
                }
                return $out;
            case 5:
                $out = [];
                for ($i = 0; $i < $val; $i++) {
                    $k = self::decode($data, $offset, $depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new WebAuthnException('Unsupported CBOR map key.');
                    }
                    $out[$k] = self::decode($data, $offset, $depth + 1);
                }
                return $out;
            case 6:
                return self::decode($data, $offset, $depth + 1); // ignore tags
        }
        throw new WebAuthnException('Unsupported CBOR type.');
    }

    private static function length(string $data, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $n = match ($info) {
            24 => 1,
            25 => 2,
            26 => 4,
            27 => 8,
            default => throw new WebAuthnException('Unsupported CBOR length.'),
        };
        $raw = self::read($data, $offset, $n);
        $v = 0;
        for ($i = 0; $i < $n; $i++) {
            $v = ($v << 8) | ord($raw[$i]);
        }
        if ($v < 0 || $v > 0x7fffffff) {
            throw new WebAuthnException('CBOR value too large.');
        }
        return $v;
    }

    private static function read(string $data, int &$offset, int $n): string
    {
        if ($n < 0 || $offset + $n > strlen($data)) {
            throw new WebAuthnException('Truncated CBOR data.');
        }
        $s = substr($data, $offset, $n);
        $offset += $n;
        return $s;
    }
}
