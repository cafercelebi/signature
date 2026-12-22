<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$sites = visible_sites();
$site = pick_site($sites);
layout_start('Dashboard', 'dashboard', $sites, $site);
if (!$site) {
    no_sites_notice();
    layout_end();
    return;
}
$sid = (int)$site['id'];
$range = in_array((int)($_GET['range'] ?? 28), [7, 28, 90], true) ? (int)($_GET['range'] ?? 28) : 28;

// Current and previous period from stored daily metrics
// End on the last day both sources have data: Search Console lags GA4 by 2-3 days, so a GA4-based end date
// would leave the newest days without clicks and show a false drop.
$latest = db()->prepare('SELECT MAX(CASE WHEN gsc_clicks IS NOT NULL THEN d END) g, MAX(CASE WHEN ga_sessions IS NOT NULL THEN d END) a FROM metrics_daily WHERE site_id = ?');
$latest->execute([$sid]);
$ends = array_filter($latest->fetch() ?: []);
$end = $ends ? min($ends) : date('Y-m-d', strtotime('-1 day'));
$start = date('Y-m-d', strtotime("$end -" . ($range - 1) . ' days'));
$pEnd = date('Y-m-d', strtotime("$start -1 day"));
$pStart = date('Y-m-d', strtotime("$pEnd -" . ($range - 1) . ' days'));

$sumSql = 'SELECT SUM(gsc_clicks) clicks, SUM(gsc_impressions) impr,
    SUM(gsc_position * gsc_impressions) / NULLIF(SUM(gsc_impressions),0) pos,
    SUM(ga_sessions) sessions, SUM(ga_organic) organic, SUM(ga_users) users, SUM(ga_conversions) conv,
    SUM(conv_organic) conv_org, SUM(conv_paid) conv_paid, SUM(ga_paid) paid, SUM(ads_clicks) ad_clicks, SUM(ads_cost) ad_cost, COUNT(*) n
    FROM metrics_daily WHERE site_id = ? AND d BETWEEN ? AND ?';
$q = db()->prepare($sumSql);
$q->execute([$sid, $start, $end]);
$cur = $q->fetch();
$q->execute([$sid, $pStart, $pEnd]);
$prev = $q->fetch();
$ctr = fn($r) => ($r['impr'] ?? 0) > 0 ? $r['clicks'] / $r['impr'] * 100 : null;
$f = fn($v) => $v === null ? null : (float)$v;

$daily = db()->prepare('SELECT d, gsc_clicks, gsc_impressions, gsc_position, ga_sessions, ga_organic, ga_paid FROM metrics_daily WHERE site_id = ? AND d BETWEEN ? AND ? ORDER BY d');
$daily->execute([$sid, $start, $end]);
$series = ['labels' => [], 'clicks' => [], 'impr' => [], 'pos' => [], 'sessions' => [], 'organic' => [], 'paid' => [], 'work' => []];
// Work Log entries become markers on the search chart, so the effect of the work is visible.
$wq = db()->prepare("SELECT work_date, title, category FROM work_log WHERE site_id = ? AND work_date BETWEEN ? AND ?");
$wq->execute([$sid, $start, $end]);
$workByDay = [];
foreach ($wq as $w) $workByDay[$w['work_date']][] = ($w['title'] ?: $w['category']);
foreach ($daily as $r) {
    $series['work'][] = $workByDay[$r['d']] ?? [];
    $series['labels'][] = date('j M', strtotime($r['d']));
    $series['clicks'][] = $r['gsc_clicks'] === null ? null : (int)$r['gsc_clicks'];
    $series['impr'][] = $r['gsc_impressions'] === null ? null : (int)$r['gsc_impressions'];
    $series['pos'][] = $r['gsc_position'] === null ? null : (float)$r['gsc_position'];
    $series['sessions'][] = $r['ga_sessions'] === null ? null : (int)$r['ga_sessions'];
    $series['organic'][] = $r['ga_organic'] === null ? null : (int)$r['ga_organic'];
    $series['paid'][] = $r['ga_paid'] === null ? null : (int)$r['ga_paid'];
}

