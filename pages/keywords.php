<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
if (!$site) {
    layout_start('Keywords & Pages', 'keywords');
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$tab = in_array($_GET['tab'] ?? '', ['pages', 'targets', 'competitors'], true) ? $_GET['tab'] : 'queries';
$tabs = function () use ($tab, $sid) {
    echo '<div class="seg">';
    foreach (['queries' => 'Search queries', 'pages' => 'Landing pages', 'targets' => 'Target keywords', 'competitors' => 'Competitors'] as $k => $label) {
        echo '<a class="' . ($tab === $k ? 'on' : '') . '" href="' . e(url_for('keywords', ['site' => $sid, 'tab' => $k])) . '">' . e($label) . '</a>';
    }
    echo '</div>';
};
if ($tab === 'targets' || $tab === 'competitors') {
    require __DIR__ . '/keywords_tracking.php';
    return;
}
$qText = trim((string)($_GET['q'] ?? ''));
$sortable = ['clicks', 'impressions', 'ctr', 'position'];
$sort = in_array($_GET['sort'] ?? '', $sortable, true) ? $_GET['sort'] : 'clicks';
$dir = $sort === 'position' ? 'ASC' : 'DESC';
$table = $tab === 'pages' ? 'top_pages' : 'top_queries';
$col = $tab === 'pages' ? 'page' : 'query';

$where = 'site_id = ?';
$args = [$sid];
if ($qText !== '') { $where .= " AND $col LIKE ?"; $args[] = '%' . $qText . '%'; }
$st = db()->prepare("SELECT * FROM $table WHERE $where ORDER BY $sort $dir, impressions DESC LIMIT 250");
$st->execute($args);
$rows = $st->fetchAll();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"top-$tab.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [ucfirst($col), 'Clicks', 'Impressions', 'CTR %', 'Position']);
    foreach ($rows as $r) fputcsv($out, [$r[$col], $r['clicks'], $r['impressions'], round($r['ctr'] * 100, 2), $r['position']]);
    exit;
}

// position buckets
$b = db()->prepare("SELECT SUM(position <= 3) a, SUM(position > 3 AND position <= 10) b, SUM(position > 10 AND position <= 20) c, SUM(position > 20) d, COUNT(*) n, MAX(updated_at) u FROM top_queries WHERE site_id = ?");
$b->execute([$sid]);
$buckets = $b->fetch();

$qs = ['site' => $sid, 'tab' => $tab, 'q' => $qText, 'sort' => $sort];
layout_start('Keywords & Pages', 'keywords', $sites, $site);
?>
<div class="grid kpis">
  <div class="card kpi c-emerald"><div class="icon"><?= icon('award') ?></div><div class="label">Position 1–3</div><div class="value"><?= fmt_num($buckets['a'] ?? 0) ?></div><div class="foot">queries</div></div>
  <div class="card kpi c-indigo"><div class="icon"><?= icon('target') ?></div><div class="label">Position 4–10</div><div class="value"><?= fmt_num($buckets['b'] ?? 0) ?></div><div class="foot">queries</div></div>
  <div class="card kpi c-amber"><div class="icon"><?= icon('chart') ?></div><div class="label">Position 11–20</div><div class="value"><?= fmt_num($buckets['c'] ?? 0) ?></div><div class="foot">quick-win candidates</div></div>
  <div class="card kpi c-rose"><div class="icon"><?= icon('keywords') ?></div><div class="label">Position 20+</div><div class="value"><?= fmt_num($buckets['d'] ?? 0) ?></div><div class="foot">queries</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('eye') ?></div><div class="label">Queries tracked</div><div class="value"><?= fmt_num($buckets['n'] ?? 0) ?></div><div class="foot">last 28 days (top 250)</div></div>
  <div class="card kpi c-violet"><div class="icon"><?= icon('refresh') ?></div><div class="label">Last update</div><div class="value" style="font-size:18px"><?= e(time_ago($buckets['u'] ?? null)) ?></div><div class="foot">Search Console</div></div>
</div>

<div class="card">
  <div class="card-b">
    <form class="toolbar" method="get" style="margin:0">
      <input type="hidden" name="p" value="keywords"><input type="hidden" name="site" value="<?= $sid ?>"><input type="hidden" name="tab" value="<?= e($tab) ?>">
      <?php $tabs(); ?>
      <input type="text" name="q" value="<?= e($qText) ?>" placeholder="Filter <?= $tab ?>…" style="width:240px">
      <select name="sort" class="compact" onchange="this.form.submit()">
        <?php foreach ($sortable as $s): ?><option value="<?= $s ?>" <?= $s === $sort ? 'selected' : '' ?>>Sort by <?= $s === 'ctr' ? 'CTR' : $s ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-primary btn-sm" type="submit">Apply</button>
      <div class="spacer"></div>
      <a class="btn btn-light btn-sm" href="<?= e(url_for('keywords', array_merge($qs, ['export' => 'csv']))) ?>">Export CSV</a>
    </form>
  </div>
  <div class="table-wrap">
    <?php if (!$rows): ?><div class="empty"><b>No data yet</b>Data appears after the first successful sync.</div><?php else:
      $maxC = max(1, max(array_column($rows, 'clicks'))); ?>
    <table class="t">
      <thead><tr><th>#</th><th><?= $tab === 'pages' ? 'Page' : 'Query' ?></th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">CTR</th><th class="num">Avg. position</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $i => $r): $pos = (float)$r['position']; ?>
        <tr>
          <td class="muted"><?= $i + 1 ?></td>
          <td class="bar-cell url"><div class="bar" style="width:<?= round($r['clicks'] / $maxC * 100) ?>%"></div>
            <?php if ($tab === 'pages'): ?><span><a href="<?= e($r['page']) ?>" target="_blank" rel="noopener"><?= e(short_url($r['page'])) ?></a></span><?php else: ?><span><?= e($r['query']) ?></span><?php endif; ?></td>
          <td class="num"><b><?= fmt_num($r['clicks']) ?></b></td>
          <td class="num"><?= fmt_num($r['impressions']) ?></td>
          <td class="num"><?= number_format($r['ctr'] * 100, 2) ?>%</td>
          <td class="num"><span class="badge <?= $pos <= 3 ? 'b-ok' : ($pos <= 10 ? 'b-info' : ($pos <= 20 ? 'b-warning' : 'b-muted')) ?>"><?= number_format($pos, 1) ?></span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php layout_end();
