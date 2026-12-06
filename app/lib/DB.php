<?php
defined('APP_ROOT') || exit;

/**
 * Thin PDO wrapper. Every query uses real prepared statements – never
 * interpolate user input into SQL. Table/column names passed to insert()/update()
 * are validated against a strict identifier pattern.
 */
final class DB
{
    private static ?PDO $pdo = null;

    public static function connect(array $cfg): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'],
            $cfg['charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        return $pdo;
    }

    public static function init(array $cfg): void
    {
        self::$pdo = self::connect($cfg);
    }

    public static function setPdo(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        if (!self::$pdo) {
            throw new RuntimeException('Database not initialised');
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $key = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v)  => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_BOOL,
                $v === null => PDO::PARAM_NULL,
                default     => PDO::PARAM_STR,
            };
            $stmt->bindValue($key, $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** All rows */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** First row or null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** First column of first row */
    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** key => value pairs from a two-column query */
    public static function pairs(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function insert(string $table, array $data): int
    {
        self::assertIdent($table);
        $cols = array_keys($data);
        array_walk($cols, [self::class, 'assertIdent']);
        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`,`', $cols),
            implode(',', array_map(fn ($c) => ':' . $c, $cols))
        );
        self::run($sql, $data);
        return (int) self::pdo()->lastInsertId();
    }

    /** Update rows matching $where (column => value, ANDed). Returns affected rows. */
    public static function update(string $table, array $data, array $where): int
    {
        self::assertIdent($table);
        if (!$where) {
            throw new InvalidArgumentException('Refusing to update without a WHERE clause');
        }
        $set = [];
        $params = [];
        foreach ($data as $c => $v) {
            self::assertIdent($c);
            $set[] = "`$c` = :s_$c";
            $params["s_$c"] = $v;
        }
        $cond = [];
        foreach ($where as $c => $v) {
            self::assertIdent($c);
            $cond[] = "`$c` = :w_$c";
            $params["w_$c"] = $v;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $set), implode(' AND ', $cond));
        return self::run($sql, $params)->rowCount();
    }

    public static function delete(string $table, array $where): int
    {
        self::assertIdent($table);
        if (!$where) {
            throw new InvalidArgumentException('Refusing to delete without a WHERE clause');
        }
        $cond = [];
        $params = [];
        foreach ($where as $c => $v) {
            self::assertIdent($c);
            $cond[] = "`$c` = :w_$c";
            $params["w_$c"] = $v;
        }
        return self::run(sprintf('DELETE FROM `%s` WHERE %s', $table, implode(' AND ', $cond)), $params)->rowCount();
    }

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Persist a drag-and-drop order. $ids is the new order; only integer ids
     * are accepted and only the sort column of $table is touched.
     */
    public static function reorder(string $table, array $ids, string $column = 'sort_order', array $scope = []): void
    {
        self::assertIdent($table);
        self::assertIdent($column);
        $extra = '';
        $params = [];
        foreach ($scope as $c => $v) {
            self::assertIdent($c);
            $extra .= " AND `$c` = :sc_$c";
            $params["sc_$c"] = $v;
        }
        self::transaction(function () use ($table, $ids, $column, $extra, $params) {
            $i = 1;
            foreach ($ids as $id) {
                if (!ctype_digit((string) $id)) {
                    continue;
                }
                self::run("UPDATE `$table` SET `$column` = :o WHERE id = :id$extra", ['o' => $i++, 'id' => (int) $id] + $params);
            }
        });
    }

    public static function assertIdent(string $name): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $name)) {
            throw new InvalidArgumentException('Invalid SQL identifier');
        }
    }

    /**
     * Split a trusted .sql file (database/*.sql) into statements, respecting
     * quoted strings and stripping "--" line comments.
     */
    public static function splitSql(string $sql): array
    {
        $out = [];
        $buf = '';
        $quote = null;
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($quote === null && $c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $nl = strpos($sql, "\n", $i);
                $i = $nl === false ? $len : $nl;
                $buf .= "\n";
                continue;
            }
            if ($quote !== null) {
                $buf .= $c;
                if ($c === '\\') {
                    $buf .= $sql[++$i] ?? '';
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            }
            if ($c === ';') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }

    /** Escape a string for use inside a LIKE pattern. */
    public static function like(string $s): string
    {
        return '%' . addcslashes($s, '%_\\') . '%';
    }
}