$ch = db()->prepare('SELECT channel, sessions FROM channels WHERE site_id = ? ORDER BY sessions DESC');
$ch->execute([$sid]);
$channels = $ch->fetchAll();

$tq = db()->prepare('SELECT * FROM top_queries WHERE site_id = ? ORDER BY clicks DESC, impressions DESC LIMIT 8');
$tq->execute([$sid]);
$topQueries = $tq->fetchAll();
$tp = db()->prepare('SELECT * FROM top_pages WHERE site_id = ? ORDER BY clicks DESC, impressions DESC LIMIT 8');
$tp->execute([$sid]);
$topPages = $tp->fetchAll();

$seo = db()->prepare('SELECT * FROM seo_snapshots WHERE site_id = ? ORDER BY d DESC LIMIT 2');
$seo->execute([$sid]);
$seoRows = $seo->fetchAll();
$seoNow = $seoRows[0] ?? null;
$seoPrev = $seoRows[1] ?? null;

$kwCount = db()->prepare('SELECT COUNT(*) FROM top_queries WHERE site_id = ?');
$kwCount->execute([$sid]);
$gscKeywords = (int)$kwCount->fetchColumn();

$rc = db()->prepare('SELECT * FROM changes WHERE site_id = ? ORDER BY detected_at DESC, id DESC LIMIT 8');
$rc->execute([$sid]);
$recent = $rc->fetchAll();

$lc = db()->prepare('SELECT * FROM crawls WHERE site_id = ? ORDER BY id DESC LIMIT 1');
$lc->execute([$sid]);
$lastCrawl = $lc->fetch();
$c7 = db()->prepare("SELECT severity, COUNT(*) n FROM changes WHERE site_id = ? AND detected_at > (NOW() - INTERVAL 7 DAY) GROUP BY severity");
$c7->execute([$sid]);
$sev = ['info' => 0, 'warning' => 0, 'critical' => 0];
foreach ($c7 as $r) $sev[$r['severity']] = (int)$r['n'];

$hs = db()->prepare('SELECT * FROM site_health WHERE site_id = ? ORDER BY d DESC LIMIT 1');
$hs->execute([$sid]);
$health = $hs->fetch();
$up = db()->prepare('SELECT AVG(http_status BETWEEN 200 AND 399) * 100 FROM site_health WHERE site_id = ? AND d > (CURDATE() - INTERVAL 30 DAY)');
$up->execute([$sid]);
$uptime = $up->fetchColumn();

$lastSync = setting('last_sync_' . $sid, '');
$aiSummary = json_decode((string)setting('ai_summary_' . $sid), true);
$hasData = (int)($cur['n'] ?? 0) > 0;
?>
<section class="hero">
  <div class="hero-row">
    <div>
      <span class="pill"><span class="site-dot" style="background:<?= e($site['color']) ?>"></span><?= e(parse_url($site['base_url'], PHP_URL_HOST)) ?></span>
      <h2 style="margin-top:12px"><?= e($site['name']) ?></h2>
      <p><?= e(date('j M Y', strtotime($start))) ?> – <?= e(date('j M Y', strtotime($end))) ?> · compared with the previous <?= $range ?> days · data synced <?= e(time_ago($lastSync ?: null)) ?></p>
    </div>
    <div class="actions">
      <div class="seg" style="background:rgba(255,255,255,.15);border-color:rgba(255,255,255,.3)">
        <?php foreach ([7, 28, 90] as $r): ?>
          <a class="<?= $r === $range ? 'on' : '' ?>" style="<?= $r === $range ? '' : 'color:#fff' ?>" href="<?= e(url_for('dashboard', ['site' => $sid, 'range' => $r])) ?>"><?= $r ?> days</a>
        <?php endforeach; ?>
      </div>
      <?php if (is_admin()): ?>
        <form method="post" action="<?= e(url_for('run')) ?>" style="display:inline">
          <?= csrf_field() ?><input type="hidden" name="site_id" value="<?= $sid ?>"><input type="hidden" name="what" value="sync">
          <button class="btn btn-ghost-w btn-sm" type="submit"><?= icon('refresh') ?> Sync data</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if (!$hasData): ?>
  <div class="alert alert-info">No traffic data stored for this website yet.
    <?= is_admin() ? 'Set up a data source under <a href="' . e(url_for('settings')) . '">Settings &amp; APIs</a>, add the Search Console / GA4 property to the website, then click “Sync data”.' : 'An administrator needs to connect the data source.' ?>
  </div>
