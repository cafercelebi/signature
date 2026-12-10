<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$me = current_user();
if (is_post()) {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if ($id === (int)$me['id'] && in_array($action, ['delete', 'toggle'], true)) {
        flash('error', 'You cannot disable or delete your own account.');
    } elseif ($action === 'delete' && $id) {
        db()->prepare('DELETE FROM user_sites WHERE user_id = ?')->execute([$id]);
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        log_activity('user_delete', "User #$id");
        flash('success', 'User deleted.');
    } elseif ($action === 'toggle' && $id) {
        db()->prepare('UPDATE users SET active = 1 - active WHERE id = ?')->execute([$id]);
        log_activity('user_toggle', "User #$id");
        flash('success', 'User status updated.');
    }
    redirect(url_for('users'));
}

$rows = db()->query('SELECT * FROM users ORDER BY role, username')->fetchAll();
layout_start('Users', 'users');
?>
<div class="toolbar">
  <p class="muted" style="margin:0"><b>Admins</b> manage websites, users and API settings. <b>Users</b> can view dashboards and reports for the websites they are given.</p>
  <div class="spacer"></div>
  <a class="btn btn-primary" href="<?= e(url_for('user_edit')) ?>"><?= icon('plus') ?> Add user</a>
</div>
<div class="card table-wrap">
  <table class="t">
    <thead><tr><th>User</th><th>Role</th><th>Website access</th><th>Last sign-in</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $u): ?>
      <tr>
        <td><div style="display:flex;gap:10px;align-items:center"><div class="avatar"><?= e(strtoupper(mb_substr($u['full_name'] ?: $u['username'], 0, 1))) ?></div>
          <div><b><?= e($u['full_name'] ?: $u['username']) ?></b><div class="muted">@<?= e($u['username']) ?><?= $u['email'] ? ' · ' . e($u['email']) : '' ?></div></div></div></td>
        <td><span class="badge b-<?= e($u['role']) ?>"><?= e(ucfirst($u['role'])) ?></span></td>
        <td><?php if ($u['role'] === 'admin' || $u['all_sites']): ?>All websites<?php else:
            $st = db()->prepare('SELECT s.name FROM sites s JOIN user_sites us ON us.site_id = s.id WHERE us.user_id = ?');
            $st->execute([$u['id']]);
            $names = $st->fetchAll(PDO::FETCH_COLUMN);
            echo $names ? e(implode(', ', $names)) : '<span class="muted">none</span>';
          endif; ?></td>
        <td><?= e(time_ago($u['last_login'])) ?></td>
        <td><?= $u['active'] ? '<span class="badge b-ok">active</span>' : '<span class="badge b-muted">disabled</span>' ?></td>
        <td class="actions" style="justify-content:flex-end">
          <a class="btn btn-light btn-sm" href="<?= e(url_for('user_edit', ['id' => $u['id']])) ?>">Edit</a>
          <?php if ((int)$u['id'] !== (int)$me['id']): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="toggle">
              <button class="btn btn-light btn-sm" type="submit"><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><input type="hidden" name="action" value="delete">
              <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete user <?= e($u['username']) ?>?">Delete</button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php layout_end();
