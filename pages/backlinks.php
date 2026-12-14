<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('Backlinks', 'backlinks', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$st = db()->prepare('SELECT * FROM backlink_changes WHERE site_id = ? ORDER BY seen DESC, domain_rank DESC');
$st->execute([$sid]);
$by = ['new' => [], 'lost' => []];
foreach ($st as $r) $by[$r['status']][] = $r;
$fetched = setting('backlinks_checked_' . $sid) ?: null;
$snap = db()->prepare('SELECT * FROM seo_snapshots WHERE site_id = ? ORDER BY d DESC LIMIT 1');
$snap->execute([$sid]);
$snap = $snap->fetch();
?>
<div class="grid kpis">
  <div class="card kpi c-emerald"><div class="icon"><?= icon('plus') ?></div><div class="label">New linking domains</div><div class="value"><?= count($by['new']) ?></div><div class="foot">last 30 days</div></div>
  <div class="card kpi c-rose"><div class="icon"><?= icon('logout') ?></div><div class="label">Lost linking domains</div><div class="value"><?= count($by['lost']) ?></div><div class="foot">last 30 days</div></div>
  <div class="card kpi c-indigo"><div class="icon"><?= icon('sites') ?></div><div class="label">Referring domains</div><div class="value"><?= fmt_num($snap['ref_domains'] ?? null) ?></div><div class="foot">total</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('award') ?></div><div class="label">Backlinks</div><div class="value"><?= fmt_num($snap['backlinks'] ?? null) ?></div><div class="foot">total</div></div>
</div>
<?php if (!$fetched): ?>
  <div class="card"><div class="empty"><b>No backlink data yet</b>Needs DataForSEO in Settings. Updated once a week with “Sync data” or the daily cron (about $0.05 per website).</div></div>
<?php endif; ?>
<?php foreach (['new' => ['New backlinks', 'First seen'], 'lost' => ['Lost backlinks', 'Last seen']] as $k => [$title, $dateLabel]): if (!$fetched) break; ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-h"><div><h3><?= $title ?></h3><div class="sub">One link per referring domain · DataForSEO · checked <?= e(time_ago($fetched)) ?></div></div></div>
  <div class="table-wrap">
  <?php if (!$by[$k]): ?><div class="empty">None in the last 30 days.</div><?php else: ?>
  <table class="t">
    <thead><tr><th>Linking page</th><th>Links to</th><th>Anchor</th><th>Type</th><th class="num">Domain rank</th><th><?= $dateLabel ?></th></tr></thead>
    <tbody>
    <?php foreach ($by[$k] as $b): ?>
      <tr>
        <td class="url" style="max-width:320px;word-break:break-all"><b><?= e($b['domain_from']) ?></b><br><a href="<?= e($b['url_from']) ?>" target="_blank" rel="noopener nofollow" class="muted"><?= e(short_url($b['url_from'])) ?></a></td>
        <td class="url" style="max-width:220px;word-break:break-all"><?= e(short_url($b['url_to'])) ?></td>
        <td style="max-width:220px;word-break:break-word"><?= $b['anchor'] !== '' ? e($b['anchor']) : '<span class="muted">–</span>' ?></td>
        <td><span class="badge <?= $b['dofollow'] ? 'b-ok' : 'b-muted' ?>"><?= $b['dofollow'] ? 'dofollow' : 'nofollow' ?></span></td>
        <td class="num"><?= fmt_num($b['domain_rank']) ?></td>
        <td class="muted"><?= $b['seen'] ? e(date('j M Y', strtotime($b['seen']))) : '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>
<?php layout_end();
