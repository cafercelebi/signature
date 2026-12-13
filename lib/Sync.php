<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Pulls Search Console, GA4 and SEO metrics into the local database.
 * Source is chosen in Settings: "google" (service account) or "windsor" (Windsor.ai API key).
 */
class Sync
{
    public static function source(): string
    {
        return (string)setting('data_source', 'none');
    }

    /** Runs a full sync for one site. Returns list of [ok(bool), message]. */
    public static function site(array $site, int $days = 90): array
    {
        @set_time_limit(600);
        $log = [];
        $to = date('Y-m-d', strtotime('-1 day'));
        $from = date('Y-m-d', strtotime("-$days days"));
        $from28 = date('Y-m-d', strtotime('-28 days'));
        $src = self::source();

        if ($src === 'google' || $src === 'windsor') {
            if ($site['gsc_property'] !== '') {
                $log[] = self::wrap('Search Console', fn() => self::gsc($site, $src, $from, $to, $from28));
                if (trim((string)($site['target_keywords'] ?? '')) !== '') {
                    $log[] = self::wrap('Target keywords', fn() => self::targetKeywords($site, $src, $to));
                }
            } else {
                $log[] = [true, 'Search Console: skipped (no property set for this site)'];
            }
            if ($site['ga4_property'] !== '') {
                $log[] = self::wrap('GA4', fn() => self::ga4($site, $src, $from, $to, $from28));
                // separate step: a missing key-event metric must not break the traffic sync
                $log[] = self::wrap('Conversions', fn() => self::conversions($site, $src, $from, $to));
            } else {
                $log[] = [true, 'GA4: skipped (no property set for this site)'];
            }
        } else {
            $log[] = [false, 'No data source configured. Go to Settings and add Google or Windsor.ai credentials.'];
        }

        if (setting('dataforseo_login') !== '' && setting('dataforseo_password') !== '') {
            $log[] = self::wrap('SEO overview', fn() => self::seo($site));
        }

        foreach ($log as [$ok, $msg]) {
            log_activity('sync', $site['name'] . ' – ' . $msg, $ok ? 'ok' : 'error', null);
        }
        set_setting('last_sync_' . $site['id'], date('Y-m-d H:i:s'));
        return $log;
    }

    private static function wrap(string $label, callable $fn): array
    {
        try {
            return [true, "$label: " . $fn()];
        } catch (Throwable $ex) {
            return [false, "$label failed: " . $ex->getMessage()];
        }
    }

    private static function google(): GoogleApi
    {
        return new GoogleApi((string)setting('google_sa_json'));
    }

    private static function windsor(): WindsorApi
    {
        return new WindsorApi((string)setting('windsor_api_key'));
    }

    /** Aggregate rows by key: sums clicks/impressions, impression-weighted position. */
    private static function aggregate(array $rows, string $key): array
    {
        $agg = [];
        foreach ($rows as $r) {
            $k = (string)($r[$key] ?? '');
            if ($k === '') continue;
            $c = (float)($r['clicks'] ?? 0);
            $i = (float)($r['impressions'] ?? 0);
            $p = (float)($r['position'] ?? 0);
            if (!isset($agg[$k])) $agg[$k] = ['clicks' => 0, 'impressions' => 0, 'pos_w' => 0.0, 'pos_n' => 0];
            $agg[$k]['clicks'] += $c;
            $agg[$k]['impressions'] += $i;
            $agg[$k]['pos_w'] += $p * max($i, 1);
            $agg[$k]['pos_n'] += max($i, 1);
        }
        $out = [];
        foreach ($agg as $k => $a) {
            $out[] = [
                $key => $k,
                'clicks' => (int)$a['clicks'],
                'impressions' => (int)$a['impressions'],
                'ctr' => $a['impressions'] > 0 ? $a['clicks'] / $a['impressions'] : 0,
                'position' => $a['pos_n'] > 0 ? $a['pos_w'] / $a['pos_n'] : 0,
            ];
        }
        return $out;
    }

