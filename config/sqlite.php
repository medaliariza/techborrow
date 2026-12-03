<?php
/**
 * TechBorrow - SQLite support.
 *
 * TechBorrow's queries are written for MySQL. When config/database.local.php sets
 * 'driver' => 'sqlite', getDbConnection() returns a TechBorrowSqlitePdo instead of a
 * MySQL PDO. That class translates each query to SQLite right before it runs, so the
 * application code keeps working unchanged:
 *
 *   MySQL                                        SQLite
 *   "text" string literals                     -> 'text'
 *   NOW(), CURDATE(), CURRENT_TIMESTAMP          -> datetime('now','localtime'), date('now','localtime')
 *   NOW() +/- INTERVAL n UNIT                    -> datetime('now','localtime','+n units')
 *   SELECT ... FOR UPDATE                        -> SELECT ... (SQLite locks the whole database on write)
 *   GROUP_CONCAT([DISTINCT] x [ORDER BY y] [SEPARATOR s]) -> TB_GROUP_CONCAT(x, s, y, distinct, desc)
 *   GREATEST, LEAST, CONCAT, DATE_FORMAT, YEAR, MONTH, DAY -> PHP functions registered on the connection
 *
 * Bound date-time values in the web form format "2026-12-08T08:00" are stored and compared
 * as "2026-12-08 08:00:00", the way MySQL DATETIME columns behave.
 *
 * Queries that use a MySQL feature this layer does not know raise a clear exception instead
 * of silently returning wrong data. Run scripts/check-sqlite-queries.php after changing SQL.
 */

