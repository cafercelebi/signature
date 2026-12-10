<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$filter = (string)($_GET['f'] ?? '');
$where = '1=1';
$args = [];
if ($filter === 'errors') { $where = "a.status = 'error'"; }
elseif ($filter === 'logins') { $where = "a.action IN ('login','login_failed','logout')"; }
elseif ($filter === 'jobs') { $where = "a.action IN ('sync','crawl','cron','email_report')"; }
$rows = db()->query("SELECT a.*, u.username FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE $where ORDER BY a.id DESC LIMIT 300")->fetchAll();
// keep log table small
db()->exec('DELETE FROM activity_log WHERE created_at < (NOW() - INTERVAL 180 DAY)');
db()->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');

layout_start('Activity Log', 'activity');
?>
<div class="toolbar">
  <div class="seg">
    <?php foreach (['' => 'All', 'jobs' => 'Sync & crawl', 'logins' => 'Sign-ins', 'errors' => 'Errors'] as $k => $label): ?>
      <a class="<?= $filter === $k ? 'on' : '' ?>" href="<?= e(url_for('activity', ['f' => $k])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
  </div>
</div>
<div class="card table-wrap">
  <?php if (!$rows): ?><div class="empty">No activity yet.</div><?php else: ?>
  <table class="t">
    <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td style="white-space:nowrap"><?= e(date('j M Y, H:i', strtotime($r['created_at']))) ?></td>
        <td><?= $r['username'] ? '@' . e($r['username']) : '<span class="muted">system</span>' ?></td>
        <td><span class="badge <?= $r['status'] === 'error' ? 'b-error' : 'b-info' ?>"><?= e(str_replace('_', ' ', $r['action'])) ?></span></td>
        <td style="max-width:560px;word-break:break-word"><?= e($r['detail']) ?></td>
        <td class="muted"><?= e($r['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php layout_end();