<?php endif; ?>

<div class="grid kpis">
  <div class="card kpi c-indigo"><div class="icon"><?= icon('click') ?></div><div class="label">Organic clicks (Google)</div>
    <div class="value"><?= fmt_num($cur['clicks']) ?></div><div class="foot"><?= fmt_delta($f($cur['clicks']), $f($prev['clicks'])) ?> vs prev.</div></div>
  <div class="card kpi c-sky"><div class="icon"><?= icon('eye') ?></div><div class="label">Impressions</div>
    <div class="value"><?= fmt_num($cur['impr']) ?></div><div class="foot"><?= fmt_delta($f($cur['impr']), $f($prev['impr'])) ?> vs prev.</div></div>
  <div class="card kpi c-violet"><div class="icon"><?= icon('target') ?></div><div class="label">Avg. position</div>
    <div class="value"><?= fmt_num($cur['pos'], 1) ?></div><div class="foot"><?= fmt_delta($f($cur['pos']), $f($prev['pos']), true) ?> vs prev.</div></div>
  <div class="card kpi c-amber"><div class="icon"><?= icon('chart') ?></div><div class="label">CTR</div>
    <div class="value"><?= $ctr($cur) === null ? '–' : number_format($ctr($cur), 2) . '%' ?></div><div class="foot"><?= fmt_delta($ctr($cur), $ctr($prev)) ?> vs prev.</div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('leaf') ?></div><div class="label">Organic sessions</div>
    <div class="value"><?= fmt_num($cur['organic']) ?></div><div class="foot"><?= fmt_delta($f($cur['organic']), $f($prev['organic'])) ?> vs prev.</div></div>
  <div class="card kpi c-rose"><div class="icon"><?= icon('users') ?></div><div class="label">Total sessions</div>
    <div class="value"><?= fmt_num($cur['sessions']) ?></div><div class="foot"><?= fmt_delta($f($cur['sessions']), $f($prev['sessions'])) ?> vs prev.</div></div>
  <div class="card kpi c-emerald"><div class="icon"><?= icon('award') ?></div><div class="label">Conversions</div>
    <div class="value"><?= fmt_num($cur['conv']) ?></div><div class="foot"><?= $cur['conv'] === null ? 'GA4 key events not synced yet' : fmt_delta($f($cur['conv']), $f($prev['conv'])) . ' vs prev.<br>Organic ' . fmt_num($cur['conv_org']) . ' · Ads ' . fmt_num($cur['conv_paid']) ?></div></div>
  <div class="card kpi c-indigo"><div class="icon"><?= icon('click') ?></div><div class="label">Ad clicks (Google Ads)</div>
    <div class="value"><?= fmt_num($cur['ad_clicks']) ?></div><div class="foot"><?= $cur['ad_clicks'] === null ? 'Link Google Ads to GA4' : fmt_delta($f($cur['ad_clicks']), $f($prev['ad_clicks'])) . ' vs prev.<br>' . fmt_num($cur['paid']) . ' paid sessions' ?></div></div>
  <div class="card kpi c-rose"><div class="icon"><?= icon('chart') ?></div><div class="label">Ad spend</div>
    <div class="value"><?= $cur['ad_cost'] === null ? '–' : '$' . fmt_num($cur['ad_cost']) ?></div><div class="foot"><?= $cur['ad_cost'] === null ? 'Link Google Ads to GA4' : fmt_delta($f($cur['ad_cost']), $f($prev['ad_cost']), true) . ' vs prev.<br>' . ((int)$cur['conv_paid'] > 0 ? '$' . fmt_num($cur['ad_cost'] / $cur['conv_paid'], 2) . ' per conversion' : 'no ad conversions') ?></div></div>
