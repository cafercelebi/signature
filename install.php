<?php
/**
 * Signature CRM – one-time installer.
 * Creates config.php, database tables and the first admin account.
 * Delete this file after installation.
 */
declare(strict_types=1);

$root = __DIR__;
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

$installed = is_file("$root/config.php");
$errors = [];
$done = false;

$checks = [
    'PHP 7.4 or newer' => version_compare(PHP_VERSION, '7.4.0', '>='),
    'PDO MySQL extension' => extension_loaded('pdo_mysql'),
    'cURL extension' => extension_loaded('curl'),
    'OpenSSL extension' => extension_loaded('openssl'),
    'DOM / XML extension' => extension_loaded('dom') && extension_loaded('simplexml'),
    'mbstring extension' => extension_loaded('mbstring'),
    'Folder is writable (for config.php)' => is_writable($root),
    'storage/ folder is writable' => is_writable("$root/storage"),
];
$allOk = !in_array(false, $checks, true);

$v = [
    'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => '', 'db_pass' => '',
    'admin_user' => 'admin', 'admin_name' => '', 'admin_email' => '', 'timezone' => 'Australia/Melbourne', 'seed' => '1',
];

if (!$installed && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    foreach ($v as $k => $_) {
        $v[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $v['db_pass'] = (string)($_POST['db_pass'] ?? '');
    $pw = (string)($_POST['admin_pass'] ?? '');
    $pw2 = (string)($_POST['admin_pass2'] ?? '');
    if (!$allOk) $errors[] = 'Please fix the server requirements first.';
    if ($v['db_name'] === '' || $v['db_user'] === '') $errors[] = 'Database name and user are required.';
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', strtolower($v['admin_user']))) $errors[] = 'Admin username: 3–60 letters, numbers, dot, dash or underscore.';
    if (strlen($pw) < 10 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) $errors[] = 'Admin password must be at least 10 characters with letters and numbers.';
    if ($pw !== $pw2) $errors[] = 'Admin passwords do not match.';
    if (!in_array($v['timezone'], timezone_identifiers_list(), true)) $errors[] = 'Unknown time zone.';

    if (!$errors) {
        try {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $v['db_host'], (int)$v['db_port'], $v['db_name']),
                $v['db_user'], $v['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $sql = file_get_contents("$root/includes/schema.sql");
            foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
                $pdo->exec($stmt);
            }
            $exists = $pdo->prepare('SELECT id FROM users WHERE username = ?');
            $exists->execute([strtolower($v['admin_user'])]);
            if (!$exists->fetch()) {
                $pdo->prepare("INSERT INTO users (username, full_name, email, role, password_hash) VALUES (?,?,?,'admin',?)")
                    ->execute([strtolower($v['admin_user']), $v['admin_name'], $v['admin_email'], password_hash($pw, PASSWORD_DEFAULT)]);
            }
            if ($v['seed'] === '1' && (int)$pdo->query('SELECT COUNT(*) FROM sites')->fetchColumn() === 0) {
                $ins = $pdo->prepare('INSERT INTO sites (name, base_url, sitemap_url, gsc_property, ga4_property, key_pages, color, active, crawl_enabled) VALUES (?,?,?,?,?,?,?,?,?)');
                $ins->execute(['Signature Chauffeurs', 'https://signaturechauffeurs.com.au', '', 'sc-domain:signaturechauffeurs.com.au', '371277676', "/\n", '#6d4aff', 1, 1]);
                $ins->execute(['Signature Limousines', 'https://signaturelimousines.com.au', '', 'https://signaturelimousines.com.au/', '540588643', "/\n", '#f59e0b', 1, 1]);
                $ins->execute(['Signature Garage', 'https://signaturegarage.com.au', '', 'https://signaturegarage.com.au/', '', "/\n", '#10b981', 1, 1]);
            }
            $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute(['cron_token', bin2hex(random_bytes(20))]);

            $config = [
                'db_host' => $v['db_host'], 'db_port' => (int)$v['db_port'], 'db_name' => $v['db_name'],
                'db_user' => $v['db_user'], 'db_pass' => $v['db_pass'],
                'app_key' => bin2hex(random_bytes(32)),
                'timezone' => $v['timezone'],
                'debug' => false,
            ];
            $php = "<?php\n// Signature CRM configuration – generated " . date('Y-m-d H:i') . "\n// Keep this file private. app_key encrypts API secrets: do not change it after setup.\nreturn " . var_export($config, true) . ";\n";
            if (file_put_contents("$root/config.php", $php, LOCK_EX) === false) {
                throw new RuntimeException('Could not write config.php. Check folder permissions.');
            }
            @chmod("$root/config.php", 0640);
            $done = true;
        } catch (Throwable $ex) {
            $errors[] = 'Installation failed: ' . $ex->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Install · Signature CRM</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/app.css">
<style>body{background:linear-gradient(135deg,#0b1026,#2a1a6e 60%,#004e6e)}.wrap{max-width:860px;margin:40px auto;padding:0 16px}</style>
</head>
<body>
<div class="wrap">
  <div class="brand" style="padding:0 0 20px"><div class="brand-mark">S</div><div><div class="brand-name">Signature CRM</div><div class="brand-sub">Installation</div></div></div>

<?php if ($installed && !$done): ?>
  <div class="card"><div class="card-b"><h2>Already installed</h2><p>config.php exists. For security, delete <b>install.php</b> from the server.</p><a class="btn btn-primary" href="login.php">Go to sign in</a></div></div>
<?php elseif ($done): ?>
  <div class="card"><div class="card-b">
    <h2 style="margin-bottom:8px">✅ Installation complete</h2>
    <p>Sign in with the admin account you just created.</p>
    <div class="alert alert-warning"><b>Important:</b> delete <code>install.php</code> from the server now (cPanel → File Manager).</div>
    <a class="btn btn-primary" href="login.php">Go to sign in</a>
  </div></div>
<?php else: ?>
  <div class="card" style="margin-bottom:20px"><div class="card-h"><h3>1 · Server requirements</h3></div><div class="card-b">
    <?php foreach ($checks as $label => $ok): ?>
      <div style="padding:4px 0"><span class="badge <?= $ok ? 'b-ok' : 'b-error' ?>"><?= $ok ? 'OK' : 'Missing' ?></span> <?= h($label) ?></div>
    <?php endforeach; ?>
    <?php if (!$allOk): ?><p class="muted">Enable missing PHP extensions in cPanel → “Select PHP Version” → Extensions, or fix folder permissions (755).</p><?php endif; ?>
  </div></div>

  <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= h($er) ?></div><?php endforeach; ?>
  <form method="post" class="card" autocomplete="off">
    <div class="card-h"><h3>2 · MySQL database</h3><span class="sub">Create it in cPanel → MySQL® Databases</span></div>
    <div class="card-b form-grid">
      <div><label class="lbl">Database host</label><input type="text" name="db_host" value="<?= h($v['db_host']) ?>"></div>
      <div><label class="lbl">Port</label><input type="text" name="db_port" value="<?= h($v['db_port']) ?>"></div>
      <div><label class="lbl">Database name</label><input type="text" name="db_name" value="<?= h($v['db_name']) ?>" placeholder="cpaneluser_crm" required></div>
      <div><label class="lbl">Database user</label><input type="text" name="db_user" value="<?= h($v['db_user']) ?>" placeholder="cpaneluser_crmuser" required></div>
      <div class="full"><label class="lbl">Database password</label><input type="password" name="db_pass"></div>
    </div>
    <div class="card-h" style="border-top:1px solid var(--line)"><h3>3 · Administrator account</h3></div>
    <div class="card-b form-grid">
      <div><label class="lbl">Username</label><input type="text" name="admin_user" value="<?= h($v['admin_user']) ?>" required></div>
      <div><label class="lbl">Full name</label><input type="text" name="admin_name" value="<?= h($v['admin_name']) ?>"></div>
      <div class="full"><label class="lbl">Email</label><input type="email" name="admin_email" value="<?= h($v['admin_email']) ?>"></div>
      <div><label class="lbl">Password</label><input type="password" name="admin_pass" required autocomplete="new-password"><div class="hint">10+ characters, letters and numbers.</div></div>
      <div><label class="lbl">Repeat password</label><input type="password" name="admin_pass2" required autocomplete="new-password"></div>
    </div>
    <div class="card-h" style="border-top:1px solid var(--line)"><h3>4 · Preferences</h3></div>
    <div class="card-b form-grid">
      <div><label class="lbl">Time zone</label><input type="text" name="timezone" value="<?= h($v['timezone']) ?>"></div>
      <div style="align-self:end"><label class="check"><input type="checkbox" name="seed" value="1" <?= $v['seed'] === '1' ? 'checked' : '' ?>> Add the Signature websites (Chauffeurs, Limousines, Garage)</label></div>
    </div>
    <div class="card-b" style="border-top:1px solid var(--line)"><button class="btn btn-primary" type="submit" <?= $allOk ? '' : 'disabled' ?>>Install Signature CRM</button></div>
  </form>
<?php endif; ?>
</div>
</body>
</html>