    private static function gsc(array $site, string $src, string $from, string $to, string $from28): string
    {
        $prop = $site['gsc_property'];
        if ($src === 'google') {
            $g = self::google();
            $daily = $g->gscQuery($prop, $from, $to, ['date'], 1000);
            $queries = $g->gscQuery($prop, $from28, $to, ['query'], 250);
            $pages = $g->gscQuery($prop, $from28, $to, ['page'], 250);
        } else {
            $w = self::windsor();
            $daily = self::aggregate($w->fetch('searchconsole', $prop, $from, $to, ['date', 'clicks', 'impressions', 'ctr', 'position']), 'date');
            $queries = self::aggregate($w->fetch('searchconsole', $prop, $from28, $to, ['query', 'clicks', 'impressions', 'ctr', 'position']), 'query');
            $pages = self::aggregate($w->fetch('searchconsole', $prop, $from28, $to, ['page', 'clicks', 'impressions', 'ctr', 'position']), 'page');
        }

        $pdo = db();
        $st = $pdo->prepare('INSERT INTO metrics_daily (site_id, d, gsc_clicks, gsc_impressions, gsc_ctr, gsc_position)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE gsc_clicks=VALUES(gsc_clicks), gsc_impressions=VALUES(gsc_impressions),
            gsc_ctr=VALUES(gsc_ctr), gsc_position=VALUES(gsc_position)');
        foreach ($daily as $r) {
            $st->execute([$site['id'], $r['date'], $r['clicks'], $r['impressions'], round($r['ctr'], 4), round($r['position'], 2)]);
        }

        usort($queries, fn($a, $b) => [$b['clicks'], $b['impressions']] <=> [$a['clicks'], $a['impressions']]);
        usort($pages, fn($a, $b) => [$b['clicks'], $b['impressions']] <=> [$a['clicks'], $a['impressions']]);
        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM top_queries WHERE site_id = ?')->execute([$site['id']]);
        $pdo->prepare('DELETE FROM top_pages WHERE site_id = ?')->execute([$site['id']]);
        $iq = $pdo->prepare('INSERT INTO top_queries (site_id, query, clicks, impressions, ctr, position, updated_at) VALUES (?,?,?,?,?,?,?)');
        foreach (array_slice($queries, 0, 250) as $r) {
            $iq->execute([$site['id'], mb_substr($r['query'], 0, 500), $r['clicks'], $r['impressions'], round($r['ctr'], 4), round($r['position'], 2), $now]);
        }
        $ip = $pdo->prepare('INSERT INTO top_pages (site_id, page, clicks, impressions, ctr, position, updated_at) VALUES (?,?,?,?,?,?,?)');
        foreach (array_slice($pages, 0, 250) as $r) {
            $ip->execute([$site['id'], mb_substr($r['page'], 0, 1000), $r['clicks'], $r['impressions'], round($r['ctr'], 4), round($r['position'], 2), $now]);
        }
        $pdo->commit();
        return sprintf('%d days, %d queries, %d pages', count($daily), count($queries), count($pages));
    }

    private static function ga4(array $site, string $src, string $from, string $to, string $from28): string
    {
        $prop = $site['ga4_property'];
        $byDate = [];
        $channels = [];
        if ($src === 'google') {
            $g = self::google();
            $rows = $g->ga4Report($prop, $from, $to, ['date', 'sessionDefaultChannelGroup'], ['sessions']);
            foreach ($rows as $r) {
                $d = substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2);
                self::addGa($byDate, $d, $r['sessionDefaultChannelGroup'], (int)$r['sessions']);
            }
            foreach ($g->ga4Report($prop, $from, $to, ['date'], ['totalUsers']) as $r) {
                $d = substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2);
                $byDate[$d]['users'] = (int)$r['totalUsers'];
            }
            foreach ($g->ga4Report($prop, $from28, $to, ['sessionDefaultChannelGroup'], ['sessions']) as $r) {
                $channels[$r['sessionDefaultChannelGroup']] = (int)$r['sessions'];
            }
        } else {
            $w = self::windsor();
            $rows = $w->fetch('googleanalytics4', $prop, $from, $to, ['date', 'session_default_channel_group', 'sessions', 'totalusers']);
            foreach ($rows as $r) {
                $ch = (string)($r['session_default_channel_group'] ?? 'Unassigned');
                self::addGa($byDate, $r['date'], $ch, (int)($r['sessions'] ?? 0));
                $byDate[$r['date']]['users'] = ($byDate[$r['date']]['users'] ?? 0) + (int)($r['totalusers'] ?? 0);
                if ($r['date'] >= $from28) {
                    $channels[$ch] = ($channels[$ch] ?? 0) + (int)($r['sessions'] ?? 0);
                }
            }
        }

        $pdo = db();
        $st = $pdo->prepare('INSERT INTO metrics_daily (site_id, d, ga_sessions, ga_organic, ga_users) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE ga_sessions=VALUES(ga_sessions), ga_organic=VALUES(ga_organic), ga_users=VALUES(ga_users)');
        foreach ($byDate as $d => $v) {
            $st->execute([$site['id'], $d, $v['sessions'] ?? 0, $v['organic'] ?? 0, $v['users'] ?? null]);
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('DELETE FROM channels WHERE site_id = ?')->execute([$site['id']]);
        $ic = $pdo->prepare('INSERT INTO channels (site_id, channel, sessions, updated_at) VALUES (?,?,?,?)');
        foreach ($channels as $ch => $n) {
            $ic->execute([$site['id'], mb_substr($ch ?: 'Unassigned', 0, 80), $n, $now]);
        }
        return sprintf('%d days, %d channels', count($byDate), count($channels));
    }

    private static function addGa(array &$byDate, string $d, string $channel, int $sessions): void
    {
        $byDate[$d]['sessions'] = ($byDate[$d]['sessions'] ?? 0) + $sessions;
        if (strcasecmp($channel, 'Organic Search') === 0) {
            $byDate[$d]['organic'] = ($byDate[$d]['organic'] ?? 0) + $sessions;
        }
    }

