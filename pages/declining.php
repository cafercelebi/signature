<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('Declining Pages', 'declining', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$minDrop = in_array((int)($_GET['drop'] ?? 30), [20, 30, 50], true) ? (int)($_GET['drop'] ?? 30) : 30;
// Pages with at least 5 clicks before, now down by $minDrop% or more; biggest click loss first.
$st = db()->prepare('SELECT *, clicks_prev - clicks_cur AS lost FROM page_trends
    WHERE site_id = ? AND clicks_prev >= 5 AND clicks_cur <= clicks_prev * (1 - ? / 100)
    ORDER BY lost DESC LIMIT 200');
$st->execute([$sid, $minDrop]);
$rows = $st->fetchAll();
$u = db()->prepare('SELECT MAX(updated_at) FROM page_trends WHERE site_id = ?');
$u->execute([$sid]);
$updated = $u->fetchColumn();
$span = explode('|', (string)setting('page_trends_range_' . $sid));
$fmt = fn($d) => date('j M', strtotime($d));
$period = count($span) === 4 ? $fmt($span[2]) . ' – ' . $fmt($span[3]) . ' vs ' . $fmt($span[0]) . ' – ' . $fmt($span[1]) : 'Last 28 days vs the 28 days before';
?>
<div class="toolbar">
  <div class="seg">
    <?php foreach ([20, 30, 50] as $d): ?>
      <a class="<?= $d === $minDrop ? 'on' : '' ?>" href="<?= e(url_for('declining', ['site' => $sid, 'drop' => $d])) ?>">−<?= $d ?>% or more</a>
    <?php endforeach; ?>
  </div>
</div>
<div class="card">
  <div class="card-h"><div><h3>Pages losing Google clicks</h3><div class="sub"><?= e($period) ?> · Search Console · updated <?= e(time_ago($updated ?: null)) ?></div></div>
    <span class="badge <?= $rows ? 'b-warning' : 'b-ok' ?>"><?= count($rows) ?> page<?= count($rows) === 1 ? '' : 's' ?></span></div>
  <div class="table-wrap">
  <?php if (!$updated): ?><div class="empty"><b>No data yet</b>Appears after the next “Sync data”.</div>
  <?php elseif (!$rows): ?><div class="empty"><b>No declining pages</b>No page lost <?= $minDrop ?>% or more of its clicks.</div>
  <?php else: ?>
  <table class="t">
    <thead><tr><th>Page</th><th class="num">Clicks before</th><th class="num">Clicks now</th><th class="num">Change</th><th class="num">Impressions</th><th class="num">Position</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="url"><a href="<?= e($r['page']) ?>" target="_blank" rel="noopener"><?= e(short_url($r['page'])) ?></a></td>
        <td class="num"><?= fmt_num($r['clicks_prev']) ?></td>
        <td class="num"><b><?= fmt_num($r['clicks_cur']) ?></b></td>
        <td class="num"><?= fmt_delta((float)$r['clicks_cur'], (float)$r['clicks_prev']) ?></td>
        <td class="num"><?= fmt_num($r['impr_prev']) ?> → <?= fmt_num($r['impr_cur']) ?></td>
        <td class="num"><?= $r['pos_prev'] === null ? '–' : number_format((float)$r['pos_prev'], 1) ?> → <?= $r['pos_cur'] === null ? '–' : number_format((float)$r['pos_cur'], 1) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted" style="padding:0 20px">Fewer impressions = Google shows the page less (rankings or demand fell). Same impressions but fewer clicks = check the title and description. Compare with <a href="<?= e(url_for('changes', ['site' => $sid])) ?>">Site Changes</a> for edits made in this period.</p>
  <?php endif; ?>
  </div>
</div>
<?php layout_end();
