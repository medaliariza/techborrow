<?php
/**
 * TechBorrow - create (or promote) an administrator account from the terminal.
 *
 * Windows / XAMPP:
 *   cd C:\xampp\htdocs\techborrow
 *   C:\xampp\php\php.exe scripts\create-admin.php
 *
 * Options (all optional; anything missing is asked for interactively):
 *   --name="Full Name"       Admin's full name (max 150 characters)
 *   --email=admin@school.edu  Admin's email (login name, must be unique)
 *   --department="IT Office"  Department (optional, max 150 characters)
 *   --generate-password       Create a strong random password and print it once
 *   --password-stdin          Read the password from the first line of standard input (for automation)
 *   --promote                 If the email already exists, make that account an active admin
 *                             (its password is kept)
 *   --live                    MySQL only: use the LIVE database from config/database.local.php instead of local XAMPP
 *                             (with SQLite configured, the SQLite file is always used)
 *   --yes                     Do not ask for confirmation
 *   --help                    Show this help
 *
 * Without --generate-password / --password-stdin, the password is typed at a hidden prompt.
 * Passwords are never accepted as a command-line argument, so they don't end up in shell history.
 *
 * Exit codes: 0 = success, 1 = invalid input / cancelled, 2 = database error.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const TB_MIN_PASSWORD_LENGTH = 8;

/**
 * Validates the input and creates or promotes the admin. Returns [exitCode, message, ?generatedPassword].
 * Kept free of terminal I/O so it can be tested on its own.
 */
function tbCreateAdmin(PDO $db, array $input): array
{
    $name = trim((string) ($input['name'] ?? ''));
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $department = trim((string) ($input['department'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $promote = !empty($input['promote']);

    if ($email === '' || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [1, 'Enter a valid email address (max 150 characters).', null];
    }
    if (strlen($department) > 150) {
        return [1, 'Department must be 150 characters or fewer.', null];
    }

    $existing = $db->prepare('SELECT user_id, role, account_status FROM users WHERE email = :email LIMIT 1');
    $existing->execute(['email' => $email]);
    $user = $existing->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        if (!$promote) {
            return [1, 'An account with ' . $email . ' already exists (role: ' . $user['role'] . '). Re-run with --promote to make it an admin.', null];
        }
        if ($user['role'] === 'admin' && $user['account_status'] === 'active') {
            return [0, $email . ' is already an active admin. Nothing changed.', null];
        }

        $db->beginTransaction();
        try {
            // Students carry a student_number (UNIQUE); it stays as-is.
            $update = $db->prepare("UPDATE users SET role = 'admin', account_status = 'active' WHERE user_id = :id");
            $update->execute(['id' => $user['user_id']]);
            tbAudit($db, (int) $user['user_id'], 'promote_admin_cli', 'Promoted from ' . $user['role'] . ' (' . $user['account_status'] . ') via scripts/create-admin.php');
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return [0, 'Promoted ' . $email . ' (user #' . $user['user_id'] . ') from ' . $user['role'] . ' to admin. Password unchanged.', null];
    }

    if ($name === '' || strlen($name) > 150) {
        return [1, 'Enter the full name (1-150 characters).', null];
    }

    $generated = null;
    if (!empty($input['generate_password'])) {
        $generated = tbGeneratePassword();
        $password = $generated;
    }
    if (strlen($password) < TB_MIN_PASSWORD_LENGTH) {
        return [1, 'Password must be at least ' . TB_MIN_PASSWORD_LENGTH . ' characters long.', null];
    }
    if (isset($input['password_confirm']) && $input['password_confirm'] !== $password) {
        return [1, 'Passwords do not match.', null];
    }

    $db->beginTransaction();
    try {
        $insert = $db->prepare("INSERT INTO users (full_name, email, password_hash, role, department, account_status) VALUES (:name, :email, :password_hash, 'admin', :department, 'active')");
        $insert->execute([
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'department' => $department !== '' ? $department : null,
        ]);
        $userId = (int) $db->lastInsertId();
        tbAudit($db, $userId, 'create_admin_cli', 'Admin account created via scripts/create-admin.php');
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return [0, 'Created admin ' . $email . ' (user #' . $userId . '). They can sign in at /index.php.', $generated];
}

function tbAudit(PDO $db, int $userId, string $action, string $details): void
{
    $audit = $db->prepare("INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details) VALUES (:user_id, :action, 'users', :entity_id, :details)");
    $audit->execute(['user_id' => $userId, 'action' => $action, 'entity_id' => $userId, 'details' => $details]);
}

function tbGeneratePassword(int $length = 16): string
{
    // No look-alike characters (0/O, 1/l/I).
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#%*-_';
    $max = strlen($alphabet) - 1;
    do {
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, $max)];
        }
    } while (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^A-Za-z0-9]/', $password));

    return $password;
}

function tbPrompt(string $label, string $default = ''): string
{
    fwrite(STDOUT, $label . ($default !== '' ? ' [' . $default . ']' : '') . ': ');
    $line = fgets(STDIN);
    $line = $line === false ? '' : trim($line);
    return $line === '' ? $default : $line;
}

/** Reads a password without echoing it (PowerShell on Windows, stty elsewhere). */
function tbPromptHidden(string $label): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        $script = '$p = Read-Host -AsSecureString -Prompt ' . "'" . str_replace("'", "''", $label) . "'" . '; '
            . '$b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); '
            . 'try { [Console]::Out.Write([Runtime.InteropServices.Marshal]::PtrToStringBSTR($b)) } '
            . 'finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }';
        // -EncodedCommand (UTF-16LE base64) avoids all cmd.exe quoting issues.
        $encoded = base64_encode(implode("\0", str_split($script)) . "\0"); // script is ASCII -> UTF-16LE
        $output = shell_exec('powershell -NoProfile -EncodedCommand ' . $encoded);
        if ($output === null || $output === false) {
            fwrite(STDERR, "Could not open a hidden prompt. Use --generate-password or --password-stdin instead.\n");
            exit(1);
        }
        return rtrim($output, "\r\n");
    }

    fwrite(STDOUT, $label . ': ');
    $hasTty = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    if ($hasTty) {
        shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($hasTty) {
        shell_exec('stty echo 2>/dev/null');
    }
    fwrite(STDOUT, PHP_EOL);
    return $line === false ? '' : rtrim($line, "\r\n");
}

