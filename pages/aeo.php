<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
if (!$site) {
    layout_start('AEO Score', 'aeo');
    no_sites_notice();
    layout_end();
    return;
}
// Live check on every visit (a few parallel requests to the site), so results are always current.
$r = AiVisibility::check($site);
$passed = count(array_filter($r['checks'], fn($c) => $c[2]));
$total = count($r['checks']);
AiVisibility::save($site, $r);

$st = db()->prepare('SELECT d, passed, total, failed FROM aeo_scores WHERE site_id = ? AND d >= (CURDATE() - INTERVAL 180 DAY) ORDER BY d');
$st->execute([$site['id']]);
$hist = $st->fetchAll();
// What changed between consecutive days: checks that started failing or got fixed.
$events = [];
$prev = null;
foreach ($hist as $h) {
    $now = json_decode($h['failed'], true) ?: [];
    if ($prev !== null) {
        foreach (array_diff($now, $prev) as $c) $events[] = [$h['d'], $c, false];
        foreach (array_diff($prev, $now) as $c) $events[] = [$h['d'], $c, true];
    }
    $prev = $now;
}
$chart = ['type' => 'line', 'data' => ['labels' => array_map(fn($h) => date('j M', strtotime($h['d'])), $hist), 'datasets' => [
    ['label' => 'AEO score %', 'data' => array_map(fn($h) => round($h['passed'] / max(1, $h['total']) * 100), $hist),
     'borderColor' => '#6d4aff', 'backgroundColor' => 'rgba(109,74,255,.12)', 'fill' => true, 'tension' => .3, 'pointRadius' => 3]]],
    'options' => ['scales' => ['y' => ['min' => 0, 'max' => 100]], 'plugins' => ['legend' => ['display' => false]]]];

layout_start('AEO Score', 'aeo', $sites, $site);
?>
<div class="grid cols-2" style="margin-bottom:20px;align-items:start">
  <div class="card">
    <div class="card-h"><div><h3>Score over time</h3><div class="sub">% of checks passed · saved daily by the cron job and on every visit</div></div>
      <span class="badge <?= $passed === $total ? 'b-ok' : 'b-warning' ?>"><?= round($passed / max(1, $total) * 100) ?>%</span></div>
    <div class="card-b"><div class="chart-box sm"><canvas data-chart='<?= e(json_encode($chart)) ?>'></canvas></div>
      <?php if (count($hist) < 2): ?><p class="muted" style="margin:10px 0 0">The line builds up from today, one point per day.</p><?php endif; ?></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>What changed</h3><div class="sub">Checks that were fixed or broke, newest first</div></div></div>
    <div class="table-wrap">
    <?php if (!$events): ?><div class="empty"><b>No changes yet</b>Fixed or broken checks will appear here.</div>
    <?php else: ?>
    <table class="t"><tbody>
      <?php foreach (array_slice(array_reverse($events), 0, 8) as [$d, $c, $fixed]): ?>
        <tr><td class="muted" style="white-space:nowrap"><?= e(date('j M Y', strtotime($d))) ?></td><td><?= e($c) ?></td>
          <td><span class="badge <?= $fixed ? 'b-ok' : 'b-critical' ?>"><?= $fixed ? 'Fixed' : 'Broke' ?></span></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    </div>
  </div>
</div>
<div class="card">
  <div class="card-h"><h3>AI search readiness · <?= e($site['name']) ?></h3><span class="badge <?= $passed === $total ? 'b-ok' : 'b-warning' ?>"><?= $passed ?> / <?= $total ?> passed</span></div>
  <div class="card-b muted">Checks whether ChatGPT, Claude, Perplexity, Gemini and Copilot can crawl this website, understand the business and quote its answers. Checked live just now.</div>
  <div class="table-wrap">
  <table class="t">
    <thead><tr><th>Area</th><th>Check</th><th>Result</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($r['checks'] as [$area, $label, $ok, $detail]): ?>
      <tr>
        <td class="muted"><?= e($area) ?></td>
        <td><?= e($label) ?></td>
        <td><span class="badge <?= $ok ? 'b-ok' : 'b-critical' ?>"><?= $ok ? 'OK' : 'Fix' ?></span></td>
        <td style="max-width:520px;word-break:break-word"><?= e($detail) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<div class="card">
  <div class="card-h"><h3>Key pages</h3></div>
  <div class="table-wrap">
  <table class="t">
    <thead><tr><th>Page</th><th>Status</th><th>Schema types</th><th>FAQ</th><th>Words</th></tr></thead>
    <tbody>
    <?php foreach ($r['pages'] as $p): ?>
      <tr>
        <td><a href="<?= e($p['url']) ?>" target="_blank" rel="noopener"><?= e(short_url($p['url'], $site['base_url'])) ?></a></td>
        <td><?= (int)$p['status'] ?></td>
        <td style="max-width:420px;word-break:break-word"><?= $p['types'] ? e(implode(', ', $p['types'])) : '<span class="muted">none</span>' ?></td>
        <td><?= $p['faq'] ? '✓' : '<span class="muted">–</span>' ?></td>
        <td><?= fmt_num($p['words']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<script src="assets/js/chart.umd.min.js"></script>
<?php layout_end();
