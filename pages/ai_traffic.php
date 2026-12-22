<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('AI Traffic', 'ai_traffic', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$range = in_array((int)($_GET['range'] ?? 90), [28, 90, 180], true) ? (int)($_GET['range'] ?? 90) : 90;
$from = date('Y-m-d', strtotime("-$range days"));

$st = db()->prepare('SELECT d, source, SUM(sessions) s, SUM(key_events) e FROM ai_traffic WHERE site_id = ? AND d >= ? GROUP BY d, source');
$st->execute([$sid, $from]);
$byDay = $bySource = [];
foreach ($st->fetchAll() as $r) {
    $byDay[$r['source']][$r['d']] = (int)$r['s'];
    $bySource[$r['source']]['s'] = ($bySource[$r['source']]['s'] ?? 0) + (int)$r['s'];
    $bySource[$r['source']]['e'] = ($bySource[$r['source']]['e'] ?? 0) + (int)$r['e'];
}
uasort($bySource, fn($a, $b) => $b['s'] <=> $a['s']);
$st = db()->prepare('SELECT page, source, SUM(sessions) s, SUM(key_events) e FROM ai_traffic WHERE site_id = ? AND d >= ?
    GROUP BY page, source ORDER BY s DESC LIMIT 50');
$st->execute([$sid, $from]);
$pages = $st->fetchAll();
$total = array_sum(array_column($bySource, 's'));
$conv = array_sum(array_column($bySource, 'e'));

// Weekly buckets keep the chart readable: AI visits are a few per day.
$weeks = [];
// complete weeks only: a half-finished week would look like a drop
for ($t = strtotime('monday this week', strtotime($from)); $t + 7 * 86400 <= time(); $t += 7 * 86400) $weeks[date('Y-m-d', $t)] = 0;
$colors = ['ChatGPT' => '#10b981', 'Perplexity' => '#0ea5e9', 'Gemini' => '#6d4aff', 'Copilot' => '#f59e0b', 'Claude' => '#f43f5e', 'Other AI' => '#94a3b8'];
$datasets = [];
foreach ($bySource as $src => $_) {
    $w = $weeks;
    foreach ($byDay[$src] as $d => $n) {
        $k = date('Y-m-d', strtotime('monday this week', strtotime($d)));
        if (isset($w[$k])) $w[$k] += $n;
    }
    $datasets[] = ['label' => $src, 'data' => array_values($w), 'backgroundColor' => $colors[$src] ?? '#94a3b8', 'borderRadius' => 4, 'maxBarThickness' => 26];
}
$chart = ['type' => 'bar', 'data' => ['labels' => array_map(fn($d) => date('j M', strtotime($d)), array_keys($weeks)), 'datasets' => $datasets],
    'options' => ['scales' => ['x' => ['stacked' => true, 'grid' => ['display' => false]], 'y' => ['stacked' => true, 'beginAtZero' => true]]]];
$pie = ['type' => 'doughnut', 'data' => ['labels' => array_keys($bySource), 'datasets' => [['data' => array_column($bySource, 's'),
    'backgroundColor' => array_map(fn($s) => $colors[$s] ?? '#94a3b8', array_keys($bySource)), 'borderColor' => '#fff', 'borderWidth' => 3]]],
    'options' => ['cutout' => '65%', 'plugins' => ['legend' => ['position' => 'bottom']]]];
?>
<div class="toolbar">
  <div class="seg">
    <?php foreach ([28, 90, 180] as $r): ?>
      <a class="<?= $r === $range ? 'on' : '' ?>" href="<?= e(url_for('ai_traffic', ['site' => $sid, 'range' => $r])) ?>"><?= $r ?> days</a>
    <?php endforeach; ?>
  </div>
</div>
<div class="grid kpis">
  <div class="card kpi c-violet"><div class="icon"><?= icon('click') ?></div><div class="label">Visits from AI assistants</div><div class="value"><?= fmt_num($total) ?></div><div class="foot">last <?= $range ?> days</div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('target') ?></div><div class="label">Conversions from AI</div><div class="value"><?= fmt_num($conv) ?></div><div class="foot">GA4 key events</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('award') ?></div><div class="label">Top assistant</div><div class="value" style="font-size:22px"><?= $bySource ? e(array_key_first($bySource)) : '–' ?></div><div class="foot"><?= count($bySource) ?> assistant(s) sent visits</div></div>
</div>
<?php if (!$total): ?>
<div class="card"><div class="empty"><b>No AI visits recorded yet</b>Data comes from GA4 on “Sync data”. It needs the GA4 property set for this website and Viewer access for the service account.
  Visits appear when ChatGPT, Perplexity, Gemini, Copilot or Claude link to this website and someone clicks.</div></div>
<?php else: ?>
<div class="grid cols-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>AI visits per week</h3><div class="sub">GA4 sessions by assistant</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas data-chart='<?= e(json_encode($chart)) ?>'></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>Share by assistant</h3><div class="sub">Sessions · conversions</div></div></div>
    <div class="card-b"><div class="chart-box sm"><canvas data-chart='<?= e(json_encode($pie)) ?>'></canvas></div>
      <div class="stat-mini" style="margin-top:12px">
        <?php foreach (array_slice($bySource, 0, 3, true) as $src => $v): ?><div><b><?= fmt_num($v['s']) ?></b><span><?= e($src) ?> · <?= fmt_num($v['e']) ?> conv.</span></div><?php endforeach; ?>
      </div>
    </div>
  </div>
</div>
<div class="card">
  <div class="card-h"><div><h3>Pages AI assistants send people to</h3><div class="sub">Landing pages, last <?= $range ?> days</div></div></div>
  <div class="table-wrap">
  <table class="t">
    <thead><tr><th>Page</th><th>Assistant</th><th class="num">Sessions</th><th class="num">Conversions</th></tr></thead>
    <tbody>
    <?php foreach ($pages as $p): ?>
      <tr>
        <td class="url"><a href="<?= e(rtrim($site['base_url'], '/') . $p['page']) ?>" target="_blank" rel="noopener"><?= e($p['page'] ?: '/') ?></a></td>
        <td><span class="site-dot" style="background:<?= e($colors[$p['source']] ?? '#94a3b8') ?>"></span> <?= e($p['source']) ?></td>
        <td class="num"><b><?= fmt_num($p['s']) ?></b></td>
        <td class="num"><?= fmt_num($p['e']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
<script src="assets/js/chart.umd.min.js"></script>
<?php layout_end();
