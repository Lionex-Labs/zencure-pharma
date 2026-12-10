<?php
/**
 * Admin authentication: single shared password, PHP session, CSRF tokens
 * and a simple per-IP lockout after repeated failed logins.
 *
 * The password hash lives in includes/config.php, which is NOT tracked in git
 * (see includes/config.example.php). Create it on the server once.
 */

declare(strict_types=1);

require_once __DIR__ . '/products.php';

const ZC_MAX_LOGIN_ATTEMPTS = 5;
const ZC_LOCKOUT_SECONDS = 15 * 60;
const ZC_SESSION_IDLE_SECONDS = 2 * 60 * 60;

function admin_config_file(): string
{
    return zc_path('config');
}

function admin_password_hash(): ?string
{
    if (!is_file(admin_config_file())) {
        return null;
    }
    $config = require admin_config_file();
    $hash = is_array($config) ? ($config['admin_password_hash'] ?? '') : '';
    return is_string($hash) && $hash !== '' ? $hash : null;
}

function admin_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('zc_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin/',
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
    return !empty($_SESSION['admin']);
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
function attempt_login(string $password, string $ip): ?string
{
    $hash = admin_password_hash();
    if ($hash === null) {
        return 'Admin password is not configured yet.';
    }
    if (login_locked($ip)) {
        return 'Too many failed attempts. Try again in 15 minutes.';
    }
    if (!password_verify($password, $hash)) {
        record_failed_login($ip);
        return 'Incorrect password.';
    }
    clear_failed_logins($ip);
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return null;
}
