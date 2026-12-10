<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

if (is_post()) {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'delete' && $id) {
        $pdo = db();
        foreach (['changes', 'crawls', 'page_snapshots', 'site_urls', 'metrics_daily', 'top_queries', 'top_pages', 'channels', 'seo_snapshots', 'user_sites'] as $t) {
            $pdo->prepare("DELETE FROM $t WHERE site_id = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM sites WHERE id = ?')->execute([$id]);
        log_activity('site_delete', "Site #$id deleted");
        flash('success', 'Website and all its data were deleted.');
    }
    redirect(url_for('sites'));
}

$rows = db()->query('SELECT s.*,
    (SELECT COUNT(*) FROM site_urls u WHERE u.site_id = s.id AND u.active = 1) urls,
    (SELECT MAX(started_at) FROM crawls c WHERE c.site_id = s.id) last_crawl,
    (SELECT COUNT(*) FROM changes ch WHERE ch.site_id = s.id AND ch.detected_at > (NOW() - INTERVAL 7 DAY)) changes7
    FROM sites s ORDER BY s.name')->fetchAll();

layout_start('Websites', 'sites');
?>
<div class="toolbar">
  <p class="muted" style="margin:0">Websites monitored by the CRM. Each website can have its own Search Console property, GA4 property and key pages.</p>
  <div class="spacer"></div>
  <a class="btn btn-primary" href="<?= e(url_for('site_edit')) ?>"><?= icon('plus') ?> Add website</a>
</div>
<div class="card table-wrap">
  <?php if (!$rows): ?><div class="empty"><b>No websites yet</b>Add your first website to start monitoring.</div><?php else: ?>
  <table class="t">
    <thead><tr><th>Website</th><th>Search Console</th><th>GA4</th><th class="num">Sitemap URLs</th><th>Last crawl</th><th class="num">Changes (7d)</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $s): ?>
      <tr>
        <td><span class="site-dot" style="background:<?= e($s['color']) ?>"></span> <b><?= e($s['name']) ?></b><div class="muted"><?= e($s['base_url']) ?></div></td>
        <td><?= $s['gsc_property'] ? e($s['gsc_property']) : '<span class="muted">not set</span>' ?></td>
        <td><?= $s['ga4_property'] ? e($s['ga4_property']) : '<span class="muted">not set</span>' ?></td>
        <td class="num"><?= fmt_num($s['urls']) ?></td>
        <td><?= e(time_ago($s['last_crawl'])) ?></td>
        <td class="num"><?= fmt_num($s['changes7']) ?></td>
        <td><?= $s['active'] ? '<span class="badge b-ok">active</span>' : '<span class="badge b-muted">inactive</span>' ?>
            <?= $s['crawl_enabled'] ? '' : '<span class="badge b-warning">crawl off</span>' ?></td>
        <td class="actions" style="justify-content:flex-end">
          <a class="btn btn-light btn-sm" href="<?= e(url_for('site_edit', ['id' => $s['id']])) ?>">Edit</a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="action" value="delete">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Delete <?= e($s['name']) ?> and ALL its stored data? This cannot be undone.">Delete</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php layout_end();
