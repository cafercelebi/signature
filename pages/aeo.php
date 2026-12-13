<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
if (!$site) {
    layout_start('AEO / GEO', 'aeo');
    no_sites_notice();
    layout_end();
    return;
}
// Live check on every visit (a few parallel requests to the site), so results are always current.
$r = AiVisibility::check($site);
$passed = count(array_filter($r['checks'], fn($c) => $c[2]));
$total = count($r['checks']);

layout_start('AEO / GEO', 'aeo', $sites, $site);
?>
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
<?php layout_end();
