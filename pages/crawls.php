<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
if (!$site) {
    layout_start('Crawl History', 'crawls');
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$st = db()->prepare('SELECT * FROM crawls WHERE site_id = ? ORDER BY id DESC LIMIT 60');
$st->execute([$sid]);
$rows = $st->fetchAll();
$urls = db()->prepare('SELECT COUNT(*) FROM site_urls WHERE site_id = ? AND active = 1');
$urls->execute([$sid]);
$activeUrls = (int)$urls->fetchColumn();
$snaps = db()->prepare('SELECT * FROM page_snapshots WHERE site_id = ? ORDER BY url');
$snaps->execute([$sid]);
$pages = $snaps->fetchAll();

layout_start('Crawl History', 'crawls', $sites, $site);
?>
<div class="grid cols-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>Crawl runs</h3><div class="sub">Runs daily via cron · <?= fmt_num($activeUrls) ?> URLs currently in sitemap</div></div>
      <?php if (is_admin()): ?>
        <form method="post" action="<?= e(url_for('run')) ?>"><?= csrf_field() ?><input type="hidden" name="site_id" value="<?= $sid ?>"><input type="hidden" name="what" value="crawl">
          <button class="btn btn-primary btn-sm" type="submit"><?= icon('refresh') ?> Run crawl now</button></form>
      <?php endif; ?>
    </div>
    <div class="card-b flush table-wrap">
      <?php if (!$rows): ?><div class="empty"><b>No crawls yet</b>Set up the cron job or click “Run crawl now”.</div><?php else: ?>
      <table class="t"><thead><tr><th>Started</th><th>Status</th><th class="num">URLs</th><th class="num">Added</th><th class="num">Removed</th><th class="num">Pages</th><th class="num">Changes</th></tr></thead><tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td style="white-space:nowrap"><?= e(date('j M Y, H:i', strtotime($r['started_at']))) ?><?php if ($r['is_baseline']): ?> <span class="badge b-muted">baseline</span><?php endif; ?>
            <?php if ($r['message']): ?><div class="muted" style="font-size:12px;white-space:pre-wrap"><?= e(mb_strimwidth($r['message'], 0, 300, '…')) ?></div><?php endif; ?></td>
          <td><span class="badge b-<?= $r['status'] === 'ok' ? 'ok' : ($r['status'] === 'error' ? 'error' : 'warning') ?>"><?= e($r['status']) ?></span></td>
          <td class="num"><?= fmt_num($r['urls_total']) ?></td>
          <td class="num" style="color:var(--emerald)">+<?= fmt_num($r['urls_added']) ?></td>
          <td class="num" style="color:var(--rose)">−<?= fmt_num($r['urls_removed']) ?></td>
          <td class="num"><?= fmt_num($r['pages_checked']) ?></td>
          <td class="num"><b><?= fmt_num($r['changes_count']) ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>Monitored key pages</h3><div class="sub">Latest snapshot per page</div></div></div>
    <div class="card-b flush">
      <?php if (!$pages): ?><div class="empty">No snapshots yet.</div><?php else: ?>
      <ul class="feed">
        <?php foreach ($pages as $p): $ok = $p['status_code'] >= 200 && $p['status_code'] < 400; ?>
          <li><span class="dot <?= $ok ? 'dot-info' : 'dot-critical' ?>"></span>
            <div style="min-width:0">
              <div class="what"><?= e(short_url($p['url'])) ?> <span class="badge <?= $ok ? 'b-ok' : 'b-critical' ?>"><?= (int)$p['status_code'] ?></span></div>
              <div class="where"><?= e(mb_strimwidth((string)$p['title'], 0, 80, '…')) ?> · <?= fmt_num($p['word_count']) ?> words</div>
            </div></li>
        <?php endforeach; ?>
      </ul><?php endif; ?>
    </div>
  </div>
</div>
<?php layout_end();