</div>

<div class="card" style="margin-bottom:20px">
  <div class="card-h"><div><h3>Site health</h3><div class="sub"><?= $health ? 'Checked ' . e(time_ago($health['checked_at'])) : 'Runs with the daily crawl' ?></div></div></div>
  <div class="card-b">
    <?php if (!$health): ?><p class="muted" style="margin:0">No health check yet. It runs with the daily cron or “Run crawl”.</p><?php else:
      $okHttp = $health['http_status'] >= 200 && $health['http_status'] < 400; ?>
    <div class="stat-mini">
      <div><b><span class="badge <?= $okHttp ? 'b-ok' : 'b-critical' ?>"><?= $okHttp ? 'Online' : 'DOWN ' . (int)$health['http_status'] ?></span></b><span>Uptime 30d: <?= $uptime === null ? '–' : number_format((float)$uptime, 1) . '%' ?></span></div>
      <div><b style="<?= $health['ssl_days'] !== null && $health['ssl_days'] <= 14 ? 'color:#be123c' : '' ?>"><?= $health['ssl_days'] === null ? '–' : (int)$health['ssl_days'] . ' days' ?></b><span>SSL certificate left</span></div>
      <div><b><?= $health['psi_score'] === null ? '–' : (int)$health['psi_score'] . '/100' ?></b><span>Mobile speed (PageSpeed)</span></div>
      <div><b><?= $health['lcp_ms'] === null ? '–' : number_format($health['lcp_ms'] / 1000, 1) . ' s' ?></b><span>LCP (good &lt; 2.5 s)</span></div>
      <div><b><?= $health['cls'] === null ? '–' : e($health['cls']) ?></b><span>CLS (good &lt; 0.1)</span></div>
      <div><b><?= $health['ai_blocked'] === '' ? 'None' : count(explode(',', $health['ai_blocked'])) ?></b><span>AI bots blocked<?= $health['ai_blocked'] !== '' ? ': ' . e($health['ai_blocked']) : '' ?></span></div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php if ($aiSummary || is_admin()): ?>
