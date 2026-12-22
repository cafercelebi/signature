<?php
// Run: php -d zend.assertions=1 tests/insights_test.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
ini_set('assert.exception', '1');
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/lib/Insights.php';

$row = fn($q, $p, $c, $i, $pos) => ['query' => $q, 'page' => "https://x.au$p", 'clicks' => $c, 'impressions' => $i, 'position' => $pos];
$rows = [
    $row('limo hire', '/limo/', 2, 300, 12.0),       // quick win
    $row('limo hire', '/weddings/', 0, 60, 18.0),     // second page, 17% share -> competing
    $row('wedding car', '/weddings/', 30, 200, 3.0),  // fine
    $row('airport transfer', '/airport/', 1, 400, 4.0), // low CTR: 0.25% vs 7% usual
    $row('tiny', '/tiny/', 0, 5, 15.0),               // too small
];

$qw = Insights::quickWins($rows);
assert(count($qw) === 1 && $qw[0]['query'] === 'limo hire' && $qw[0]['page'] === 'https://x.au/limo/');
assert(abs($qw[0]['position'] - 13.0) < 0.01);              // (12*300 + 18*60) / 360
assert($qw[0]['gain'] === (int)round(360 * 0.10 - 2));      // clicks at position 3 minus today

$lc = Insights::lowCtr($rows);
assert(count($lc) === 1 && $lc[0]['page'] === 'https://x.au/airport/' && $lc[0]['missed'] === 27);

$cp = Insights::competing($rows);
assert(count($cp) === 1 && $cp[0]['query'] === 'limo hire' && count($cp[0]['pages']) === 2);
assert($cp[0]['pages'][0]['page'] === 'https://x.au/limo/');  // biggest share first

assert(Insights::expectedCtr(0.4) === 0.28 && Insights::expectedCtr(15) === 0.02);

// impact: 2 clicks/day before, 5/day after; work day itself is ignored
$daily = [];
for ($t = strtotime('2026-10-01'); $t <= strtotime('2026-11-30'); $t += 86400) {
    $d = date('Y-m-d', $t);
    $daily[$d] = ['clicks' => $d < '2026-11-01' ? 2 : ($d === '2026-11-01' ? 99 : 5), 'impressions' => 10, 'position' => 5];
}
$im = Insights::impact($daily, '2026-11-01', '2026-11-20');
assert($im['days_after'] === 19 && $im['before']['clicks'] == 2 && $im['after']['clicks'] == 5 && $im['after']['position'] == 5);
assert(Insights::impact($daily, '2026-11-15', '2026-11-20') === null); // under 7 days measured

// drop check: Mondays 100, 110, 90, 100 then 40 -> alert; 80 -> no alert
$s = ['2026-11-02' => 100, '2026-11-09' => 110, '2026-11-16' => 90, '2026-11-23' => 100, '2026-11-30' => 40];
assert(Insights::dropCheck($s, '2026-11-30') === ['2026-11-30', 40.0, 100.0]);
$s['2026-11-30'] = 80;
assert(Insights::dropCheck($s, '2026-11-30') === null);
assert(Insights::dropCheck(['2026-11-23' => 5, '2026-11-30' => 0, '2026-11-16' => 5], '2026-11-30') === null); // too little traffic
echo "insights ok\n";
