<?php
/**
 * TechBorrow - check that every SQL query in the project works on SQLite.
 *
 *   php scripts/check-sqlite-queries.php
 *
 * Finds every SQL string literal in the project's PHP files, translates it with the
 * SQLite compatibility layer (config/sqlite.php) and asks SQLite to prepare it against
 * the real schema (database/techborrow_sqlite.sql) in a temporary in-memory database.
 * That catches syntax errors, unknown functions, and missing tables or columns.
 * Queries assembled at runtime (with . $variable .) are prepared with a stand-in
 * value for the variable part. Run this after adding or changing SQL.
 * Exit code 0 = all queries OK.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/sqlite.php';

$root = realpath(__DIR__ . '/..');
$schema = file_get_contents($root . '/database/techborrow_sqlite.sql');

$db = new TechBorrowSqlitePdo(':memory:');
$db->exec($schema);

function techborrowPhpString(string $token): string
{
    $inner = substr($token, 1, -1);
    return $token[0] === "'" ? strtr($inner, ["\\\\" => "\\", "\\'" => "'"]) : stripcslashes($inner);
}

$skipDirs = ['.git', 'android-app', 'uploads', 'vendor', 'node_modules'];
$iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static function ($file) use ($skipDirs) {
        return !($file->isDir() && in_array($file->getFilename(), $skipDirs, true));
    }
));

// Stand-ins for runtime parts of dynamic queries, chosen by the text around them.
function techborrowStandIn(string $before): string
{
    if (preg_match('/ORDER\s+BY\s*$/i', $before)) {
        return '1';
    }
    if (preg_match('/ORDER\s+BY\s+[^,]+\s$/i', $before)) {
        return 'ASC'; // sort direction
    }
    if (preg_match('/SET\s*$/i', $before)) {
        return 'full_name = full_name';
    }
    if (preg_match('/WHERE\s*$/i', $before)) {
        return '1 = 1';
    }
    if (preg_match('/IN\s*\(\s*$/i', $before)) {
        return '?';
    }
    return '1';
}

$checked = 0;
$failures = [];
foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php' || $file->getRealPath() === __FILE__ || $file->getFilename() === 'sqlite.php') {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getRealPath(), strlen($root) + 1));
    $tokens = token_get_all(file_get_contents($file->getRealPath()));
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $value = techborrowPhpString($token[1]);
        // SQL in this project is written with upper-case keywords; plain sentences ("Select a valid ...") are skipped.
        if (!preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|WITH)\s/', $value) || !preg_match('/\b(FROM|INTO|SET|VALUES|AS)\b/', $value)) {
            continue;
        }
        // Skip literals that are continuations of an expression (they are handled with their start).
        $prev = $i - 1;
        while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) {
            $prev--;
        }
        if ($prev >= 0 && $tokens[$prev] === '.') {
            continue;
        }

        // Follow string concatenation: 'SQL' . $x . 'SQL' ...
        $sql = $value;
        $line = $token[2];
        $j = $i + 1;
        while (true) {
            $k = $j;
            while ($k < $count && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
                $k++;
            }
            if ($k >= $count || $tokens[$k] !== '.') {
                break;
            }
            $k++;
            while ($k < $count && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
                $k++;
            }
            if ($k < $count && is_array($tokens[$k]) && $tokens[$k][0] === T_CONSTANT_ENCAPSED_STRING) {
                $sql .= techborrowPhpString($tokens[$k][1]);
                $j = $k + 1;
                continue;
            }
            // A runtime expression: skip to the next "." at the same nesting level.
            $depth = 0;
            while ($k < $count) {
                $t = $tokens[$k];
                if ($t === '(' || $t === '[') {
                    $depth++;
                } elseif ($t === ')' || $t === ']') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif ($depth === 0 && ($t === '.' || $t === ',' || $t === ';')) {
                    break;
                }
                $k++;
            }
            $sql .= techborrowStandIn($sql);
            $j = $k;
        }

        $checked++;
        try {
            $db->prepare($sql);
        } catch (Throwable $e) {
            $failures[] = sprintf("%s:%d\n    %s\n    -> %s", $relative, $line, $sql, $e->getMessage());
        }
    }
}

echo "Checked $checked SQL statements against SQLite " . $db->query('SELECT sqlite_version()')->fetchColumn() . ".\n";
if ($failures) {
    echo count($failures) . " problem(s):\n\n" . implode("\n\n", $failures) . "\n";
    exit(1);
}
echo "All queries are valid on SQLite.\n";
exit(0);