<div class="card" style="margin-bottom:20px">
  <div class="card-h"><div><h3>Weekly AI briefing</h3><div class="sub"><?= $aiSummary ? 'Written by Claude ' . e(time_ago($aiSummary['at'])) . ' from this website\'s data' : 'A plain-English summary and the 3 most valuable actions, written weekly by Claude' ?></div></div>
    <?php if (is_admin() && setting('anthropic_api_key') !== ''): ?>
      <form method="post" action="<?= e(url_for('run')) ?>"><?= csrf_field() ?><input type="hidden" name="site_id" value="<?= $sid ?>"><input type="hidden" name="what" value="summary">
        <button class="btn btn-light btn-sm" type="submit"><?= icon('refresh') ?> Write new briefing</button></form>
    <?php endif; ?></div>
  <div class="card-b">
    <?php if ($aiSummary): ?><div style="white-space:pre-wrap;line-height:1.6"><?= e($aiSummary['text']) ?></div>
    <?php elseif (setting('anthropic_api_key') === ''): ?><p class="muted" style="margin:0">Add a Claude API key under <a href="<?= e(url_for('settings')) ?>">Settings &amp; APIs</a> to get a weekly briefing (about US$0.05 per website per week).</p>
    <?php else: ?><p class="muted" style="margin:0">The first briefing is written by the next daily cron run, or click “Write new briefing”.</p><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="grid cols-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>Search performance</h3><div class="sub">Google Search Console · clicks and impressions per day · ◆ = Work Log entry</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas id="chartGsc"></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>SEO snapshot</h3><div class="sub"><?= $seoNow ? 'Updated ' . e(date('j M Y', strtotime($seoNow['d']))) : 'Search Console keywords' ?></div></div><?= icon('award') ?></div>
    <div class="card-b">
      <div class="stat-mini" style="margin-bottom:12px">
        <div><b><?= $seoNow ? fmt_num($seoNow['organic_keywords']) : fmt_num($gscKeywords) ?></b><span><?= $seoNow ? 'Ranking keywords' : 'Queries (28d)' ?></span></div>
        <div><b><?= $seoNow ? fmt_num($seoNow['domain_rank']) : '–' ?></b><span>Domain rank</span></div>
        <div><b><?= $seoNow ? fmt_num($seoNow['top10']) : '–' ?></b><span>Top-10 keywords</span></div>
      </div>
      <div class="stat-mini">
        <div><b><?= $seoNow ? fmt_num($seoNow['organic_traffic_est']) : '–' ?></b><span>Est. organic visits/mo</span></div>
        <div><b><?= $seoNow ? fmt_num($seoNow['backlinks']) : '–' ?></b><span>Backlinks</span></div>
        <div><b><?= $seoNow ? fmt_num($seoNow['ref_domains']) : '–' ?></b><span>Referring domains</span></div>
      </div>
      <?php if ($seoNow && $seoPrev): ?>
        <p class="muted" style="margin:12px 0 0">Keywords <?= fmt_delta($f($seoNow['organic_keywords']), $f($seoPrev['organic_keywords'])) ?> since <?= e(date('j M', strtotime($seoPrev['d']))) ?></p>
      <?php elseif (!$seoNow): ?>
        <p class="muted" style="margin:12px 0 0">Add DataForSEO credentials in Settings to see ranking keywords, domain rank and backlinks.</p>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="grid cols-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>Traffic</h3><div class="sub">Google Analytics 4 · total, organic and paid sessions</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas id="chartGa"></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>Traffic channels</h3><div class="sub">Sessions, last 28 days</div></div></div>
    <div class="card-b"><div class="chart-box"><canvas id="chartChannels"></canvas></div></div>
  </div>
</div>

<div class="grid cols-even" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><h3>Top search queries</h3><a href="<?= e(url_for('keywords', ['site' => $sid])) ?>">View all →</a></div>
    <div class="card-b flush table-wrap">
      <?php if (!$topQueries): ?><div class="empty">No query data yet.</div><?php else:
        $maxC = max(1, max(array_column($topQueries, 'clicks'))); ?>
      <table class="t"><thead><tr><th>Query</th><th class="num">Clicks</th><th class="num">Impr.</th><th class="num">Pos.</th></tr></thead><tbody>
        <?php foreach ($topQueries as $r): ?>
          <tr><td class="bar-cell"><div class="bar" style="width:<?= round($r['clicks'] / $maxC * 100) ?>%"></div><span><?= e($r['query']) ?></span></td>
            <td class="num"><b><?= fmt_num($r['clicks']) ?></b></td><td class="num"><?= fmt_num($r['impressions']) ?></td><td class="num"><?= fmt_num($r['position'], 1) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-h"><h3>Top landing pages</h3><a href="<?= e(url_for('keywords', ['site' => $sid, 'tab' => 'pages'])) ?>">View all →</a></div>
    <div class="card-b flush table-wrap">
      <?php if (!$topPages): ?><div class="empty">No page data yet.</div><?php else: ?>
      <table class="t"><thead><tr><th>Page</th><th class="num">Clicks</th><th class="num">Impr.</th><th class="num">Pos.</th></tr></thead><tbody>
        <?php foreach ($topPages as $r): ?>
          <tr><td class="url"><a href="<?= e($r['page']) ?>" target="_blank" rel="noopener"><?= e(short_url($r['page'])) ?></a></td>
            <td class="num"><b><?= fmt_num($r['clicks']) ?></b></td><td class="num"><?= fmt_num($r['impressions']) ?></td><td class="num"><?= fmt_num($r['position'], 1) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </div>
  </div>
