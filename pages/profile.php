<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$me = current_user();
$errors = [];
if (is_post()) {
    csrf_check();
    $name = trim((string)($_POST['full_name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $cur = (string)($_POST['current_password'] ?? '');
    $new = (string)($_POST['new_password'] ?? '');
    $new2 = (string)($_POST['new_password2'] ?? '');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email address is not valid.';
    if ($new !== '') {
        if (!password_verify($cur, $me['password_hash'])) $errors[] = 'Current password is incorrect.';
        if ($new !== $new2) $errors[] = 'New passwords do not match.';
        if ($p = password_problem($new)) $errors[] = $p;
    }
    if (!$errors) {
        db()->prepare('UPDATE users SET full_name = ?, email = ? WHERE id = ?')->execute([$name, $email, $me['id']]);
        if ($new !== '') {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            session_regenerate_id(true);
            log_activity('password_change');
        }
        flash('success', 'Profile updated.');
        redirect(url_for('profile'));
    }
}
layout_start('My Profile', 'profile');
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
<form method="post" class="card" style="max-width:760px">
  <?= csrf_field() ?>
  <div class="card-h"><div><h3>@<?= e($me['username']) ?></h3><div class="sub">Role: <?= e(ucfirst($me['role'])) ?> · last sign-in <?= e(time_ago($me['last_login'])) ?></div></div></div>
  <div class="card-b form-grid">
    <div><label class="lbl">Full name</label><input type="text" name="full_name" value="<?= e($me['full_name']) ?>"></div>
    <div><label class="lbl">Email</label><input type="email" name="email" value="<?= e($me['email']) ?>"></div>
    <div class="full"><label class="lbl">Current password</label><input type="password" name="current_password" autocomplete="current-password"><div class="hint">Only needed to change your password.</div></div>
    <div><label class="lbl">New password</label><input type="password" name="new_password" autocomplete="new-password"></div>
    <div><label class="lbl">Repeat new password</label><input type="password" name="new_password2" autocomplete="new-password"></div>
  </div>
  <div class="card-b actions" style="border-top:1px solid var(--line)"><button class="btn btn-primary" type="submit">Save profile</button></div>
</form>
<?php layout_end();
