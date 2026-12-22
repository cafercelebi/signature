<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('Question Searches', 'ai_questions', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$range = in_array((int)($_GET['range'] ?? 90), [28, 90, 180], true) ? (int)($_GET['range'] ?? 90) : 90;
$from = date('Y-m-d', strtotime("-$range days"));

$st = db()->prepare('SELECT d, query, page, clicks, impressions, position FROM question_queries WHERE site_id = ? AND d >= ?');
$st->execute([$sid, $from]);
$weeks = [];
// complete weeks only: a half-finished week would look like a drop
for ($t = strtotime('monday this week', strtotime($from)); $t + 7 * 86400 <= time(); $t += 7 * 86400) $weeks[date('Y-m-d', $t)] = ['c' => 0, 'i' => 0];
$types = $queries = [];
foreach ($st->fetchAll() as $r) {
    $w = date('Y-m-d', strtotime('monday this week', strtotime($r['d'])));
    if (isset($weeks[$w])) { $weeks[$w]['c'] += (int)$r['clicks']; $weeks[$w]['i'] += (int)$r['impressions']; }
    $t = Sync::questionType($r['query']);
    $types[$t]['c'] = ($types[$t]['c'] ?? 0) + (int)$r['clicks'];
    $types[$t]['i'] = ($types[$t]['i'] ?? 0) + (int)$r['impressions'];
    $q = &$queries[$r['query']];
    $q['c'] = ($q['c'] ?? 0) + (int)$r['clicks'];
    $q['i'] = ($q['i'] ?? 0) + (int)$r['impressions'];
    $q['pw'] = ($q['pw'] ?? 0) + (float)$r['position'] * (int)$r['impressions']; // impression-weighted position
    $q['pages'][$r['page']] = ($q['pages'][$r['page']] ?? 0) + (int)$r['impressions'];
    unset($q);
}
uasort($types, fn($a, $b) => $b['i'] <=> $a['i']);
uasort($queries, fn($a, $b) => [$b['i'], $b['c']] <=> [$a['i'], $a['c']]);
$totC = array_sum(array_column($types, 'c'));
$totI = array_sum(array_column($types, 'i'));

$trend = ['type' => 'line', 'data' => ['labels' => array_map(fn($d) => date('j M', strtotime($d)), array_keys($weeks)), 'datasets' => [
    ['label' => 'Clicks', 'data' => array_column($weeks, 'c'), 'yAxisID' => 'y', 'borderColor' => '#6d4aff', 'backgroundColor' => 'rgba(109,74,255,.15)',
     'fill' => true, 'tension' => .3, 'pointRadius' => 2],
    ['label' => 'Impressions', 'data' => array_column($weeks, 'i'), 'yAxisID' => 'y1', 'borderColor' => '#00c2ff', 'borderDash' => [5, 4],
     'tension' => .3, 'pointRadius' => 0]]],
    'options' => ['scales' => ['x' => ['grid' => ['display' => false]], 'y' => ['beginAtZero' => true, 'title' => ['display' => true, 'text' => 'Clicks']],
        'y1' => ['beginAtZero' => true, 'position' => 'right', 'grid' => ['display' => false], 'title' => ['display' => true, 'text' => 'Impressions']]]]];
$bars = ['type' => 'bar', 'data' => ['labels' => array_keys($types), 'datasets' => [
    ['label' => 'Impressions', 'data' => array_column($types, 'i'), 'backgroundColor' => '#00c2ff', 'borderRadius' => 4],
    ['label' => 'Clicks', 'data' => array_column($types, 'c'), 'backgroundColor' => '#6d4aff', 'borderRadius' => 4]]],
    'options' => ['indexAxis' => 'y', 'scales' => ['x' => ['beginAtZero' => true]]]];
?>
<div class="toolbar">
  <div class="seg">
    <?php foreach ([28, 90, 180] as $r): ?>
      <a class="<?= $r === $range ? 'on' : '' ?>" href="<?= e(url_for('ai_questions', ['site' => $sid, 'range' => $r])) ?>"><?= $r ?> days</a>
    <?php endforeach; ?>
  </div>
</div>
<div class="grid kpis">
  <div class="card kpi c-violet"><div class="icon"><?= icon('keywords') ?></div><div class="label">Question searches</div><div class="value"><?= fmt_num(count($queries)) ?></div><div class="foot">different queries</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('eye') ?></div><div class="label">Impressions</div><div class="value"><?= fmt_num($totI) ?></div><div class="foot">last <?= $range ?> days</div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('click') ?></div><div class="label">Clicks</div><div class="value"><?= fmt_num($totC) ?></div><div class="foot">CTR <?= $totI ? number_format($totC / $totI * 100, 1) : '0' ?>%</div></div>
</div>
<?php if (!$queries): ?>
<div class="card"><div class="empty"><b>No question searches yet</b>Data comes from Search Console on “Sync data”: searches starting with how, what, where, which… or containing best, cost, price, near me.</div></div>
<?php else: ?>
<div class="grid cols-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>Question searches per week</h3><div class="sub">Search Console · the searches AI answers compete for</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas data-chart='<?= e(json_encode($trend)) ?>'></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>By question type</h3><div class="sub">Impressions and clicks</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas data-chart='<?= e(json_encode($bars)) ?>'></canvas></div></div>
  </div>
</div>
<div class="card">
  <div class="card-h"><div><h3>Top questions</h3><div class="sub">Most seen first · the page Google shows most for each</div></div></div>
  <div class="table-wrap">
  <table class="t">
    <thead><tr><th>Question</th><th>Type</th><th>Answering page</th><th class="num">Impressions</th><th class="num">Clicks</th><th class="num">Position</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($queries, 0, 100, true) as $text => $q): arsort($q['pages']); $page = (string)array_key_first($q['pages']); ?>
      <tr>
        <td><?= e($text) ?></td>
        <td class="muted"><?= e(Sync::questionType($text)) ?></td>
        <td class="url"><a href="<?= e($page) ?>" target="_blank" rel="noopener"><?= e(short_url($page)) ?></a></td>
        <td class="num"><?= fmt_num($q['i']) ?></td>
        <td class="num"><b><?= fmt_num($q['c']) ?></b></td>
        <td class="num"><?= $q['i'] ? number_format($q['pw'] / $q['i'], 1) : '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted" style="padding:0 20px">Questions with many impressions but few clicks are the best candidates for a short, direct answer (and FAQ schema) on the answering page.</p>
  </div>
</div>
<?php endif; ?>
<script src="assets/js/chart.umd.min.js"></script>
<?php layout_end();
