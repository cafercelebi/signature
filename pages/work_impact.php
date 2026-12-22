<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('Work Impact', 'work_impact', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$entries = Insights::workImpact($site);
$pct = fn(?float $now, ?float $before) => $before ? ($now - $before) / $before * 100 : null;
$measured = array_filter($entries, fn($e) => $e['impact'] !== null);
$up = count(array_filter($measured, fn($e) => $e['impact']['after']['clicks'] > $e['impact']['before']['clicks']));
?>
<div class="grid kpis">
  <div class="card kpi c-violet"><div class="icon"><?= icon('log') ?></div><div class="label">Tasks with a page</div><div class="value"><?= count($entries) ?></div><div class="foot">last 180 days</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('chart') ?></div><div class="label">Measured</div><div class="value"><?= count($measured) ?></div><div class="foot">7+ days of data after the work</div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('award') ?></div><div class="label">Pages with more clicks after</div><div class="value"><?= $up ?></div><div class="foot">of <?= count($measured) ?> measured</div></div>
</div>
<div class="card">
  <div class="card-h"><div><h3>Did the work move the numbers?</h3><div class="sub">Google clicks per day on the page: 28 days before the work vs up to 28 days after · compared with the whole website</div></div></div>
  <div class="table-wrap">
  <?php if (!$entries): ?><div class="empty"><b>No work with a page yet</b>Add the page you worked on (e.g. /airport-transfers/) to <a href="<?= e(url_for('worklog', ['site' => $sid])) ?>">Work Log</a> entries. Impact shows after the next “Sync data” and 7 days of data.</div>
  <?php else: ?>
  <table class="t">
    <thead><tr><th>Date</th><th>Work</th><th>Page</th><th class="num">Clicks/day before → after</th><th class="num">Change</th><th class="num">Whole site</th><th class="num">Position</th></tr></thead>
    <tbody>
    <?php foreach ($entries as $e): $i = $e['impact']; $s = $e['site_impact']; ?>
      <tr>
        <td class="muted" style="white-space:nowrap"><?= e(date('j M Y', strtotime($e['work_date']))) ?></td>
        <td><b><?= e($e['title'] ?: '(untitled)') ?></b><div class="muted" style="font-size:12px"><?= e($e['category']) ?> · <?= e($e['full_name'] ?: $e['username']) ?></div></td>
        <td class="url"><a href="<?= e(rtrim($site['base_url'], '/') . '/' . ltrim($e['page'], '/')) ?>" target="_blank" rel="noopener"><?= e($e['page']) ?></a></td>
        <?php if (!$i): ?>
          <td class="num muted" colspan="4"><?= $e['has_data'] ? 'Measuring… (needs 7 days after the work)' : 'No Search Console data for this page yet' ?></td>
        <?php else: $chg = $pct($i['after']['clicks'], $i['before']['clicks']); $sc = $s ? $pct($s['after']['clicks'], $s['before']['clicks']) : null; ?>
          <td class="num"><?= number_format($i['before']['clicks'], 1) ?> → <b><?= number_format($i['after']['clicks'], 1) ?></b><div class="muted" style="font-size:12px"><?= $i['days_after'] ?> days after</div></td>
          <td class="num"><?= $chg === null ? '<span class="muted">new</span>' : '<b style="color:' . ($chg >= 0 ? '#047857' : '#be123c') . '">' . ($chg >= 0 ? '+' : '') . round($chg) . '%</b>' ?></td>
          <td class="num muted"><?= $sc === null ? '–' : ($sc >= 0 ? '+' : '') . round($sc) . '%' ?></td>
          <td class="num"><?= $i['before']['position'] ? number_format($i['before']['position'], 1) : '–' ?> → <?= $i['after']['position'] ? number_format($i['after']['position'], 1) : '–' ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted" style="padding:0 20px">A page that beats the “whole site” change gained from the work itself, not from season or demand. Lower position number = higher on Google.</p>
  <?php endif; ?>
  </div>
</div>
<?php layout_end();
