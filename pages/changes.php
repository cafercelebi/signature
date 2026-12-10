<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
if (!$site) {
    layout_start('Site Changes', 'changes');
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$type = (string)($_GET['type'] ?? '');
$sevF = (string)($_GET['severity'] ?? '');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-d', strtotime('-30 days'));
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$qText = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['pg'] ?? 1));
$per = 50;

$where = 'site_id = ? AND detected_at BETWEEN ? AND ?';
$args = [$sid, "$from 00:00:00", "$to 23:59:59"];
if ($type !== '') { $where .= ' AND change_type = ?'; $args[] = $type; }
if (in_array($sevF, ['info', 'warning', 'critical'], true)) { $where .= ' AND severity = ?'; $args[] = $sevF; }
if ($qText !== '') { $where .= ' AND (url LIKE ? OR old_value LIKE ? OR new_value LIKE ?)'; $like = '%' . $qText . '%'; array_push($args, $like, $like, $like); }

if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT detected_at, change_type, severity, url, old_value, new_value FROM changes WHERE $where ORDER BY detected_at DESC, id DESC");
    $st->execute($args);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="site-changes-' . preg_replace('/\W+/', '-', strtolower($site['name'])) . "-$from-$to.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Detected', 'Change', 'Severity', 'URL', 'Old value', 'New value']);
    foreach ($st as $r) {
        fputcsv($out, [$r['detected_at'], change_label($r['change_type']), $r['severity'], $r['url'], $r['old_value'], $r['new_value']]);
    }
    exit;
}

$cnt = db()->prepare("SELECT COUNT(*) FROM changes WHERE $where");
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $per));
$offset = ($page - 1) * $per;
$st = db()->prepare("SELECT * FROM changes WHERE $where ORDER BY detected_at DESC, id DESC LIMIT $per OFFSET $offset");
$st->execute($args);
$rows = $st->fetchAll();

$sum = db()->prepare("SELECT change_type, COUNT(*) n FROM changes WHERE site_id = ? AND detected_at BETWEEN ? AND ? GROUP BY change_type ORDER BY n DESC");
$sum->execute([$sid, "$from 00:00:00", "$to 23:59:59"]);
$byType = $sum->fetchAll();

$types = ['url_added', 'url_removed', 'title', 'meta_description', 'h1', 'canonical', 'robots', 'status_code', 'content'];
$qs = ['site' => $sid, 'type' => $type, 'severity' => $sevF, 'from' => $from, 'to' => $to, 'q' => $qText];
$colors = ['c-emerald', 'c-rose', 'c-indigo', 'c-sky', 'c-violet', 'c-amber'];

layout_start('Site Changes', 'changes', $sites, $site);
?>
<div class="grid kpis">
  <?php if (!$byType): ?>
    <div class="card kpi c-indigo" style="grid-column:1/-1"><div class="label">No changes in this period</div><div class="value">0</div><div class="foot">The crawler compares each day with the previous snapshot.</div></div>
  <?php else: foreach (array_slice($byType, 0, 6) as $i => $b): ?>
    <a class="card kpi <?= $colors[$i % 6] ?>" style="text-decoration:none" href="<?= e(url_for('changes', array_merge($qs, ['type' => $b['change_type']]))) ?>">
      <div class="label"><?= e(change_label($b['change_type'])) ?></div><div class="value"><?= fmt_num($b['n']) ?></div><div class="foot">in selected period</div></a>
  <?php endforeach; endif; ?>
</div>

<div class="card">
  <div class="card-b">
    <form class="toolbar" method="get" style="margin:0">
      <input type="hidden" name="p" value="changes"><input type="hidden" name="site" value="<?= $sid ?>">
      <select name="type" class="compact"><option value="">All change types</option>
        <?php foreach ($types as $t): ?><option value="<?= e($t) ?>" <?= $t === $type ? 'selected' : '' ?>><?= e(change_label($t)) ?></option><?php endforeach; ?>
      </select>
      <select name="severity" class="compact"><option value="">All severities</option>
        <?php foreach (['critical', 'warning', 'info'] as $s): ?><option value="<?= $s ?>" <?= $s === $sevF ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= e($from) ?>" style="width:auto">
      <input type="date" name="to" value="<?= e($to) ?>" style="width:auto">
      <input type="text" name="q" value="<?= e($qText) ?>" placeholder="Search URL or text…" style="width:220px">
      <button class="btn btn-primary btn-sm" type="submit">Filter</button>
      <div class="spacer"></div>
      <a class="btn btn-light btn-sm" href="<?= e(url_for('changes', array_merge($qs, ['export' => 'csv']))) ?>">Export CSV</a>
    </form>
  </div>
  <div class="table-wrap">
    <?php if (!$rows): ?>
      <div class="empty"><b>No changes found</b>Try a wider date range or remove filters.</div>
    <?php else: ?>
    <table class="t">
      <thead><tr><th>Detected</th><th>Change</th><th>Page</th><th>Before</th><th>After</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td style="white-space:nowrap"><?= e(date('j M Y', strtotime($r['detected_at']))) ?><div class="muted"><?= e(date('H:i', strtotime($r['detected_at']))) ?></div></td>
          <td style="white-space:nowrap"><b><?= e(change_label($r['change_type'])) ?></b><div><span class="badge b-<?= e($r['severity']) ?>"><?= e($r['severity']) ?></span></div></td>
          <td class="url"><a href="<?= e($r['url']) ?>" target="_blank" rel="noopener"><?= e(short_url($r['url'])) ?></a></td>
          <td><?php if ((string)$r['old_value'] !== ''): ?><span class="old-val"><?= e(mb_strimwidth((string)$r['old_value'], 0, 220, '…')) ?></span><?php else: ?><span class="muted">(empty)</span><?php endif; ?></td>
          <td><?php if ((string)$r['new_value'] !== ''): ?><span class="new-val"><?= e(mb_strimwidth((string)$r['new_value'], 0, 220, '…')) ?></span><?php else: ?><span class="muted">(empty)</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
  <?php if ($pages > 1): ?>
    <div class="card-b toolbar" style="margin:0">
      <span class="muted"><?= fmt_num($total) ?> changes · page <?= $page ?> of <?= $pages ?></span><div class="spacer"></div>
      <?php if ($page > 1): ?><a class="btn btn-light btn-sm" href="<?= e(url_for('changes', array_merge($qs, ['pg' => $page - 1]))) ?>">← Previous</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn btn-light btn-sm" href="<?= e(url_for('changes', array_merge($qs, ['pg' => $page + 1]))) ?>">Next →</a><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<?php layout_end();
