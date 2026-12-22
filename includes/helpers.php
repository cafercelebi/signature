<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(400);
        exit('Invalid security token. Please go back and reload the page.');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

/* ---------- Settings (secrets encrypted with APP_KEY) ---------- */

const SECRET_SETTINGS = ['google_sa_json', 'dataforseo_password', 'cron_token', 'psi_api_key', 'anthropic_api_key'];

function encrypt_secret(string $plain): string
{
    $key = hex2bin(cfg('app_key'));
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return 'enc:' . base64_encode($iv . $tag . $ct);
}

function decrypt_secret(string $stored): string
{
    if (strpos($stored, 'enc:') !== 0) {
        return $stored;
    }
    $raw = base64_decode(substr($stored, 4));
    $key = hex2bin(cfg('app_key'));
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ct = substr($raw, 28);
    $p = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $p === false ? '' : $p;
}

function setting(string $k, $default = '')
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT k, v FROM settings') as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    if (!array_key_exists($k, $cache) || $cache[$k] === null || $cache[$k] === '') {
        return $default;
    }
    return in_array($k, SECRET_SETTINGS, true) ? decrypt_secret($cache[$k]) : $cache[$k];
}

function set_setting(string $k, ?string $v): void
{
    if ($v !== null && $v !== '' && in_array($k, SECRET_SETTINGS, true)) {
        $v = encrypt_secret($v);
    }
    $st = db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)');
    $st->execute([$k, $v]);
}

function log_activity(string $action, string $detail = '', string $status = 'ok', ?int $userId = null): void
{
    try {
        $uid = $userId ?? (current_user()['id'] ?? null);
        $st = db()->prepare('INSERT INTO activity_log (user_id, action, detail, status, ip) VALUES (?,?,?,?,?)');
        $st->execute([$uid, $action, mb_substr($detail, 0, 5000), $status, client_ip()]);
    } catch (Throwable $ex) {
        // never break the app because of logging
    }
}

/* ---------- Formatting ---------- */

function fmt_num($n, int $dec = 0): string
{
    if ($n === null || $n === '') {
        return '–';
    }
    return number_format((float)$n, $dec);
}

function fmt_delta(?float $cur, ?float $prev, bool $lowerIsBetter = false): string
{
    if ($cur === null || $prev === null || $prev == 0.0) {
        return '<span class="delta neutral">–</span>';
    }
    $pct = ($cur - $prev) / abs($prev) * 100;
    $good = $lowerIsBetter ? $pct < 0 : $pct > 0;
    $cls = abs($pct) < 0.5 ? 'neutral' : ($good ? 'up' : 'down');
    $arrow = $pct > 0 ? '▲' : ($pct < 0 ? '▼' : '•');
    return '<span class="delta ' . $cls . '">' . $arrow . ' ' . number_format(abs($pct), 1) . '%</span>';
}

function time_ago(?string $dt): string
{
    if (!$dt) {
        return 'never';
    }
    $s = time() - strtotime($dt);
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' h ago';
    return floor($s / 86400) . ' d ago';
}

function short_url(string $url, string $base = ''): string
{
    $p = parse_url($url);
    $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    return $path === '' ? '/' : $path;
}

function change_label(string $type): string
{
    $map = [
        'url_added' => 'New URL',
        'url_removed' => 'Removed URL',
        'title' => 'Title changed',
        'meta_description' => 'Meta description changed',
        'h1' => 'H1 changed',
        'canonical' => 'Canonical changed',
        'robots' => 'Robots meta changed',
        'status_code' => 'HTTP status changed',
        'content' => 'Content changed',
        'word_count' => 'Word count changed',
    ];
    return $map[$type] ?? ucfirst(str_replace('_', ' ', $type));
}

