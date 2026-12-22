<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

const WORK_CATEGORIES = [
    'Content' => '#10b981', 'Technical SEO' => '#6d4aff', 'On-page SEO' => '#0ea5e9', 'Link building' => '#f59e0b',
    'Google Ads' => '#f43f5e', 'Reporting' => '#64748b', 'Other' => '#94a3b8',
];

$sites = visible_sites();
$siteIds = array_map(fn($s) => (int)$s['id'], $sites);
$admin = is_admin();
$me = (int)current_user()['id'];
// Everyone logs their own work; admins can also edit or delete other people's entries.
$canManage = fn(array $row): bool => $admin || (int)$row['user_id'] === $me;
$findEntry = function (int $id) {
    $st = db()->prepare('SELECT * FROM work_log WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
};
$errors = [];
$blank = ['id' => 0, 'work_date' => date('Y-m-d'), 'site_id' => 0, 'category' => 'Content', 'title' => '', 'note' => '', 'hours' => '', 'page' => ''];
$in = $blank;

// Load an entry into the form for editing
if (($editId = (int)($_GET['edit'] ?? 0)) && ($row = $findEntry($editId)) && $canManage($row)) {
    $in = array_merge($blank, $row);
}

if (is_post()) {
    csrf_check();
    $target = (int)($_POST['delete'] ?? $_POST['id'] ?? 0);
    if ($target && (!($row = $findEntry($target)) || !$canManage($row))) {
        http_response_code(403);
        flash('error', 'You can only change your own work entries.');
        redirect(url_for('worklog'));
    }
    if (isset($_POST['delete'])) {
        db()->prepare('DELETE FROM work_log WHERE id = ?')->execute([(int)$_POST['delete']]);
        log_activity('worklog_delete', '#' . (int)$_POST['delete']);
        flash('success', 'Entry deleted.');
        redirect(url_for('worklog'));
    }
    $in = [
        'id' => (int)($_POST['id'] ?? 0),
        'work_date' => (string)($_POST['work_date'] ?? ''),
        'site_id' => (int)($_POST['site_id'] ?? 0),
        'category' => (string)($_POST['category'] ?? ''),
        'title' => trim((string)($_POST['title'] ?? '')),
        'note' => trim((string)($_POST['note'] ?? '')),
        'hours' => trim((string)($_POST['hours'] ?? '')),
        // path only: the host's ModSecurity rejects "https://" in form fields
        'page' => trim(preg_replace('#^https?://[^/]+#i', '', (string)($_POST['page'] ?? ''))),
    ];
    $d = DateTime::createFromFormat('Y-m-d', $in['work_date']);
    if (!$d || $d->format('Y-m-d') !== $in['work_date']) $errors[] = 'Date is not valid.';
    if (!in_array($in['site_id'], $siteIds, true)) $errors[] = 'Please choose a website.';
    if (!isset(WORK_CATEGORIES[$in['category']])) $errors[] = 'Please choose a category.';
    if ($in['title'] === '') $errors[] = 'Please add a short title.';
    if ($in['hours'] !== '' && (!is_numeric($in['hours']) || $in['hours'] < 0 || $in['hours'] > 24)) $errors[] = 'Time spent must be between 0 and 24 hours.';
    if (!$errors) {
        $vals = [$in['site_id'], $in['work_date'], $in['category'], mb_substr($in['title'], 0, 200), mb_substr($in['note'], 0, 10000),
            $in['hours'] === '' ? null : round((float)$in['hours'], 2), mb_substr($in['page'], 0, 500)];
        if ($in['id']) {
            db()->prepare('UPDATE work_log SET site_id=?, work_date=?, category=?, title=?, note=?, hours=?, page=? WHERE id=?')
                ->execute([...$vals, $in['id']]);
            log_activity('worklog_update', '#' . $in['id'] . ' ' . $in['title']);
        } else {
            db()->prepare('INSERT INTO work_log (site_id, work_date, category, title, note, hours, page, user_id) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([...$vals, current_user()['id']]);
            log_activity('worklog_add', $in['work_date'] . ' ' . $in['title']);
        }
        flash('success', $in['id'] ? 'Entry updated.' : 'Entry saved.');
        redirect(url_for('worklog', ['month' => substr($in['work_date'], 0, 7)]));
    }
}

// Filters: month, website (only ones the user can access), category
$month = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$fSite = in_array((int)($_GET['site'] ?? 0), $siteIds, true) ? (int)$_GET['site'] : 0;
$fCat = isset(WORK_CATEGORIES[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$where = 'w.work_date BETWEEN ? AND LAST_DAY(?) AND w.site_id IN (' . ($fSite ?: ($siteIds ? implode(',', $siteIds) : '0')) . ')';
$args = ["$month-01", "$month-01"];
if ($fCat !== '') { $where .= ' AND w.category = ?'; $args[] = $fCat; }
$st = db()->prepare("SELECT w.*, u.username, u.full_name, s.name AS site_name, s.color, s.base_url
    FROM work_log w LEFT JOIN users u ON u.id = w.user_id LEFT JOIN sites s ON s.id = w.site_id
    WHERE $where ORDER BY w.work_date DESC, w.id DESC");
$st->execute($args);
$rows = $st->fetchAll();
// Entries saved before categories existed have no title: use the first line of the note.
foreach ($rows as &$r) {
    if ($r['title'] === '') {
        $lines = preg_split('/\R/', trim($r['note']), 2);
        $r['title'] = $lines[0];
        $r['note'] = $lines[1] ?? '';
    }
}
unset($r);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"work-log-$month.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date', 'Website', 'Category', 'Title', 'Details', 'Hours', 'Page', 'By']);
    foreach ($rows as $r) {
        fputcsv($out, [$r['work_date'], $r['site_name'], $r['category'], $r['title'], $r['note'], $r['hours'], $r['page'], $r['full_name'] ?: $r['username']]);
    }
    exit;
}

$hours = array_sum(array_map(fn($r) => (float)$r['hours'], $rows));
$byCat = array_count_values(array_column($rows, 'category'));
arsort($byCat);
$byDay = [];
foreach ($rows as $r) $byDay[$r['work_date']][] = $r;
$qs = ['month' => $month, 'site' => $fSite ?: null, 'cat' => $fCat ?: null];
$showForm = $errors || $in['id'] || isset($_GET['new']);

layout_start('Work Log', 'worklog');
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>

<form class="toolbar" method="get">
  <input type="hidden" name="p" value="worklog">
  <input type="month" name="month" value="<?= e($month) ?>" style="width:auto" onchange="this.form.submit()" aria-label="Month">
  <select name="site" class="compact" onchange="this.form.submit()" aria-label="Website">
    <option value="">All websites</option>
    <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $fSite ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
  </select>
  <select name="cat" class="compact" onchange="this.form.submit()" aria-label="Category">
    <option value="">All categories</option>
    <?php foreach (WORK_CATEGORIES as $c => $col): ?><option <?= $c === $fCat ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
  </select>
  <div class="spacer"></div>
  <a class="btn btn-light btn-sm" href="<?= e(url_for('worklog', array_merge($qs, ['export' => 'csv']))) ?>">Export CSV</a>
  <a class="btn btn-primary btn-sm" href="<?= e(url_for('worklog', array_merge($qs, ['new' => 1]))) ?>#entry"><?= icon('plus') ?> New entry</a>
</form>

<div class="grid kpis">
  <div class="card kpi c-indigo"><div class="icon"><?= icon('log') ?></div><div class="label">Tasks completed</div><div class="value"><?= count($rows) ?></div><div class="foot"><?= e(date('F Y', strtotime("$month-01"))) ?></div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('refresh') ?></div><div class="label">Time logged</div><div class="value"><?= rtrim(rtrim(number_format($hours, 2), '0'), '.') ?> h</div><div class="foot"><?= count($byDay) ?> working day<?= count($byDay) === 1 ? '' : 's' ?></div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('sites') ?></div><div class="label">Websites worked on</div><div class="value"><?= count(array_unique(array_column($rows, 'site_id'))) ?></div><div class="foot">of <?= count($sites) ?></div></div>
  <div class="card kpi c-amber"><div class="icon"><?= icon('award') ?></div><div class="label">Main focus</div><div class="value" style="font-size:20px"><?= $byCat ? e(array_key_first($byCat)) : '–' ?></div>
    <div class="foot"><?= $byCat ? implode(' · ', array_map(fn($c, $n) => e($c) . ' ' . $n, array_keys($byCat), $byCat)) : 'no entries' ?></div></div>
</div>

<?php if ($showForm): ?>
<form method="post" class="card" id="entry" style="margin-bottom:20px" onsubmit="this.page.value=this.page.value.replace(/^https?:\/\/[^\/]+/i,'')">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$in['id'] ?>">
  <div class="card-h"><h3><?= $in['id'] ? 'Edit entry' : 'New work entry' ?></h3></div>
  <div class="card-b form-grid">
    <div><label class="lbl">Date</label><input type="date" name="work_date" value="<?= e($in['work_date']) ?>" required></div>
    <div><label class="lbl">Website</label><select name="site_id" required>
      <option value="">Choose website…</option>
      <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === (int)$in['site_id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div><label class="lbl">Category</label><select name="category" required>
      <?php foreach (WORK_CATEGORIES as $c => $col): ?><option <?= $c === $in['category'] ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
    </select></div>
    <div><label class="lbl">Time spent (hours, optional)</label><input type="number" name="hours" min="0" max="24" step="0.25" value="<?= e($in['hours']) ?>" placeholder="1.5"></div>
    <div class="full"><label class="lbl">Title</label><input type="text" name="title" maxlength="200" value="<?= e($in['title']) ?>" required placeholder="Rewrote meta titles for airport transfer pages"></div>
    <div class="full"><label class="lbl">Page (optional)</label><input type="text" name="page" maxlength="500" value="<?= e($in['page']) ?>" placeholder="/airport-transfers/"><div class="hint">Path of the page you worked on. A full URL is shortened to its path automatically.</div></div>
    <div class="full"><label class="lbl">Details (optional)</label>
      <textarea name="note" placeholder="What changed and why, results to watch…"><?= e($in['note']) ?></textarea></div>
  </div>
  <div class="card-b actions" style="border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit"><?= $in['id'] ? 'Update entry' : 'Save entry' ?></button>
    <a class="btn btn-light" href="<?= e(url_for('worklog', $qs)) ?>">Cancel</a>
  </div>
</form>
<?php endif; ?>

<?php if (!$byDay): ?>
  <div class="card"><div class="empty"><b>No work logged for this period</b>Click “New entry” to record what was done.</div></div>
<?php endif; ?>
<?php foreach ($byDay as $day => $items): $dayHours = array_sum(array_map(fn($r) => (float)$r['hours'], $items)); ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-h"><div><h3><?= e(date('l, j F Y', strtotime($day))) ?></h3>
    <div class="sub"><?= count($items) ?> task<?= count($items) === 1 ? '' : 's' ?><?= $dayHours > 0 ? ' · ' . rtrim(rtrim(number_format($dayHours, 2), '0'), '.') . ' h' : '' ?></div></div></div>
  <div class="card-b" style="padding-top:4px">
    <?php foreach ($items as $r): $col = WORK_CATEGORIES[$r['category']] ?? WORK_CATEGORIES['Other']; ?>
      <div style="border-left:4px solid <?= e($col) ?>;padding:10px 14px;margin:10px 0;background:#f8f9fd;border-radius:0 10px 10px 0">
        <div style="display:flex;gap:10px;align-items:flex-start;flex-wrap:wrap">
          <div style="flex:1;min-width:220px">
            <b style="font-size:15px"><?= e($r['title']) ?></b>
            <div class="muted" style="font-size:12px;margin-top:4px;display:flex;gap:10px;flex-wrap:wrap;align-items:center">
              <span class="badge" style="background:<?= e($col) ?>1f;color:<?= e($col) ?>"><?= e($r['category']) ?></span>
              <span><span class="site-dot" style="background:<?= e($r['color'] ?? '#94a3b8') ?>"></span> <?= e($r['site_name'] ?? 'Deleted website') ?></span>
              <?php if ($r['page'] !== ''): ?><a href="<?= e(rtrim((string)$r['base_url'], '/') . '/' . ltrim($r['page'], '/')) ?>" target="_blank" rel="noopener"><?= e($r['page']) ?></a><?php endif; ?>
              <?php if ($r['hours'] !== null): ?><span><?= rtrim(rtrim(number_format((float)$r['hours'], 2), '0'), '.') ?> h</span><?php endif; ?>
              <span>by <?= e($r['full_name'] ?: ($r['username'] ?? 'deleted user')) ?></span>
            </div>
          </div>
          <?php if ($canManage($r)): ?>
            <div style="display:flex;gap:6px">
              <a class="btn btn-light btn-sm" href="<?= e(url_for('worklog', array_merge($qs, ['edit' => $r['id']]))) ?>#entry">Edit</a>
              <form method="post" onsubmit="return confirm('Delete this entry?')"><?= csrf_field() ?><button class="btn btn-light btn-sm" name="delete" value="<?= (int)$r['id'] ?>">Delete</button></form>
            </div>
          <?php endif; ?>
        </div>
        <?php if ($r['note'] !== ''): ?><div style="white-space:pre-wrap;margin-top:8px;color:var(--ink-2)"><?= e($r['note']) ?></div><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endforeach; ?>
<?php layout_end();
