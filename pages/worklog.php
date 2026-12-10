<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

// Existing installs never re-run schema.sql, so make sure the table exists.
db()->exec("CREATE TABLE IF NOT EXISTS work_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  site_id INT UNSIGNED NULL,
  work_date DATE NOT NULL,
  note TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (work_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$sites = visible_sites();
$siteIds = array_map(fn($s) => (int)$s['id'], $sites);
$admin = is_admin();
$errors = [];
$in = ['work_date' => date('Y-m-d'), 'site_id' => 0, 'note' => ''];

if (is_post()) {
    csrf_check();
    require_admin();
    if (isset($_POST['delete'])) {
        db()->prepare('DELETE FROM work_log WHERE id = ?')->execute([(int)$_POST['delete']]);
        log_activity('worklog_delete', '#' . (int)$_POST['delete']);
        flash('success', 'Entry deleted.');
        redirect(url_for('worklog'));
    }
    $in = [
        'work_date' => (string)($_POST['work_date'] ?? ''),
        'site_id' => (int)($_POST['site_id'] ?? 0),
        'note' => trim((string)($_POST['note'] ?? '')),
    ];
    $d = DateTime::createFromFormat('Y-m-d', $in['work_date']);
    if (!$d || $d->format('Y-m-d') !== $in['work_date']) $errors[] = 'Date is not valid.';
    if ($in['note'] === '') $errors[] = 'Please describe what you did.';
    if (!in_array($in['site_id'], $siteIds, true)) $errors[] = 'Please choose a website.';
    if (!$errors) {
        db()->prepare('INSERT INTO work_log (user_id, site_id, work_date, note) VALUES (?,?,?,?)')
            ->execute([current_user()['id'], $in['site_id'], $in['work_date'], mb_substr($in['note'], 0, 10000)]);
        log_activity('worklog_add', $in['work_date']);
        flash('success', 'Work entry saved.');
        redirect(url_for('worklog'));
    }
}

// Users only see entries for websites they can access; ?site= narrows to one.
$filter = (int)($_GET['site'] ?? 0);
$in_ids = in_array($filter, $siteIds, true) ? (string)$filter : ($siteIds ? implode(',', $siteIds) : '0');
$rows = db()->query("SELECT w.*, u.username, u.full_name, s.name AS site_name, s.color
    FROM work_log w LEFT JOIN users u ON u.id = w.user_id LEFT JOIN sites s ON s.id = w.site_id
    WHERE w.site_id IN ($in_ids)
    ORDER BY w.work_date DESC, w.id DESC LIMIT 500")->fetchAll();
$byDay = [];
foreach ($rows as $r) {
    $byDay[$r['work_date']][] = $r;
}

layout_start('Work Log', 'worklog');
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
<?php if ($admin): ?>
<form method="post" class="card">
  <?= csrf_field() ?>
  <div class="card-h"><h3>What did you do today?</h3></div>
  <div class="card-b form-grid">
    <div><label class="lbl">Date</label><input type="date" name="work_date" value="<?= e($in['work_date']) ?>" required></div>
    <div><label class="lbl">Website</label><select name="site_id" required>
      <option value="">Choose website…</option>
      <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id'] === $in['site_id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div class="full"><label class="lbl">Work done</label>
      <textarea name="note" required placeholder="Added 3 new service pages&#10;Updated meta titles on /airport-transfers/&#10;Fixed broken links"><?= e($in['note']) ?></textarea></div>
  </div>
  <div class="card-b actions" style="border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">Save entry</button>
  </div>
</form>
<?php endif; ?>

<div class="toolbar">
  <div class="seg">
    <a class="<?= $filter === 0 ? 'on' : '' ?>" href="<?= e(url_for('worklog')) ?>">All websites</a>
    <?php foreach ($sites as $s): ?>
      <a class="<?= $filter === (int)$s['id'] ? 'on' : '' ?>" href="<?= e(url_for('worklog', ['site' => $s['id']])) ?>"><?= e($s['name']) ?></a>
    <?php endforeach; ?>
  </div>
</div>
<?php if (!$byDay): ?><div class="card"><div class="empty">No work entries yet.</div></div><?php endif; ?>
<?php foreach ($byDay as $day => $items): ?>
<div class="card">
  <div class="card-h"><h3><?= e(date('l, j M Y', strtotime($day))) ?></h3></div>
  <div class="card-b">
    <?php foreach ($items as $r): ?>
      <div style="padding:10px 0;border-bottom:1px solid var(--line)">
        <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px">
          <span class="badge b-info"><?= e($r['site_name'] ?? 'Deleted website') ?></span>
          <span class="muted">@<?= e($r['username'] ?? 'deleted') ?> · <?= e(date('H:i', strtotime($r['created_at']))) ?></span>
          <?php if ($admin): ?>
            <form method="post" style="margin-left:auto" onsubmit="return confirm('Delete this entry?')">
              <?= csrf_field() ?><button class="btn btn-light" name="delete" value="<?= (int)$r['id'] ?>">Delete</button>
            </form>
          <?php endif; ?>
        </div>
        <div style="white-space:pre-wrap"><?= e($r['note']) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endforeach; ?>
<?php layout_end();
