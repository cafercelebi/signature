<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (PHP_SAPI === 'cli' || empty($_SESSION['uid'])) {
        return null;
    }
    // idle timeout: 8 hours
    if (!empty($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 8 * 3600) {
        logout_user();
        return null;
    }
    $_SESSION['last_seen'] = time();
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
    $st->execute([$_SESSION['uid']]);
    $user = $st->fetch() ?: null;
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        redirect('login.php');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        flash('error', 'You need administrator rights to open that page.');
        redirect('index.php');
    }
    return $u;
}

function is_admin(): bool
{
    $u = current_user();
    return $u && $u['role'] === 'admin';
}

function too_many_attempts(string $ip): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
    $st->execute([$ip]);
    return (int)$st->fetchColumn() >= 8;
}

function attempt_login(string $username, string $password): array
{
    $ip = client_ip();
    if (too_many_attempts($ip)) {
        return [false, 'Too many failed attempts. Please wait 15 minutes and try again.'];
    }
    $st = db()->prepare('SELECT * FROM users WHERE (username = ? OR email = ?) AND active = 1 LIMIT 1');
    $st->execute([$username, $username]);
    $u = $st->fetch();
    if (!$u || !password_verify($password, $u['password_hash'])) {
        db()->prepare('INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?,?,NOW())')
            ->execute([$ip, mb_substr($username, 0, 60)]);
        log_activity('login_failed', 'Username: ' . $username, 'error', null);
        return [false, 'Invalid username or password.'];
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['last_seen'] = time();
    db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$u['id']]);
    db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
    log_activity('login', '', 'ok', (int)$u['id']);
    return [true, ''];
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function password_problem(string $pw): ?string
{
    if (strlen($pw) < 10) {
        return 'Password must be at least 10 characters.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Password must contain letters and numbers.';
    }
    return null;
}
