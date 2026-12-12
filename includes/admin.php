<?php
/**
 * Admin authentication: one username + password, PHP session, CSRF tokens
 * and a simple per-IP lockout after repeated failed logins.
 *
 * The login lives in storage/admin-user.json (git-ignored, never web-readable).
 * On first use it is created with a default login (admin / admin123) that must
 * be changed after the first sign-in. To reset a forgotten password, delete
 * storage/admin-user.json: the default login comes back.
 */

declare(strict_types=1);

require_once __DIR__ . '/products.php';

const ZC_MAX_LOGIN_ATTEMPTS = 5;
const ZC_LOCKOUT_SECONDS = 15 * 60;
const ZC_SESSION_IDLE_SECONDS = 2 * 60 * 60;

const ZC_DEFAULT_USERNAME = 'admin';
const ZC_DEFAULT_PASSWORD = 'admin123';
const ZC_MIN_PASSWORD_LENGTH = 10;

function admin_user_file(): string
{
    return dirname(zc_path('store')) . '/admin-user.json';
}

function save_admin_user(array $user): void
{
    $dir = dirname(admin_user_file());
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create storage directory.');
    }
    $user = [
        'username' => (string) $user['username'],
        'hash' => (string) $user['hash'],
        'must_change' => (bool) $user['must_change'],
    ];
    // Atomic write (temp file + rename) so a concurrent reader never sees a half-written file.
    $file = admin_user_file();
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($user, JSON_PRETTY_PRINT), LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot write admin user.');
    }
}

/**
 * The admin login. Created with the default credentials if it does not exist yet.
 *
 * @return array{username:string,hash:string,must_change:bool}
 */
function load_admin_user(): array
{
    $file = admin_user_file();
    if (is_file($file)) {
        // Never fall back to the public default when an existing file is unreadable or corrupt.
        $raw = @file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (is_array($data) && is_string($data['username'] ?? null) && is_string($data['hash'] ?? null) && $data['hash'] !== '') {
            return ['username' => $data['username'], 'hash' => $data['hash'], 'must_change' => !empty($data['must_change'])];
        }
        throw new RuntimeException('Admin user file exists but cannot be read. Fix or delete storage/admin-user.json.');
    }
    $user = [
        'username' => ZC_DEFAULT_USERNAME,
        'hash' => password_hash(ZC_DEFAULT_PASSWORD, PASSWORD_DEFAULT),
        'must_change' => true,
    ];
    save_admin_user($user);
    return $user;
}

/** @return string|null error message, or null when changed */
function change_admin_credentials(string $current, string $username, string $new, string $confirm): ?string
{
    $user = load_admin_user();
    if (!password_verify($current, $user['hash'])) {
        return 'Current password is incorrect.';
    }
    $username = trim($username);
    if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $username)) {
        return 'Username must be 3–32 characters: letters, numbers, dot, dash or underscore.';
    }
    if (strlen($new) < ZC_MIN_PASSWORD_LENGTH) {
        return 'New password must be at least ' . ZC_MIN_PASSWORD_LENGTH . ' characters.';
    }
    if ($new !== $confirm) {
        return 'The new passwords do not match.';
    }
    if ($new === ZC_DEFAULT_PASSWORD) {
        return 'Choose a password different from the default one.';
    }
    $newUser = ['username' => $username, 'hash' => password_hash($new, PASSWORD_DEFAULT), 'must_change' => false];
    $wasLoggedIn = admin_logged_in();
    save_admin_user($newUser);
    if ($wasLoggedIn) {
        // Keep this session valid; every other session bound to the old hash is now rejected.
        session_regenerate_id(true);
        $_SESSION['admin_hash'] = $newUser['hash'];
    }
    return null;
}

function admin_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // Scope the cookie to the folder the admin actually lives in (works in a subfolder too).
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'));
    $cookiePath = rtrim($dir, '/') . '/';
    session_name('zc_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    $now = time();
    if (isset($_SESSION['last_seen']) && $now - $_SESSION['last_seen'] > ZC_SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = $now;
}

function admin_logged_in(): bool
{
    if (empty($_SESSION['admin']) || !is_string($_SESSION['admin_hash'] ?? null)) {
        return false;
    }
    // Session is bound to the current credential hash: changing or resetting the login ends old sessions.
    try {
        return hash_equals(load_admin_user()['hash'], $_SESSION['admin_hash']);
    } catch (RuntimeException $e) {
        return false;
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

/* ---- Login lockout --------------------------------------------------------- */

function attempts_file(): string
{
    return dirname(zc_path('store')) . '/login-attempts.json';
}

function load_attempts(): array
{
    $raw = @file_get_contents(attempts_file());
    $data = $raw === false ? [] : json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function save_attempts(array $data): void
{
    $dir = dirname(attempts_file());
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    @file_put_contents(attempts_file(), json_encode($data), LOCK_EX);
}

function client_key(string $ip): string
{
    return hash('sha256', $ip);
}

function login_locked(string $ip, ?int $now = null): bool
{
    $now = $now ?? time();
    $entry = load_attempts()[client_key($ip)] ?? null;
    return $entry !== null
        && $entry['count'] >= ZC_MAX_LOGIN_ATTEMPTS
        && $now - $entry['first'] < ZC_LOCKOUT_SECONDS;
}

function record_failed_login(string $ip, ?int $now = null): void
{
    $now = $now ?? time();
    $data = load_attempts();
    // Drop stale entries so the file can't grow forever.
    foreach ($data as $k => $e) {
        if ($now - $e['first'] >= ZC_LOCKOUT_SECONDS) {
            unset($data[$k]);
        }
    }
    $key = client_key($ip);
    $data[$key] = isset($data[$key])
        ? ['count' => $data[$key]['count'] + 1, 'first' => $data[$key]['first']]
        : ['count' => 1, 'first' => $now];
    save_attempts($data);
}

function clear_failed_logins(string $ip): void
{
    $data = load_attempts();
    unset($data[client_key($ip)]);
    save_attempts($data);
}

/**
 * @return string|null error message, or null on success
 */
function attempt_login(string $username, string $password, string $ip): ?string
{
    if (login_locked($ip)) {
        return 'Too many failed attempts. Try again in 15 minutes.';
    }
    $user = load_admin_user();
    // Always check the password so timing does not reveal whether the username exists.
    $passwordOk = password_verify($password, $user['hash']);
    $usernameOk = hash_equals(strtolower($user['username']), strtolower(trim($username)));
    if (!$passwordOk || !$usernameOk) {
        record_failed_login($ip);
        return 'Incorrect username or password.';
    }
    clear_failed_logins($ip);
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['admin_hash'] = $user['hash'];
    return null;
}