/**
 * Connects through the existing config/database.php so the same credentials are used as the web app.
 * getDbConnection() picks local vs live from HTTP_HOST, which is empty in the terminal, so it is set explicitly.
 */
function tbConnect(bool $live): PDO
{
    $_SERVER['HTTP_HOST'] = $live ? 'cli-live.invalid' : 'localhost';
    require_once __DIR__ . '/../config/database.php';
    return getDbConnection();
}

function tbHelp(): void
{
    $lines = array_slice(file(__FILE__), 2, 24);
    foreach ($lines as $line) {
        echo preg_replace('/^ \* ?|^ \*\/$/', '', rtrim($line)), PHP_EOL;
    }
}

if (defined('TECHBORROW_CREATE_ADMIN_NO_MAIN')) {
    return; // included by a test
}

$options = getopt('', ['name:', 'email:', 'department:', 'generate-password', 'password-stdin', 'promote', 'live', 'yes', 'help']);
if (isset($options['help'])) {
    tbHelp();
    exit(0);
}
if (isset($options['password-stdin']) && (!isset($options['email']) || !isset($options['name']))) {
    fwrite(STDERR, "--password-stdin needs --email and --name (standard input is reserved for the password).\n");
    exit(1);
}
if (isset($options['generate-password'], $options['password-stdin'])) {
    fwrite(STDERR, "Use either --generate-password or --password-stdin, not both.\n");
    exit(1);
}

$live = isset($options['live']);
$assumeYes = isset($options['yes']);

echo "TechBorrow - create admin account", PHP_EOL;
require_once __DIR__ . '/../config/database.php';
if (techborrowDbDriver() === 'sqlite') {
    require_once __DIR__ . '/../config/sqlite.php';
    $live = false; // SQLite: one database file, no local/live distinction
    echo 'Target database: SQLite file ', techborrowSqlitePath(techborrowDbLocalConfig()), PHP_EOL, PHP_EOL;
} else {
    echo 'Target database: ', $live ? 'LIVE (config/database.local.php)' : 'local XAMPP (techborrow_db on 127.0.0.1)', PHP_EOL, PHP_EOL;
}

$input = [
    'email' => $options['email'] ?? tbPrompt('Email'),
    'promote' => isset($options['promote']),
    'generate_password' => isset($options['generate-password']),
];

try {
    $db = tbConnect($live);
} catch (Throwable $e) {
    fwrite(STDERR, "Database connection failed. Is MySQL running in XAMPP?\n");
    exit(2);
}

// Only ask for the remaining details when a new account will actually be created.
$check = $db->prepare('SELECT role FROM users WHERE email = :email LIMIT 1');
$check->execute(['email' => strtolower(trim((string) $input['email']))]);
$existingRole = $check->fetchColumn();

if ($existingRole === false) {
    $input['name'] = $options['name'] ?? tbPrompt('Full name');
    // With --password-stdin, standard input carries only the password, so the department is never prompted for.
    $input['department'] = $options['department'] ?? (isset($options['password-stdin']) ? '' : tbPrompt('Department (optional)'));

    if (isset($options['password-stdin'])) {
        $line = fgets(STDIN);
        $input['password'] = $line === false ? '' : rtrim($line, "\r\n");
    } elseif (!$input['generate_password']) {
        $input['password'] = tbPromptHidden('Password (min ' . TB_MIN_PASSWORD_LENGTH . ' characters)');
        $input['password_confirm'] = tbPromptHidden('Confirm password');
    }
} elseif (!$input['promote']) {
    fwrite(STDERR, 'An account with that email already exists (role: ' . $existingRole . "). Re-run with --promote to make it an admin.\n");
    exit(1);
}

if (!$assumeYes) {
    $action = $existingRole === false ? 'Create admin' : 'Promote existing ' . $existingRole . ' to admin';
    $confirmWord = $live ? 'LIVE' : 'y';
    $answer = tbPrompt($action . ' "' . $input['email'] . '"' . ($live ? ' on the LIVE database? Type LIVE to confirm' : '? (y/N)'));
    if (($live && $answer !== 'LIVE') || (!$live && strtolower($answer) !== $confirmWord)) {
        echo "Cancelled.", PHP_EOL;
        exit(1);
    }
}

try {
    [$code, $message, $generated] = tbCreateAdmin($db, $input);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database error: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

if ($code !== 0) {
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

echo $message, PHP_EOL;
if ($generated !== null) {
    echo PHP_EOL, 'Generated password (shown once, store it securely): ', $generated, PHP_EOL;
}
exit(0);
