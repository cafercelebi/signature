<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('index.php');
}
$error = '';
$username = '';
if (is_post()) {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    [$ok, $error] = attempt_login($username, $password);
    if ($ok) {
        redirect('index.php');
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign in · <?= e(APP_NAME) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/app.css?v=<?= APP_VERSION ?>">
</head>
<body>
<div class="auth-page">
  <section class="auth-art">
    <div class="brand" style="padding:0">
      <div class="brand-mark">S</div>
      <div><div class="brand-name">Signature</div><div class="brand-sub">Group of Companies</div></div>
    </div>
    <div>
      <h2>Every change. Every click. One command centre.</h2>
      <p>Daily website change reports, Search Console and Google Analytics performance for all Signature websites, in one place.</p>
    </div>
    <div class="auth-feats">
      <div><b>Daily change radar</b><span>New &amp; removed pages, titles, meta, H1 and content.</span></div>
      <div><b>Organic growth</b><span>Clicks, impressions, positions and organic sessions.</span></div>
      <div><b>Keyword intelligence</b><span>Top queries, top pages and ranking keywords.</span></div>
      <div><b>Multi-site</b><span>Chauffeurs, Limousines, Garage and more.</span></div>
    </div>
  </section>
  <section class="auth-form-side">
    <div class="auth-card">
      <h1>Welcome back</h1>
      <p class="lead">Sign in to your Signature CRM account.</p>
      <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="on">
        <?= csrf_field() ?>
        <div class="field">
          <label class="lbl" for="username">Username or email</label>
          <input type="text" id="username" name="username" value="<?= e($username) ?>" required autofocus autocomplete="username">
        </div>
        <div class="field">
          <label class="lbl" for="password">Password</label>
          <input type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-primary" type="submit">Sign in</button>
      </form>
      <div class="auth-foot">Forgot your password? Ask an administrator to reset it.<br>&copy; <?= date('Y') ?> Signature Group of Companies</div>
    </div>
  </section>
</div>
</body>
</html>
