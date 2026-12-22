<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

// Manual "Sync data" / "Run crawl" triggered by an admin.
if (!is_post()) {
    redirect('index.php');
}
csrf_check();
$siteId = (int)($_POST['site_id'] ?? 0);
$what = (string)($_POST['what'] ?? '');
$st = db()->prepare('SELECT * FROM sites WHERE id = ?');
$st->execute([$siteId]);
$site = $st->fetch();
if (!$site) {
    flash('error', 'Website not found.');
    redirect('index.php');
}
ignore_user_abort(true);
@set_time_limit(900);

if ($what === 'sync') {
    $log = Sync::site($site);
    $errors = array_filter($log, fn($l) => !$l[0]);
    foreach ($log as [$ok, $msg]) {
        flash($ok ? 'success' : 'error', $msg);
    }
    redirect(url_for('dashboard', ['site' => $siteId]));
}
if ($what === 'summary') {
    try {
        Insights::aiSummary($site);
        flash('success', 'New AI briefing written.');
    } catch (Throwable $ex) {
        flash('error', 'AI briefing failed: ' . $ex->getMessage());
    }
    redirect(url_for('dashboard', ['site' => $siteId]));
}
if ($what === 'crawl') {
    $r = Crawler::run($site);
    foreach (Health::run($site) as $a) flash('error', 'Health: ' . $a);
    if ($r['status'] === 'error') {
        flash('error', 'Crawl failed: ' . implode(' ', $r['messages']));
    } else {
        flash($r['status'] === 'ok' ? 'success' : 'warning', sprintf('%sCrawl finished: %d URLs in sitemap (+%d / −%d), %d key pages checked, %d changes.%s',
            $r['baseline'] ? 'Baseline ' : '', $r['urls_total'], $r['urls_added'], $r['urls_removed'], $r['pages_checked'], $r['changes_count'],
            $r['messages'] ? ' ' . implode(' ', $r['messages']) : ''));
    }
    redirect(url_for('crawls', ['site' => $siteId]));
}
redirect('index.php');
