<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$me = current_user();
$id = (int)($_GET['id'] ?? 0);
$u = ['id' => 0, 'username' => '', 'full_name' => '', 'email' => '', 'role' => 'user', 'active' => 1, 'all_sites' => 1];
$assigned = [];
if ($id) {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetch() ?: $u;
    $st = db()->prepare('SELECT site_id FROM user_sites WHERE user_id = ?');
    $st->execute([$id]);
    $assigned = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
$allSites = db()->query('SELECT id, name, color FROM sites ORDER BY name')->fetchAll();
$errors = [];

if (is_post()) {
    csrf_check();
    $in = [
        'username' => strtolower(trim((string)($_POST['username'] ?? ''))),
        'full_name' => trim((string)($_POST['full_name'] ?? '')),
        'email' => trim((string)($_POST['email'] ?? '')),
        'role' => ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user',
        'all_sites' => isset($_POST['all_sites']) ? 1 : 0,
    ];
    $pw = (string)($_POST['password'] ?? '');
    $assigned = array_map('intval', (array)($_POST['sites'] ?? []));
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $in['username'])) $errors[] = 'Username must be 3–60 characters: letters, numbers, dot, dash or underscore.';
    if ($in['email'] !== '' && !filter_var($in['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Email address is not valid.';
    if ($id === (int)$me['id'] && $in['role'] !== 'admin') $errors[] = 'You cannot remove your own admin role.';
    if (!$id || $pw !== '') {
        if ($p = password_problem($pw)) $errors[] = $p;
    }
    $dup = db()->prepare('SELECT id FROM users WHERE username = ? AND id <> ?');
    $dup->execute([$in['username'], $id]);
    if ($dup->fetch()) $errors[] = 'That username is already taken.';

    if (!$errors) {
        $pdo = db();
        if ($id) {
            $pdo->prepare('UPDATE users SET username=?, full_name=?, email=?, role=?, all_sites=? WHERE id=?')
                ->execute([$in['username'], $in['full_name'], $in['email'], $in['role'], $in['all_sites'], $id]);
            if ($pw !== '') {
                $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
            }
        } else {
            $pdo->prepare('INSERT INTO users (username, full_name, email, role, all_sites, password_hash) VALUES (?,?,?,?,?,?)')
                ->execute([$in['username'], $in['full_name'], $in['email'], $in['role'], $in['all_sites'], password_hash($pw, PASSWORD_DEFAULT)]);
            $id = (int)$pdo->lastInsertId();
        }
        $pdo->prepare('DELETE FROM user_sites WHERE user_id = ?')->execute([$id]);
        if (!$in['all_sites']) {
            $ins = $pdo->prepare('INSERT INTO user_sites (user_id, site_id) VALUES (?,?)');
            foreach (array_unique($assigned) as $sid) $ins->execute([$id, $sid]);
        }
        log_activity($u['id'] ? 'user_update' : 'user_create', $in['username'] . ' (' . $in['role'] . ')');
        flash('success', 'User saved.');
        redirect(url_for('users'));
    }
    $u = array_merge($u, $in);
}

layout_start($id ? 'Edit user' : 'Add user', 'users');
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
<form method="post" class="card" autocomplete="off">
  <?= csrf_field() ?>
  <div class="card-h"><h3>Account</h3></div>
  <div class="card-b form-grid">
    <div><label class="lbl">Full name</label><input type="text" name="full_name" value="<?= e($u['full_name']) ?>"></div>
    <div><label class="lbl">Username</label><input type="text" name="username" value="<?= e($u['username']) ?>" required autocomplete="off"></div>
    <div><label class="lbl">Email</label><input type="email" name="email" value="<?= e($u['email']) ?>"></div>
    <div><label class="lbl">Role</label>
      <select name="role"><option value="user" <?= $u['role'] === 'user' ? 'selected' : '' ?>>User – view dashboards &amp; reports</option>
        <option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Admin – full access</option></select></div>
    <div class="full"><label class="lbl"><?= $id ? 'New password (leave empty to keep current)' : 'Password' ?></label>
      <input type="password" name="password" autocomplete="new-password" <?= $id ? '' : 'required' ?>>
      <div class="hint">At least 10 characters with letters and numbers.</div></div>
  </div>
  <div class="card-h" style="border-top:1px solid var(--line)"><h3>Website access</h3></div>
  <div class="card-b">
    <label class="check" style="margin-bottom:12px"><input type="checkbox" name="all_sites" id="allSites" <?= $u['all_sites'] ? 'checked' : '' ?>> Access to all websites (admins always see all)</label>
    <div class="actions" id="siteList">
      <?php foreach ($allSites as $s): ?>
        <label class="pill" style="border:1px solid var(--line);background:#fff"><input type="checkbox" name="sites[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $assigned, true) ? 'checked' : '' ?>>
          <span class="site-dot" style="background:<?= e($s['color']) ?>"></span><?= e($s['name']) ?></label>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card-b actions" style="border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">Save user</button>
    <a class="btn btn-light" href="<?= e(url_for('users')) ?>">Cancel</a>
  </div>
</form>
<script>
(function(){var a=document.getElementById('allSites'),l=document.getElementById('siteList');function t(){l.style.opacity=a.checked?.4:1;l.style.pointerEvents=a.checked?'none':'auto';}a.addEventListener('change',t);t();})();
</script>
<?php layout_end();
