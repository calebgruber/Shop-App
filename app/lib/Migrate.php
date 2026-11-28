<?php
/**
 * Tiny schema migration runner for existing installs.
 *
 * Fresh installs get the full database/schema.sql and are marked as up to date.
 * Existing installs apply database/migrations/NNNN_name.sql files (in number
 * order) automatically when enabled, or from Administration → System.
 * Applied numbers are stored as a JSON list under "system.migrations".
 *
 * Migrations must be safe to re-run (use IF EXISTS / IF NOT EXISTS) because
 * MySQL DDL is not transactional.
 */
declare(strict_types=1);

defined('APP_ROOT') || exit;

final class Migrate
{
    /** @return array<int, string> [number => absolute path], sorted. */
    public static function files(): array
    {
        $out = [];
        foreach (glob(APP_ROOT . '/database/migrations/*.sql') ?: [] as $file) {
            if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', basename($file), $m)) {
                $out[(int) $m[1]] = $file;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return int[] numbers of the migrations already applied. */
    public static function applied(): array
    {
        $raw = DB::value("SELECT `value` FROM settings WHERE `key` = 'system.migrations'");
        $list = json_decode((string) $raw, true);
        return is_array($list) ? array_map('intval', $list) : [];
    }

    /** @return array<int, string> migrations not yet applied. */
    public static function pending(): array
    {
        return array_diff_key(self::files(), array_flip(self::applied()));
    }

    /** Mark every existing migration as applied (fresh installs already have the full schema). */
    public static function markAllApplied(): void
    {
        setting_set('system.migrations', json_encode(array_keys(self::files())));
    }

    /** Apply every pending migration. Returns the numbers applied. */
    public static function run(): array
    {
        if (!self::pending()) {
            return [];
        }
        $pdo = DB::pdo();
        if ((int) DB::value("SELECT GET_LOCK('rms_migrate', 30)") !== 1) {
            throw new RuntimeException('Could not obtain the migration lock.');
        }
        $applied = [];
        try {
            foreach (self::pending() as $num => $file) {
                foreach (DB::splitSql((string) file_get_contents($file)) as $stmt) {
                    $pdo->exec($stmt);
                }
                $done = self::applied();
                $done[] = $num;
                sort($done);
                setting_set('system.migrations', json_encode(array_values(array_unique($done))));
                $applied[] = $num;
                error_log('Applied migration ' . basename($file));
            }
        } finally {
            DB::value("SELECT RELEASE_LOCK('rms_migrate')");
        }
        return $applied;
    }
}
