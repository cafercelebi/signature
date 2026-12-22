<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

// One file for three menu links: quick_wins, low_ctr, competing ($p comes from index.php).
$mode = in_array($p ?? '', ['quick_wins', 'low_ctr', 'competing'], true) ? $p : 'quick_wins';
$titles = ['quick_wins' => 'Quick Wins', 'low_ctr' => 'Low CTR Pages', 'competing' => 'Competing Pages'];
$sites = visible_sites();
$site = pick_site($sites);
layout_start($titles[$mode], $mode, $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$rows = Insights::rows($sid);
$list = $mode === 'quick_wins' ? Insights::quickWins($rows) : ($mode === 'low_ctr' ? Insights::lowCtr($rows) : Insights::competing($rows));
$list = array_slice($list, 0, 100);
$link = fn(string $url) => '<a href="' . e($url) . '" target="_blank" rel="noopener">' . e(short_url($url)) . '</a>';
$intro = [
    'quick_wins' => ['Searches you almost rank for', 'Google position 8–20 in the last 28 days. A better section on the page, a few internal links or an FAQ answer can move these onto page one. “Possible extra clicks” = clicks if the search reached position 3.'],
    'low_ctr' => ['Pages people see but rarely click', 'On Google page one, but under half the usual click rate for that position. Rewrite the page title and meta description around the main search term to win these clicks back.'],
    'competing' => ['Searches where your own pages compete', 'Two or more of your pages share the impressions for the same search, so Google keeps switching between them. Pick one main page, make the other link to it (or merge them).'],
][$mode];
?>
<div class="card">
  <div class="card-h"><div><h3><?= e($intro[0]) ?></h3><div class="sub">Search Console · last 28 full days · updated with “Sync data”</div></div>
    <span class="badge <?= $list ? 'b-info' : 'b-ok' ?>"><?= count($list) ?> found</span></div>
  <div class="card-b muted" style="padding-top:0"><?= e($intro[1]) ?></div>
  <div class="table-wrap">
  <?php if (!$rows): ?><div class="empty"><b>No data yet</b>Appears after the next “Sync data”.</div>
  <?php elseif (!$list): ?><div class="empty"><b>Nothing to fix here</b>No searches or pages match right now.</div>
  <?php elseif ($mode === 'quick_wins'): ?>
  <table class="t">
    <thead><tr><th>Search term</th><th>Best page</th><th class="num">Position</th><th class="num">Impressions</th><th class="num">Clicks</th><th class="num">Possible extra clicks</th></tr></thead>
    <tbody><?php foreach ($list as $r): ?>
      <tr><td><b><?= e($r['query']) ?></b></td><td class="url"><?= $link($r['page']) ?></td>
        <td class="num"><?= number_format($r['position'], 1) ?></td><td class="num"><?= fmt_num($r['impressions']) ?></td>
        <td class="num"><?= fmt_num($r['clicks']) ?></td><td class="num"><b style="color:#047857">+<?= fmt_num($r['gain']) ?></b>/mo</td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php elseif ($mode === 'low_ctr'): ?>
  <table class="t">
    <thead><tr><th>Page</th><th>Main search term</th><th class="num">Position</th><th class="num">Impressions</th><th class="num">CTR</th><th class="num">Usual CTR</th><th class="num">Missed clicks</th></tr></thead>
    <tbody><?php foreach ($list as $r): ?>
      <tr><td class="url"><?= $link($r['page']) ?></td><td><?= e($r['query']) ?></td>
        <td class="num"><?= number_format($r['position'], 1) ?></td><td class="num"><?= fmt_num($r['impressions']) ?></td>
        <td class="num"><b style="color:#be123c"><?= number_format($r['ctr'] * 100, 1) ?>%</b></td><td class="num"><?= number_format($r['expected'] * 100, 1) ?>%</td>
        <td class="num"><b><?= fmt_num($r['missed']) ?></b>/mo</td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php else: ?>
  <table class="t">
    <thead><tr><th>Search term</th><th class="num">Impressions</th><th>Your pages competing (share of impressions · position)</th></tr></thead>
    <tbody><?php foreach ($list as $r): ?>
      <tr><td><b><?= e($r['query']) ?></b></td><td class="num"><?= fmt_num($r['impressions']) ?></td>
        <td><?php foreach ($r['pages'] as $pg): ?><div class="url"><?= $link($pg['page']) ?> <span class="muted">· <?= round($pg['share'] * 100) ?>% · pos <?= number_format($pg['position'], 1) ?></span></div><?php endforeach; ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php endif; ?>
  </div>
</div>
<?php layout_end();