function visible_sites(): array
{
    $u = current_user();
    if (!$u) {
        return [];
    }
    if ($u['role'] === 'admin' || (int)$u['all_sites'] === 1) {
        return db()->query('SELECT * FROM sites WHERE active = 1 ORDER BY name')->fetchAll();
    }
    $st = db()->prepare('SELECT s.* FROM sites s JOIN user_sites us ON us.site_id = s.id WHERE s.active = 1 AND us.user_id = ? ORDER BY s.name');
    $st->execute([$u['id']]);
    return $st->fetchAll();
}

function pick_site(array $sites): ?array
{
    if (!$sites) {
        return null;
    }
    $want = (int)($_GET['site'] ?? ($_SESSION['site_id'] ?? 0));
    foreach ($sites as $s) {
        if ((int)$s['id'] === $want) {
            $_SESSION['site_id'] = (int)$s['id'];
            return $s;
        }
    }
    $_SESSION['site_id'] = (int)$sites[0]['id'];
    return $sites[0];
}

function url_for(string $page, array $params = []): string
{
    $params = array_merge(['p' => $page], $params);
    return 'index.php?' . http_build_query($params);
}

/* ---------- Schema upgrades for existing installs (schema.sql only runs on install) ---------- */

function migrate(): void
{
    $v = (int)setting('schema_version', '1');
    if ($v >= 8) {
        return;
    }
    $sql = [];
    if ($v < 2) {
        $sql = [
            "ALTER TABLE sites ADD COLUMN target_keywords TEXT NULL",
            "ALTER TABLE sites ADD COLUMN competitors TEXT NULL",
            "ALTER TABLE metrics_daily ADD COLUMN ga_conversions INT NULL",
            "CREATE TABLE IF NOT EXISTS work_log (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL,
              site_id INT UNSIGNED NULL, work_date DATE NOT NULL, note TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY (work_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS keyword_ranks (site_id INT UNSIGNED NOT NULL, keyword VARCHAR(190) NOT NULL, d DATE NOT NULL,
              position DECIMAL(8,2) NULL, clicks INT NOT NULL DEFAULT 0, impressions INT NOT NULL DEFAULT 0,
              PRIMARY KEY (site_id, keyword, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS site_health (site_id INT UNSIGNED NOT NULL, d DATE NOT NULL, http_status INT NOT NULL DEFAULT 0,
              ssl_days INT NULL, ai_blocked VARCHAR(255) NOT NULL DEFAULT '', psi_score INT NULL, lcp_ms INT NULL, cls DECIMAL(6,3) NULL,
              checked_at DATETIME NOT NULL, PRIMARY KEY (site_id, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS competitor_snapshots (site_id INT UNSIGNED NOT NULL, domain VARCHAR(190) NOT NULL, d DATE NOT NULL,
              organic_keywords INT NULL, organic_traffic_est INT NULL, top10 INT NULL, domain_rank INT NULL, backlinks INT NULL,
              PRIMARY KEY (site_id, domain, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }
    if ($v < 3) {
        // Windsor.ai was removed: drop its stored key, move anyone using it to Google
        $sql[] = "DELETE FROM settings WHERE k = 'windsor_api_key'";
        $sql[] = "UPDATE settings SET v = 'google' WHERE k = 'data_source' AND v = 'windsor'";
    }
    if ($v < 4) {
        foreach (['ga_paid INT NULL', 'ads_clicks INT NULL', 'ads_cost DECIMAL(12,2) NULL', 'conv_organic INT NULL', 'conv_paid INT NULL'] as $col) {
            $sql[] = "ALTER TABLE metrics_daily ADD COLUMN $col";
        }
    }
    if ($v < 5) {
        $sql[] = "CREATE TABLE IF NOT EXISTS page_trends (site_id INT UNSIGNED NOT NULL, page VARCHAR(700) NOT NULL,
          clicks_cur INT NOT NULL DEFAULT 0, clicks_prev INT NOT NULL DEFAULT 0, impr_cur INT NOT NULL DEFAULT 0, impr_prev INT NOT NULL DEFAULT 0,
          pos_cur DECIMAL(8,2) NULL, pos_prev DECIMAL(8,2) NULL, updated_at DATETIME NOT NULL, KEY (site_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql[] = "CREATE TABLE IF NOT EXISTS backlink_changes (site_id INT UNSIGNED NOT NULL, status VARCHAR(4) NOT NULL,
          url_from TEXT NOT NULL, url_to TEXT NOT NULL, domain_from VARCHAR(255) NOT NULL DEFAULT '', anchor VARCHAR(500) NOT NULL DEFAULT '',
          dofollow TINYINT(1) NOT NULL DEFAULT 0, domain_rank INT NULL, seen DATE NULL, fetched_at DATETIME NOT NULL, KEY (site_id, status))
          ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
    if ($v < 6) {
        foreach (["category VARCHAR(30) NOT NULL DEFAULT 'Other'", "title VARCHAR(200) NOT NULL DEFAULT ''",
                  'hours DECIMAL(5,2) NULL', "page VARCHAR(500) NOT NULL DEFAULT ''"] as $col) {
            $sql[] = "ALTER TABLE work_log ADD COLUMN $col";
        }
    }
    if ($v < 7) {
        $sql[] = "CREATE TABLE IF NOT EXISTS aeo_scores (site_id INT UNSIGNED NOT NULL, d DATE NOT NULL, passed INT NOT NULL, total INT NOT NULL,
          failed TEXT NOT NULL, PRIMARY KEY (site_id, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql[] = "CREATE TABLE IF NOT EXISTS ai_traffic (site_id INT UNSIGNED NOT NULL, d DATE NOT NULL, source VARCHAR(30) NOT NULL,
          page VARCHAR(500) NOT NULL DEFAULT '', sessions INT NOT NULL DEFAULT 0, key_events INT NOT NULL DEFAULT 0, KEY (site_id, d))
          ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql[] = "CREATE TABLE IF NOT EXISTS question_queries (site_id INT UNSIGNED NOT NULL, d DATE NOT NULL, query VARCHAR(255) NOT NULL,
          page VARCHAR(500) NOT NULL DEFAULT '', clicks INT NOT NULL DEFAULT 0, impressions INT NOT NULL DEFAULT 0, position DECIMAL(8,2) NULL,
          KEY (site_id, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql[] = "CREATE TABLE IF NOT EXISTS ai_overviews (site_id INT UNSIGNED NOT NULL, keyword VARCHAR(190) NOT NULL, d DATE NOT NULL,
          has_overview TINYINT(1) NOT NULL DEFAULT 0, cited TINYINT(1) NOT NULL DEFAULT 0, cited_url VARCHAR(500) NOT NULL DEFAULT '',
          organic_pos INT NULL, PRIMARY KEY (site_id, keyword, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
    if ($v < 8) {
        $sql[] = "CREATE TABLE IF NOT EXISTS query_pages (site_id INT UNSIGNED NOT NULL, query VARCHAR(255) NOT NULL, page VARCHAR(500) NOT NULL,
          clicks INT NOT NULL DEFAULT 0, impressions INT NOT NULL DEFAULT 0, position DECIMAL(8,2) NULL, KEY (site_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $sql[] = "CREATE TABLE IF NOT EXISTS page_daily (site_id INT UNSIGNED NOT NULL, page VARCHAR(500) NOT NULL, d DATE NOT NULL,
          clicks INT NOT NULL DEFAULT 0, impressions INT NOT NULL DEFAULT 0, position DECIMAL(8,2) NULL, KEY (site_id, page(100), d))
          ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }
    foreach ($sql as $q) {
        try {
            db()->exec($q);
        } catch (PDOException $ex) {
            if ((int)($ex->errorInfo[1] ?? 0) !== 1060) throw $ex; // 1060 = column already exists
        }
    }
    set_setting('schema_version', '8');
}