</div>

<div class="grid cols-2">
  <div class="card">
    <div class="card-h"><div><h3>Latest site changes</h3><div class="sub">From the daily crawl</div></div><a href="<?= e(url_for('changes', ['site' => $sid])) ?>">Full report →</a></div>
    <div class="card-b flush">
      <?php if (!$recent): ?><div class="empty"><b>No changes detected yet</b>The first crawl stores a baseline; changes appear from the next run.</div><?php else: ?>
      <ul class="feed">
        <?php foreach ($recent as $c): ?>
          <li><span class="dot dot-<?= e($c['severity']) ?>"></span>
            <div style="min-width:0;flex:1">
              <div class="what"><?= e(change_label($c['change_type'])) ?> <span class="badge b-<?= e($c['severity']) ?>"><?= e($c['severity']) ?></span></div>
              <div class="where"><?= e(short_url($c['url'])) ?> · <?= e(time_ago($c['detected_at'])) ?></div>
              <?php if (!in_array($c['change_type'], ['url_added', 'url_removed'], true)): ?>
                <div style="margin-top:4px;font-size:13px"><span class="old-val"><?= e(mb_strimwidth((string)$c['old_value'], 0, 90, '…')) ?: '(empty)' ?></span> → <span class="new-val"><?= e(mb_strimwidth((string)$c['new_value'], 0, 90, '…')) ?: '(empty)' ?></span></div>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul><?php endif; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>Crawl health</h3><div class="sub">Last 7 days</div></div><?= icon('crawls') ?></div>
    <div class="card-b">
      <div class="stat-mini" style="margin-bottom:14px">
        <div><b style="color:var(--rose)"><?= $sev['critical'] ?></b><span>Critical</span></div>
        <div><b style="color:var(--amber)"><?= $sev['warning'] ?></b><span>Warnings</span></div>
        <div><b style="color:var(--sky)"><?= $sev['info'] ?></b><span>Info</span></div>
      </div>
      <?php if ($lastCrawl): ?>
        <p style="margin:0 0 6px"><b>Last crawl:</b> <?= e(date('j M Y, H:i', strtotime($lastCrawl['started_at']))) ?>
          <span class="badge b-<?= $lastCrawl['status'] === 'ok' ? 'ok' : ($lastCrawl['status'] === 'running' ? 'info' : 'warning') ?>"><?= e($lastCrawl['status']) ?></span></p>
        <p class="muted" style="margin:0"><?= fmt_num($lastCrawl['urls_total']) ?> URLs in sitemap · <?= (int)$lastCrawl['pages_checked'] ?> key pages checked · <?= (int)$lastCrawl['changes_count'] ?> changes</p>
      <?php else: ?>
        <p class="muted" style="margin:0">No crawl has run yet.</p>
      <?php endif; ?>
      <?php if (is_admin()): ?>
        <form method="post" action="<?= e(url_for('run')) ?>" style="margin-top:14px">
          <?= csrf_field() ?><input type="hidden" name="site_id" value="<?= $sid ?>"><input type="hidden" name="what" value="crawl">
          <button class="btn btn-light btn-sm" type="submit"><?= icon('refresh') ?> Run crawl now</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
window.DASH = <?= json_encode(['series' => $series, 'channels' => $channels, 'color' => $site['color']], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="assets/js/chart.umd.min.js"></script>
<?php layout_end();