    private static function seo(array $site): string
    {
        $api = new DataForSeoApi((string)setting('dataforseo_login'), (string)setting('dataforseo_password'));
        $loc = (int)setting('dataforseo_location', '2036');
        $o = $api->overview(DataForSeoApi::domainOf($site['base_url']), $loc ?: 2036);
        db()->prepare('INSERT INTO seo_snapshots (site_id, d, organic_keywords, organic_traffic_est, top3, top10, domain_rank, backlinks, ref_domains)
            VALUES (?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE organic_keywords=VALUES(organic_keywords), organic_traffic_est=VALUES(organic_traffic_est),
            top3=VALUES(top3), top10=VALUES(top10), domain_rank=VALUES(domain_rank), backlinks=VALUES(backlinks), ref_domains=VALUES(ref_domains)')
            ->execute([$site['id'], date('Y-m-d'), $o['organic_keywords'], $o['organic_traffic_est'], $o['top3'], $o['top10'],
                $o['domain_rank'], $o['backlinks'], $o['ref_domains']]);
        $msg = sprintf('%s keywords, rank %s', $o['organic_keywords'] ?? '–', $o['domain_rank'] ?? '–');
        return $msg . self::competitors($site, $api, $loc ?: 2036);
    }

    /** Weekly DataForSEO overview of each competitor domain (weekly to save API credit). */
    private static function competitors(array $site, DataForSeoApi $api, int $loc): string
    {
        $domains = array_slice(array_unique(array_filter(array_map(
            fn($l) => DataForSeoApi::domainOf(trim($l)), preg_split('/[\s,]+/', (string)($site['competitors'] ?? ''))))), 0, 5);
        if (!$domains) return '';
        $st = db()->prepare('SELECT MAX(d) FROM competitor_snapshots WHERE site_id = ?');
        $st->execute([$site['id']]);
        $last = $st->fetchColumn();
        if ($last && $last > date('Y-m-d', strtotime('-7 days'))) return '; competitors: up to date';
        $ins = db()->prepare('REPLACE INTO competitor_snapshots (site_id, domain, d, organic_keywords, organic_traffic_est, top10, domain_rank, backlinks) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($domains as $dom) {
            $o = $api->overview($dom, $loc);
            $ins->execute([$site['id'], $dom, date('Y-m-d'), $o['organic_keywords'], $o['organic_traffic_est'], $o['top10'], $o['domain_rank'], $o['backlinks']]);
        }
        return '; ' . count($domains) . ' competitor(s) updated';
    }

    /** Position of each target keyword over the last 7 days, stored daily to build a history. */
    private static function targetKeywords(array $site, string $src, string $to): string
    {
        $from7 = date('Y-m-d', strtotime("$to -6 days"));
        $rows = $src === 'google'
            ? self::google()->gscQuery($site['gsc_property'], $from7, $to, ['query'], 5000)
            : self::aggregate(self::windsor()->fetch('searchconsole', $site['gsc_property'], $from7, $to, ['query', 'clicks', 'impressions', 'ctr', 'position']), 'query');
        $byQuery = [];
        foreach ($rows as $r) $byQuery[mb_strtolower(trim($r['query']))] = $r;
        $ins = db()->prepare('REPLACE INTO keyword_ranks (site_id, keyword, d, position, clicks, impressions) VALUES (?,?,?,?,?,?)');
        $found = 0;
        foreach (self::keywordList($site) as $kw) {
            $r = $byQuery[$kw] ?? null;
            $found += $r ? 1 : 0;
            $ins->execute([$site['id'], $kw, $to, $r ? round($r['position'], 2) : null, $r['clicks'] ?? 0, $r['impressions'] ?? 0]);
        }
        return "$found of " . count(self::keywordList($site)) . ' ranking';
    }

    public static function keywordList(array $site): array
    {
        $kws = array_map(fn($l) => mb_strtolower(trim($l)), preg_split('/\R/', (string)($site['target_keywords'] ?? '')));
        return array_slice(array_values(array_unique(array_filter($kws, fn($k) => $k !== ''))), 0, 50);
    }

    /** GA4 key events (formerly "conversions") per day. */
    private static function conversions(array $site, string $src, string $from, string $to): string
    {
        $byDate = [];
        if ($src === 'google') {
            foreach (self::google()->ga4Report($site['ga4_property'], $from, $to, ['date'], ['keyEvents']) as $r) {
                $byDate[substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2)] = (int)$r['keyEvents'];
            }
        } else {
            foreach (self::windsor()->fetch('googleanalytics4', $site['ga4_property'], $from, $to, ['date', 'conversions']) as $r) {
                $byDate[$r['date']] = ($byDate[$r['date']] ?? 0) + (int)($r['conversions'] ?? 0);
            }
        }
        $st = db()->prepare('INSERT INTO metrics_daily (site_id, d, ga_conversions) VALUES (?,?,?) ON DUPLICATE KEY UPDATE ga_conversions = VALUES(ga_conversions)');
        foreach ($byDate as $d => $n) $st->execute([$site['id'], $d, $n]);
        return array_sum($byDate) . ' key events in ' . count($byDate) . ' days';
    }
}
