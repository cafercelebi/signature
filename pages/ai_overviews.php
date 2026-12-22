<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('AI Overviews', 'ai_overviews', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];

$st = db()->prepare('SELECT d, COUNT(*) n, SUM(has_overview) shown, SUM(cited) cited FROM ai_overviews WHERE site_id = ? GROUP BY d ORDER BY d');
$st->execute([$sid]);
$hist = $st->fetchAll();
$last = $hist ? end($hist)['d'] : null;
$st = db()->prepare('SELECT * FROM ai_overviews WHERE site_id = ? AND d = ? ORDER BY cited DESC, has_overview DESC, keyword');
$st->execute([$sid, $last]);
$rows = $st->fetchAll();
// previous check per keyword, to flag newly won or lost citations
$prev = [];
if (count($hist) > 1) {
    $p = db()->prepare('SELECT keyword, cited FROM ai_overviews WHERE site_id = ? AND d = ?');
    $p->execute([$sid, $hist[count($hist) - 2]['d']]);
    foreach ($p->fetchAll() as $r) $prev[$r['keyword']] = (int)$r['cited'];
}
$now = $last ? end($hist) : ['n' => 0, 'shown' => 0, 'cited' => 0];

$chart = ['type' => 'bar', 'data' => ['labels' => array_map(fn($h) => date('j M', strtotime($h['d'])), $hist), 'datasets' => [
    ['label' => 'Keywords with an AI Overview', 'data' => array_map(fn($h) => (int)$h['shown'], $hist), 'backgroundColor' => '#c7d2fe', 'borderRadius' => 4],
    ['label' => 'This site cited', 'data' => array_map(fn($h) => (int)$h['cited'], $hist), 'backgroundColor' => '#6d4aff', 'borderRadius' => 4]]],
    'options' => ['scales' => ['x' => ['grid' => ['display' => false]], 'y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]]];
?>
<div class="grid kpis">
  <div class="card kpi c-sky"><div class="icon"><?= icon('keywords') ?></div><div class="label">Keywords checked</div><div class="value"><?= fmt_num($now['n']) ?></div><div class="foot"><?= $last ? 'on ' . e(date('j M Y', strtotime($last))) : 'not checked yet' ?></div></div>
  <div class="card kpi c-amber"><div class="icon"><?= icon('eye') ?></div><div class="label">Show an AI Overview</div><div class="value"><?= fmt_num($now['shown']) ?></div><div class="foot">Google answers with AI</div></div>
  <div class="card kpi c-violet"><div class="icon"><?= icon('award') ?></div><div class="label">This site cited</div><div class="value"><?= fmt_num($now['cited']) ?></div><div class="foot"><?= $now['shown'] ? round($now['cited'] / $now['shown'] * 100) . '% of AI Overviews' : '–' ?></div></div>
</div>
<?php if (!$rows): ?>
<div class="card"><div class="empty"><b>No checks yet</b>Checks the target keywords of this website (first 20) once a week during “Sync data”, using DataForSEO.
  Add target keywords under Keywords &amp; Pages → Target keywords. Each keyword costs one DataForSEO search request (about US$0.002–0.004).</div></div>
<?php else: ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-h"><div><h3>AI Overview citations per check</h3><div class="sub">Google Australia · weekly</div></div></div>
  <div class="card-b"><div class="chart-box sm"><canvas data-chart='<?= e(json_encode($chart)) ?>'></canvas></div></div>
</div>
<div class="card">
  <div class="card-h"><div><h3>Keywords</h3><div class="sub">Latest check · <?= e(date('j M Y', strtotime($last))) ?></div></div></div>
  <div class="table-wrap">
  <table class="t">
    <thead><tr><th>Keyword</th><th>AI Overview</th><th>This site cited</th><th>Cited page</th><th class="num">Google position</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $was = $prev[$r['keyword']] ?? null; ?>
      <tr>
        <td><?= e($r['keyword']) ?></td>
        <td><?= $r['has_overview'] ? '<span class="badge b-info">Shown</span>' : '<span class="muted">No</span>' ?></td>
        <td><?php if ($r['cited']): ?><span class="badge b-ok">Cited</span><?php elseif ($r['has_overview']): ?><span class="badge b-warning">Not cited</span><?php else: ?><span class="muted">–</span><?php endif; ?>
          <?php if ($was !== null && $was !== (int)$r['cited']): ?><span class="muted" style="font-size:12px"><?= $r['cited'] ? '· new' : '· lost' ?></span><?php endif; ?></td>
        <td class="url"><?= $r['cited_url'] !== '' ? '<a href="' . e($r['cited_url']) . '" target="_blank" rel="noopener">' . e(short_url($r['cited_url'])) . '</a>' : '<span class="muted">–</span>' ?></td>
        <td class="num"><?= $r['organic_pos'] ? (int)$r['organic_pos'] : '<span class="muted">20+</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted" style="padding:0 20px">“Not cited” keywords are the opportunity: Google already answers with AI there. A clear answer paragraph, FAQ schema and good rankings on the matching page raise the chance of being quoted.</p>
  </div>
</div>
<?php endif; ?>
<script src="assets/js/chart.umd.min.js"></script>
<?php layout_end();
