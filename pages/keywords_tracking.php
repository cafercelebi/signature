<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }
// Included from pages/keywords.php for the "Target keywords" and "Competitors" tabs ($site, $sid, $tab, $tabs, $sites).

$editLink = is_admin() ? ' <a href="' . e(url_for('site_edit', ['id' => $sid])) . '">Edit website</a> to add them.' : ' Ask an administrator to add them.';

if ($tab === 'targets') {
    $st = db()->prepare('SELECT keyword, d, position, clicks, impressions FROM keyword_ranks WHERE site_id = ? AND d > (CURDATE() - INTERVAL 40 DAY) ORDER BY d');
    $st->execute([$sid]);
    $hist = [];
    foreach ($st as $r) $hist[$r['keyword']][$r['d']] = $r;
    // position on the latest day at or before $days ago
    $at = function (array $h, int $days) {
        $limit = date('Y-m-d', strtotime("-$days days"));
        $pick = null;
        foreach ($h as $d => $r) if ($d <= $limit) $pick = $r;
        return $pick;
    };
    $rows = [];
    foreach (Sync::keywordList($site) as $kw) {
        $h = $hist[$kw] ?? [];
        $rows[] = ['kw' => $kw, 'now' => $h ? end($h) : null, 'w' => $at($h, 7), 'm' => $at($h, 30)];
    }
} else {
    $own = db()->prepare('SELECT * FROM seo_snapshots WHERE site_id = ? ORDER BY d DESC LIMIT 1');
    $own->execute([$sid]);
    $own = $own->fetch();
    $st = db()->prepare('SELECT c.* FROM competitor_snapshots c JOIN (SELECT domain, MAX(d) md FROM competitor_snapshots WHERE site_id = ? GROUP BY domain) m
        ON m.domain = c.domain AND m.md = c.d WHERE c.site_id = ? ORDER BY c.organic_traffic_est DESC');
    $st->execute([$sid, $sid]);
    $comp = $st->fetchAll();
}

// lower position is better, so a drop in the number is an improvement
$move = function ($now, $then): string {
    if (!$now || !$then || $now['position'] === null || $then['position'] === null) return '<span class="muted">–</span>';
    $diff = (float)$then['position'] - (float)$now['position'];
    if (abs($diff) < 0.5) return '<span class="muted">0</span>';
    return '<span style="color:' . ($diff > 0 ? '#047857' : '#be123c') . '">' . ($diff > 0 ? '▲ ' : '▼ ') . number_format(abs($diff), 1) . '</span>';
};

layout_start('Keywords & Pages', 'keywords', $sites, $site);
?>
<div class="toolbar"><?php $tabs(); ?></div>
<div class="card">
<?php if ($tab === 'targets'): ?>
  <div class="card-h"><div><h3>Target keywords</h3><div class="sub">Google position (7-day average, Search Console) · ▲ = moved up</div></div></div>
  <div class="table-wrap">
  <?php if (!$rows): ?><div class="empty"><b>No target keywords yet</b><?= $editLink ?></div><?php else: ?>
  <table class="t">
    <thead><tr><th>Keyword</th><th class="num">Position</th><th class="num">7 days</th><th class="num">30 days</th><th class="num">Clicks (7d)</th><th class="num">Impressions (7d)</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $p = $r['now']['position'] ?? null; ?>
      <tr>
        <td><?= e($r['kw']) ?></td>
        <td class="num"><?php if (!$r['now']): ?><span class="muted">waiting for sync</span><?php elseif ($p === null): ?><span class="badge b-muted">not ranking</span><?php else: $p = (float)$p; ?>
          <span class="badge <?= $p <= 3 ? 'b-ok' : ($p <= 10 ? 'b-info' : ($p <= 20 ? 'b-warning' : 'b-muted')) ?>"><?= number_format($p, 1) ?></span><?php endif; ?></td>
        <td class="num"><?= $move($r['now'], $r['w']) ?></td>
        <td class="num"><?= $move($r['now'], $r['m']) ?></td>
        <td class="num"><?= fmt_num($r['now']['clicks'] ?? null) ?></td>
        <td class="num"><?= fmt_num($r['now']['impressions'] ?? null) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  </div>
<?php else: ?>
  <div class="card-h"><div><h3>Competitors</h3><div class="sub">DataForSEO · updated weekly</div></div></div>
  <div class="table-wrap">
  <?php if (!$comp): ?><div class="empty"><b>No competitor data yet</b>Add competitor domains to the website and run a sync (needs DataForSEO).<?= trim((string)($site['competitors'] ?? '')) === '' ? $editLink : '' ?></div><?php else: ?>
  <table class="t">
    <thead><tr><th>Domain</th><th class="num">Ranking keywords</th><th class="num">Top-10 keywords</th><th class="num">Est. organic visits/mo</th><th class="num">Domain rank</th><th class="num">Backlinks</th><th>Updated</th></tr></thead>
    <tbody>
    <?php if ($own): ?>
      <tr style="background:#f5f3ff"><td><b><?= e(DataForSeoApi::domainOf($site['base_url'])) ?> (you)</b></td>
        <td class="num"><b><?= fmt_num($own['organic_keywords']) ?></b></td><td class="num"><b><?= fmt_num($own['top10']) ?></b></td>
        <td class="num"><b><?= fmt_num($own['organic_traffic_est']) ?></b></td><td class="num"><b><?= fmt_num($own['domain_rank']) ?></b></td>
        <td class="num"><b><?= fmt_num($own['backlinks']) ?></b></td><td class="muted"><?= e(date('j M', strtotime($own['d']))) ?></td></tr>
    <?php endif; ?>
    <?php foreach ($comp as $c): ?>
      <tr><td><?= e($c['domain']) ?></td>
        <td class="num"><?= fmt_num($c['organic_keywords']) ?></td><td class="num"><?= fmt_num($c['top10']) ?></td>
        <td class="num"><?= fmt_num($c['organic_traffic_est']) ?></td><td class="num"><?= fmt_num($c['domain_rank']) ?></td>
        <td class="num"><?= fmt_num($c['backlinks']) ?></td><td class="muted"><?= e(date('j M', strtotime($c['d']))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  </div>
<?php endif; ?>
</div>
<?php layout_end();
