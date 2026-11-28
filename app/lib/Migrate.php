<?php
/**
 * Tiny schema migration runner for existing installs.
 *
 * Fresh installs get the full database/schema.sql and are marked as up to date.
 * Existing installs apply database/migrations/NNNN_name.sql files (in number
 * order) automatically on the next request. The highest applied number is
 * stored in the settings table under "system.migration".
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

    public static function latest(): int
    {
        $files = self::files();
        return $files ? (int) array_key_last($files) : 0;
    }

    public static function current(): int
    {
        return (int) DB::value("SELECT `value` FROM settings WHERE `key` = 'system.migration'");
    }

    public static function markCurrent(int $version): void
    {
        setting_set('system.migration', (string) $version);
    }

    /** Apply every pending migration. Returns the numbers applied. */
    public static function run(): array
    {
        $latest = self::latest();
        if ($latest === 0 || self::current() >= $latest) {
            return [];
        }
        $pdo = DB::pdo();
        if ((int) DB::value("SELECT GET_LOCK('rms_migrate', 30)") !== 1) {
            throw new RuntimeException('Could not obtain the migration lock.');
        }
        $applied = [];
        try {
            $current = self::current();
            foreach (self::files() as $num => $file) {
                if ($num <= $current) {
                    continue;
                }
                foreach (DB::splitSql((string) file_get_contents($file)) as $stmt) {
                    $pdo->exec($stmt);
                }
                self::markCurrent($num);
                $applied[] = $num;
                error_log('Applied migration ' . basename($file));
            }
        } finally {
            DB::value("SELECT RELEASE_LOCK('rms_migrate')");
        }
        return $applied;
    }
}