if (!defined('TECHBORROW_SQLITE_LOADED')) {
    define('TECHBORROW_SQLITE_LOADED', true);

    final class TechBorrowSqlTranslator
    {
        /** @var array<string,string> */
        private static $cache = [];

        public static function translate(string $sql): string
        {
            if (isset(self::$cache[$sql])) {
                return self::$cache[$sql];
            }

            $literals = [];
            $masked = self::maskLiterals($sql, $literals);

            // SELECT ... FOR UPDATE: SQLite has no row locks (writes lock the database file).
            $masked = preg_replace('/\s+FOR\s+UPDATE\b/i', '', $masked);

            // NOW() +/- INTERVAL n UNIT
            $masked = preg_replace_callback(
                '/\bNOW\(\)\s*([+-])\s*INTERVAL\s+(:[A-Za-z_]\w*|\?|\d+)\s+(SECOND|MINUTE|HOUR|DAY|MONTH|YEAR)S?\b/i',
                static function (array $m): string {
                    return "datetime('now','localtime','" . $m[1] . "' || (" . $m[2] . ") || ' " . strtolower($m[3]) . "s')";
                },
                $masked
            );
            if (preg_match('/\bINTERVAL\b/i', $masked)) {
                throw new RuntimeException('SQLite compatibility: unsupported INTERVAL expression in query: ' . $sql);
            }

            $masked = preg_replace('/\bNOW\(\)/i', "datetime('now','localtime')", $masked);
            $masked = preg_replace('/\bCURDATE\(\)/i', "date('now','localtime')", $masked);
            $masked = preg_replace('/\bCURRENT_TIMESTAMP\b(?!\s*\()/i', "datetime('now','localtime')", $masked);

            $masked = self::rewriteGroupConcat($masked, $sql);

            foreach (['TIMESTAMPDIFF', 'DATE_ADD', 'DATE_SUB', 'DATEDIFF', 'UNIX_TIMESTAMP', 'STR_TO_DATE', 'ON DUPLICATE KEY', 'INSERT IGNORE', 'LOCK TABLES', 'SQL_CALC_FOUND_ROWS'] as $unsupported) {
                if (stripos($masked, $unsupported) !== false) {
                    throw new RuntimeException('SQLite compatibility: ' . $unsupported . ' is not supported. Query: ' . $sql);
                }
            }

            $translated = preg_replace_callback('/\x01(\d+)\x02/', static function (array $m) use ($literals): string {
                return $literals[(int) $m[1]];
            }, $masked);

            if (count(self::$cache) > 500) {
                self::$cache = [];
            }
            return self::$cache[$sql] = $translated;
        }

        /**
         * Replaces every string literal ('...' or "...") with a placeholder and stores it as a
         * single-quoted SQLite literal. MySQL backslash escapes are decoded. `identifiers` are kept.
         */
        private static function maskLiterals(string $sql, array &$literals): string
        {
            $out = '';
            $length = strlen($sql);
            $i = 0;
            while ($i < $length) {
                $char = $sql[$i];
                if ($char === "'" || $char === '"') {
                    $value = '';
                    $j = $i + 1;
                    while ($j < $length) {
                        $c = $sql[$j];
                        if ($c === '\\' && $j + 1 < $length) {
                            $next = $sql[$j + 1];
                            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0"];
                            $value .= $map[$next] ?? $next;
                            $j += 2;
                            continue;
                        }
                        if ($c === $char) {
                            if ($j + 1 < $length && $sql[$j + 1] === $char) {
                                $value .= $char;
                                $j += 2;
                                continue;
                            }
                            break;
                        }
                        $value .= $c;
                        $j++;
                    }
                    $literals[] = "'" . str_replace("'", "''", $value) . "'";
                    $out .= "\x01" . (count($literals) - 1) . "\x02";
                    $i = $j + 1;
                    continue;
                }
                if ($char === '`') {
                    $end = strpos($sql, '`', $i + 1);
                    $end = $end === false ? $length - 1 : $end;
                    $out .= substr($sql, $i, $end - $i + 1);
                    $i = $end + 1;
                    continue;
                }
                $out .= $char;
                $i++;
            }
            return $out;
        }

        /** GROUP_CONCAT with DISTINCT / ORDER BY / SEPARATOR -> TB_GROUP_CONCAT aggregate. */
        private static function rewriteGroupConcat(string $masked, string $original): string
        {
            $offset = 0;
            while (preg_match('/\bGROUP_CONCAT\s*\(/i', $masked, $match, PREG_OFFSET_CAPTURE, $offset)) {
                $start = $match[0][1];
                $open = $start + strlen($match[0][0]) - 1;
                $close = self::matchingParen($masked, $open);
                if ($close === null) {
                    throw new RuntimeException('SQLite compatibility: unbalanced GROUP_CONCAT in query: ' . $original);
                }
                $inner = substr($masked, $open + 1, $close - $open - 1);

                $distinct = 0;
                if (preg_match('/^\s*DISTINCT\b/i', $inner, $d)) {
                    $distinct = 1;
                    $inner = substr($inner, strlen($d[0]));
                }

                $orderPos = self::topLevelKeyword($inner, 'ORDER\s+BY');
                $sepPos = self::topLevelKeyword($inner, 'SEPARATOR');
                $exprEnd = min($orderPos[0] ?? PHP_INT_MAX, $sepPos[0] ?? PHP_INT_MAX, strlen($inner));
                $expr = trim(substr($inner, 0, $exprEnd));

                $separator = "','";
                if ($sepPos !== null) {
                    $separator = trim(substr($inner, $sepPos[1]));
                }
                $order = 'NULL';
                $desc = 0;
                if ($orderPos !== null) {
                    $orderEnd = $sepPos !== null && $sepPos[0] > $orderPos[0] ? $sepPos[0] : strlen($inner);
                    $order = trim(substr($inner, $orderPos[1], $orderEnd - $orderPos[1]));
                    if (preg_match('/\s+(ASC|DESC)$/i', $order, $o)) {
                        $desc = strtoupper($o[1]) === 'DESC' ? 1 : 0;
                        $order = trim(substr($order, 0, -strlen($o[0])));
                    }
                    if (self::topLevelKeyword($order, ',') !== null) {
                        throw new RuntimeException('SQLite compatibility: GROUP_CONCAT with several ORDER BY keys is not supported: ' . $original);
                    }
                }

                if ($distinct === 0 && $orderPos === null && $sepPos === null) {
                    $offset = $close + 1; // plain GROUP_CONCAT(x) is native SQLite
                    continue;
                }

                $replacement = 'TB_GROUP_CONCAT(' . $expr . ', ' . $separator . ', ' . $order . ', ' . $distinct . ', ' . $desc . ')';
                $masked = substr($masked, 0, $start) . $replacement . substr($masked, $close + 1);
                $offset = $start + strlen($replacement);
            }
            return $masked;
        }

        private static function matchingParen(string $s, int $open): ?int
        {
            $depth = 0;
            $length = strlen($s);
            for ($i = $open; $i < $length; $i++) {
                if ($s[$i] === '(') {
                    $depth++;
                } elseif ($s[$i] === ')') {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            }
            return null;
        }

        /** Finds a keyword at parenthesis depth 0; returns [start, end] or null. */
        private static function topLevelKeyword(string $s, string $keywordRegex): ?array
        {
            $depth = 0;
            $length = strlen($s);
            for ($i = 0; $i < $length; $i++) {
                $c = $s[$i];
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')') {
                    $depth--;
                } elseif ($depth === 0 && preg_match('/\G(?<![A-Za-z0-9_])' . $keywordRegex . '(?![A-Za-z0-9_])/i', $s, $m, 0, $i)) {
                    return [$i, $i + strlen($m[0])];
                }
            }
            return null;
        }

        /** "2026-12-08T08:00" / "2026-12-08 08:00" -> "2026-12-08 08:00:00" (MySQL DATETIME behaviour). */
        public static function normalizeValue($value)
        {
            if (is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(:\d{2})?$/', $value, $m)) {
                return $m[1] . ' ' . $m[2] . ($m[3] ?? ':00');
            }
            return $value;
        }
    }

    final class TechBorrowSqlFunctions
    {
        public static function greatest(...$args)
        {
            foreach ($args as $arg) {
                if ($arg === null) {
                    return null;
                }
            }
            return $args ? max($args) : null;
        }

        public static function least(...$args)
        {
            foreach ($args as $arg) {
                if ($arg === null) {
                    return null;
                }
            }
            return $args ? min($args) : null;
        }

        public static function concat(...$args)
        {
            foreach ($args as $arg) {
                if ($arg === null) {
                    return null; // MySQL: CONCAT with a NULL argument is NULL
                }
            }
            return implode('', array_map('strval', $args));
        }

        private static function timestamp($value): ?int
        {
            if ($value === null || $value === '') {
                return null;
            }
            $ts = strtotime((string) $value);
            return $ts === false ? null : $ts;
        }

        public static function year($value)
        {
            $ts = self::timestamp($value);
            return $ts === null ? null : (int) date('Y', $ts);
        }

        public static function month($value)
        {
            $ts = self::timestamp($value);
            return $ts === null ? null : (int) date('n', $ts);
        }

        public static function day($value)
        {
            $ts = self::timestamp($value);
            return $ts === null ? null : (int) date('j', $ts);
        }

        public static function dateFormat($value, $format)
        {
            $ts = self::timestamp($value);
            if ($ts === null || $format === null) {
                return null;
            }
            $map = [
                'Y' => 'Y', 'y' => 'y', 'm' => 'm', 'c' => 'n', 'd' => 'd', 'e' => 'j',
                'H' => 'H', 'k' => 'G', 'h' => 'h', 'I' => 'h', 'l' => 'g', 'i' => 'i',
                's' => 's', 'S' => 's', 'p' => 'A', 'M' => 'F', 'b' => 'M', 'W' => 'l',
                'a' => 'D', 'j' => 'z', 'T' => 'H:i:s', 'r' => 'h:i:s A',
            ];
            return preg_replace_callback('/%(.)/', static function (array $m) use ($map, $ts): string {
                if ($m[1] === '%') {
                    return '%';
                }
                if ($m[1] === 'j') {
                    return str_pad((string) ((int) date('z', $ts) + 1), 3, '0', STR_PAD_LEFT);
                }
                return isset($map[$m[1]]) ? date($map[$m[1]], $ts) : $m[1];
            }, (string) $format);
        }

        public static function groupConcatStep($context, $rowNumber, $value, $separator = ',', $order = null, $distinct = 0, $desc = 0)
        {
            if (!is_array($context)) {
                $context = ['rows' => [], 'separator' => $separator === null ? ',' : (string) $separator, 'distinct' => (int) $distinct === 1, 'desc' => (int) $desc === 1, 'seen' => []];
            }
            if ($value === null) {
                return $context; // MySQL skips NULLs
            }
            $value = (string) $value;
            if ($context['distinct']) {
                if (isset($context['seen'][$value])) {
                    return $context;
                }
                $context['seen'][$value] = true;
            }
            $context['rows'][] = [$order, $value, count($context['rows'])];
            return $context;
        }

        public static function groupConcatFinal($context, $rowCount)
        {
            if (!is_array($context) || !$context['rows']) {
                return null;
            }
            $rows = $context['rows'];
            $desc = $context['desc'];
            usort($rows, static function (array $a, array $b) use ($desc): int {
                $cmp = $a[0] == $b[0] ? 0 : ((is_numeric($a[0]) && is_numeric($b[0])) ? ($a[0] <=> $b[0]) : strcasecmp((string) $a[0], (string) $b[0]));
                if ($desc) {
                    $cmp = -$cmp;
                }
                return $cmp !== 0 ? $cmp : $a[2] <=> $b[2];
            });
            return implode($context['separator'], array_column($rows, 1));
        }
    }

    if (class_exists('Pdo\\Sqlite')) {
        abstract class TechBorrowSqliteBase extends \Pdo\Sqlite
        {
        }
    } else {
        abstract class TechBorrowSqliteBase extends \PDO
        {
        }
    }

    class TechBorrowSqliteStatement extends PDOStatement
    {
        protected function __construct()
        {
        }

        public function execute(?array $params = null): bool
        {
            if ($params !== null) {
                $params = array_map([TechBorrowSqlTranslator::class, 'normalizeValue'], $params);
            }
            return parent::execute($params);
        }

        public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
        {
            return parent::bindValue($param, TechBorrowSqlTranslator::normalizeValue($value), $type);
        }
    }

    final class TechBorrowSqlitePdo extends TechBorrowSqliteBase
    {
        public function __construct(string $path)
        {
            parent::__construct('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_STATEMENT_CLASS => [TechBorrowSqliteStatement::class, []],
            ]);

            parent::exec('PRAGMA foreign_keys = ON');   // MySQL/InnoDB enforces foreign keys
            parent::exec('PRAGMA busy_timeout = 5000'); // wait instead of failing when another request is writing
            try {
                parent::exec('PRAGMA journal_mode = WAL'); // readers don't block the writer
            } catch (PDOException $e) {
                // Some file systems don't support WAL; the default journal still works.
            }

            $deterministic = defined('PDO::SQLITE_DETERMINISTIC') ? PDO::SQLITE_DETERMINISTIC : 0;
            $functions = [
                'GREATEST' => [[TechBorrowSqlFunctions::class, 'greatest'], -1],
                'LEAST' => [[TechBorrowSqlFunctions::class, 'least'], -1],
                'CONCAT' => [[TechBorrowSqlFunctions::class, 'concat'], -1],
                'YEAR' => [[TechBorrowSqlFunctions::class, 'year'], 1],
                'MONTH' => [[TechBorrowSqlFunctions::class, 'month'], 1],
                'DAY' => [[TechBorrowSqlFunctions::class, 'day'], 1],
                'DATE_FORMAT' => [[TechBorrowSqlFunctions::class, 'dateFormat'], 2],
            ];
            foreach ($functions as $name => [$callback, $args]) {
                if (method_exists($this, 'createFunction')) {
                    $this->createFunction($name, $callback, $args, $deterministic);
                } else {
                    $this->sqliteCreateFunction($name, $callback, $args, $deterministic);
                }
            }
            if (method_exists($this, 'createAggregate')) {
                $this->createAggregate('TB_GROUP_CONCAT', [TechBorrowSqlFunctions::class, 'groupConcatStep'], [TechBorrowSqlFunctions::class, 'groupConcatFinal'], -1);
            } else {
                $this->sqliteCreateAggregate('TB_GROUP_CONCAT', [TechBorrowSqlFunctions::class, 'groupConcatStep'], [TechBorrowSqlFunctions::class, 'groupConcatFinal'], -1);
            }
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(TechBorrowSqlTranslator::translate($query), $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $translated = TechBorrowSqlTranslator::translate($query);
            return $fetchMode === null ? parent::query($translated) : parent::query($translated, $fetchMode, ...$fetchModeArgs);
        }

        public function exec(string $statement): int|false
        {
            return parent::exec(TechBorrowSqlTranslator::translate($statement));
        }
    }

    /** Resolves the configured SQLite file path (relative paths are relative to the project root). */
    function techborrowSqlitePath(array $config): string
    {
        $path = trim((string) ($config['path'] ?? ''));
        if ($path === '') {
            $path = 'database/techborrow.sqlite';
        }
        $isAbsolute = $path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path);
        return $isAbsolute ? $path : dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    function techborrowSqliteConnect(array $config): PDO
    {
        if (!extension_loaded('pdo_sqlite')) {
            die('SQLite is configured but the pdo_sqlite PHP extension is not enabled on this server.');
        }
        $path = techborrowSqlitePath($config);
        if (!is_file($path)) {
            die('The SQLite database file was not found. Create it with: php scripts/init-sqlite.php');
        }
        try {
            return new TechBorrowSqlitePdo($path);
        } catch (PDOException $e) {
            die('Database connection failed. Check that the SQLite file and its folder are writable by the web server.');
        }
    }
}
