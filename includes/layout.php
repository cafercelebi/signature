<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

function icon(string $name): string
{
    $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/>',
        'changes' => '<path d="M12 8v4l3 3"/><circle cx="12" cy="12" r="9"/>',
        'keywords' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'crawls' => '<path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15.5 6.2L3 16"/><path d="M3 21v-5h5"/>',
        'sites' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18"/>',
        'users' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><path d="M16 4a4 4 0 0 1 0 8"/><path d="M22 21a7 7 0 0 0-4-6.3"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'log' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/><path d="M8 13h8M8 17h5"/>',
        'profile' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'click' => '<path d="m9 9 5 12 1.8-5.2L21 14z"/><path d="M7.2 2.2 8 5.1M5.1 8l-2.9-.8M14 4.1 12 6M6 12l-1.9 2"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'target' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
        'leaf' => '<path d="M11 20A7 7 0 0 1 4 13c0-5 4-9 16-10-1 12-5 16-10 16"/><path d="M2 22c3-4 6-7 10-9"/>',
        'chart' => '<path d="M3 3v18h18"/><path d="m7 15 4-4 3 3 5-6"/>',
        'award' => '<circle cx="12" cy="9" r="6"/><path d="m9 14-2 8 5-3 5 3-2-8"/>',
        'refresh' => '<path d="M3 12a9 9 0 0 1 15.5-6.2L21 8"/><path d="M21 3v5h-5"/>',
        'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
    ][$name] ?? '';
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg>';
}

function layout_start(string $title, string $active, ?array $sites = null, ?array $site = null): void
{
    $u = current_user();
    $nav = [
        ['dashboard', 'Dashboard', 'dashboard'],
        ['changes', 'Site Changes', 'changes'],
        ['keywords', 'Keywords & Pages', 'keywords'],
        ['crawls', 'Crawl History', 'crawls'],
        ['declining', 'Declining Pages', 'chart'],
        ['backlinks', 'Backlinks', 'sites'],
        ['worklog', 'Work Log', 'log'],
    ];
    $actions = [
        ['quick_wins', 'Quick Wins', 'award'],
        ['low_ctr', 'Low CTR Pages', 'click'],
        ['competing', 'Competing Pages', 'sites'],
        ['work_impact', 'Work Impact', 'chart'],
    ];
    $ai = [
        ['aeo', 'AEO Score', 'target'],
        ['ai_traffic', 'AI Traffic', 'click'],
        ['ai_questions', 'Question Searches', 'keywords'],
        ['ai_overviews', 'AI Overviews', 'eye'],
    ];
    $admin = [
        ['sites', 'Websites', 'sites'],
        ['users', 'Users', 'users'],
        ['settings', 'Settings & APIs', 'settings'],
        ['activity', 'Activity Log', 'log'],
    ];
    $initials = strtoupper(mb_substr($u['full_name'] ?: $u['username'], 0, 1));
    $newChanges = 0;
    if ($site) {
        $st = db()->prepare('SELECT COUNT(*) FROM changes WHERE site_id = ? AND detected_at > (NOW() - INTERVAL 1 DAY)');
        $st->execute([$site['id']]);
        $newChanges = (int)$st->fetchColumn();
    }
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> · <?= e(APP_NAME) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/app.css?v=<?= APP_VERSION ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%236d4aff'/><text x='16' y='22' font-size='18' text-anchor='middle' fill='white' font-family='Arial' font-weight='bold'>S</text></svg>">
</head>
<body>
<div class="shell">
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mark">S</div>
      <div><div class="brand-name">Signature</div><div class="brand-sub">Group CRM</div></div>
    </div>
    <div class="nav-label">Insights</div>
    <nav class="nav">
      <?php foreach ($nav as [$p, $label, $ic]): ?>
        <a href="<?= e(url_for($p)) ?>" class="<?= $active === $p ? 'active' : '' ?>"><?= icon($ic) ?><span><?= e($label) ?></span>
          <?php if ($p === 'changes' && $newChanges > 0): ?><span class="badge b-critical"><?= $newChanges ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="nav-label">Action plan</div>
    <nav class="nav">
      <?php foreach ($actions as [$p, $label, $ic]): ?>
        <a href="<?= e(url_for($p)) ?>" class="<?= $active === $p ? 'active' : '' ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="nav-label">AI search (AEO / GEO)</div>
    <nav class="nav">
      <?php foreach ($ai as [$p, $label, $ic]): ?>
        <a href="<?= e(url_for($p)) ?>" class="<?= $active === $p ? 'active' : '' ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <?php if ($u['role'] === 'admin'): ?>
      <div class="nav-label">Administration</div>
      <nav class="nav">
        <?php foreach ($admin as [$p, $label, $ic]): ?>
          <a href="<?= e(url_for($p)) ?>" class="<?= $active === $p ? 'active' : '' ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <div class="nav-label">Account</div>
    <nav class="nav">
      <a href="<?= e(url_for('profile')) ?>" class="<?= $active === 'profile' ? 'active' : '' ?>"><?= icon('profile') ?><span>My Profile</span></a>
      <a href="logout.php"><?= icon('logout') ?><span>Sign out</span></a>
    </nav>
    <div class="sidebar-foot">Signature Group of Companies<br>v<?= APP_VERSION ?> · © 2027</div>
  </aside>
  <div class="main">
    <header class="topbar">
      <button class="menu-toggle" onclick="document.body.classList.toggle('nav-open')" aria-label="Menu"><?= icon('menu') ?></button>
      <h1><?= e($title) ?></h1>
      <div class="spacer"></div>
      <?php if ($sites && $site): ?>
        <form class="site-switch" method="get">
          <input type="hidden" name="p" value="<?= e($active) ?>">
          <span class="site-dot" style="background:<?= e($site['color']) ?>"></span>
          <select name="site" class="compact" onchange="this.form.submit()" aria-label="Website">
            <?php foreach ($sites as $s): ?>
              <option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)$site['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      <?php endif; ?>
      <div class="user-chip">
        <div class="avatar"><?= e($initials) ?></div>
        <div class="meta"><b><?= e($u['full_name'] ?: $u['username']) ?></b><span><?= e($u['role']) ?></span></div>
      </div>
    </header>
    <main class="content">
      <?php foreach (take_flashes() as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
      <?php endforeach; ?>
<?php
}

function layout_end(): void
{
    ?>
    </main>
  </div>
</div>
<script src="assets/js/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
<?php
}

function no_sites_notice(): void
{
    echo '<div class="card"><div class="empty"><b>No websites yet</b>';
    echo is_admin() ? 'Add your first website under <a href="' . e(url_for('sites')) . '">Websites</a>.' : 'Ask an administrator to give you access to a website.';
    echo '</div></div>';
}
