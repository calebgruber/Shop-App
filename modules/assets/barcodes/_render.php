<?php
defined('APP_ROOT') || exit;

function assets_barcode_svg(string $value, string $format): string
{
    $types = [
        'CODE_128' => 'C128', 'CODE_39' => 'C39', 'QR_CODE' => 'QRCODE,H',
        'DATA_MATRIX' => 'DATAMATRIX', 'EAN_13' => 'EAN13', 'EAN_8' => 'EAN8',
        'UPC_A' => 'UPCA', 'UPC_E' => 'UPCE', 'ITF' => 'I25', 'CODABAR' => 'CODABAR',
        'PDF_417' => 'PDF417', 'AZTEC' => 'AZTEC',
    ];
    if (!isset($types[$format]) || $value === '' || strlen($value) > 760 || mb_strlen($value) > 190
        || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new DomainException('Invalid barcode value or format.');
    }
    $length = ['EAN_13' => 13, 'EAN_8' => 8, 'UPC_A' => 12, 'UPC_E' => 8][$format] ?? null;
    if ($length && (!ctype_digit($value) || strlen($value) !== $length)) {
        throw new DomainException('This retail format requires exactly ' . $length . ' digits including its check digit.');
    }
    $code = $value;
    if ($format === 'UPC_E') {
        [$system, $a, $b, $c, $d, $e, $f, $check] = str_split($value);
        if (!in_array($system, ['0', '1'], true) || ($f === '3' && $c < '3')
            || ($f === '4' && $d === '0') || ($f >= '5' && $e === '0')) {
            throw new DomainException('This legacy UPC-E value is not canonical. Register a new valid barcode before printing.');
        }
        $code = match ($f) {
            '0', '1', '2' => $system . $a . $b . $f . '0000' . $c . $d . $e . $check,
            '3' => $system . $a . $b . $c . '00000' . $d . $e . $check,
            '4' => $system . $a . $b . $c . $d . '00000' . $e . $check,
            default => $system . $a . $b . $c . $d . $e . '0000' . $f . $check,
        };
    }
    if (!class_exists(\Com\Tecnick\Barcode\Barcode::class)) {
        $autoload = APP_ROOT . '/vendor/autoload.php';
        if (!is_file($autoload)) { throw new RuntimeException('Barcode rendering requires composer install.'); }
        require_once $autoload;
    }
    $matrix = in_array($format, ['QR_CODE', 'DATA_MATRIX', 'AZTEC'], true);
    try {
        // Only fixed symbologies and dimensions are passed; payloads are data, never files.
        $object = (new \Com\Tecnick\Barcode\Barcode())->getBarcodeObj(
            $types[$format], $code, $matrix ? -4 : -2, $matrix ? -4 : ($format === 'PDF_417' ? -4 : 64),
            'black', $matrix ? [-4, -4, -4, -4] : [8, -10, 8, -10]
        )->setBackgroundColor('white');
        return $object->getInlineSvgCode();
    } catch (\Com\Tecnick\Barcode\Exception $ex) {
        throw new DomainException('The stored value is not valid for ' . $format . '.', 0, $ex);
    }
}
