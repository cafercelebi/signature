<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Pulls Search Console, GA4 and SEO metrics into the local database.
 * Source is chosen in Settings: "google" (service account) or "none".
 */
class Sync
{
    public static function source(): string
    {
        return (string)setting('data_source', 'none');
    }

    /** Runs a full sync for one site. Returns list of [ok(bool), message]. */
    public static function site(array $site, int $days = 180): array
    {
        @set_time_limit(600);
        $log = [];
        $to = date('Y-m-d', strtotime('-1 day'));
        $from = date('Y-m-d', strtotime("-$days days"));
        $from28 = date('Y-m-d', strtotime('-28 days'));
        $src = self::source();

        if ($src === 'google') {
            if ($site['gsc_property'] !== '') {
                $log[] = self::wrap('Search Console', fn() => self::gsc($site, $from, $to, $from28));
                $log[] = self::wrap('Page trends', fn() => self::pageTrends($site, $to));
                $log[] = self::wrap('Question searches', fn() => self::questions($site, $from, $to));
                $log[] = self::wrap('Search opportunities', fn() => self::queryPages($site, $to));
                $log[] = self::wrap('Work log pages', fn() => self::workPages($site, $to));
                if (trim((string)($site['target_keywords'] ?? '')) !== '') {
                    $log[] = self::wrap('Target keywords', fn() => self::targetKeywords($site, $to));
                }
            } else {
                $log[] = [true, 'Search Console: skipped (no property set for this site)'];
            }
            if ($site['ga4_property'] !== '') {
                $log[] = self::wrap('GA4', fn() => self::ga4($site, $from, $to, $from28));
                // separate step: a missing key-event metric must not break the traffic sync
                $log[] = self::wrap('Conversions', fn() => self::conversions($site, $from, $to));
                $log[] = self::wrap('Google Ads', fn() => self::ads($site, $from, $to));
                $log[] = self::wrap('AI traffic', fn() => self::aiTraffic($site, $from, $to));
            } else {
                $log[] = [true, 'GA4: skipped (no property set for this site)'];
            }
        } else {
            $log[] = [false, 'No data source configured. Go to Settings and add the Google service account.'];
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

    private static function gsc(array $site, string $from, string $to, string $from28): string
    {
        $prop = $site['gsc_property'];
        $g = self::google();
        $daily = $g->gscQuery($prop, $from, $to, ['date'], 1000);
        $queries = $g->gscQuery($prop, $from28, $to, ['query'], 250);
        $pages = $g->gscQuery($prop, $from28, $to, ['page'], 250);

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

    private static function ga4(array $site, string $from, string $to, string $from28): string
    {
        $prop = $site['ga4_property'];
        $byDate = [];
        $channels = [];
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

        $pdo = db();
        $st = $pdo->prepare('INSERT INTO metrics_daily (site_id, d, ga_sessions, ga_organic, ga_paid, ga_users) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE ga_sessions=VALUES(ga_sessions), ga_organic=VALUES(ga_organic), ga_paid=VALUES(ga_paid), ga_users=VALUES(ga_users)');
        foreach ($byDate as $d => $v) {
            $st->execute([$site['id'], $d, $v['sessions'] ?? 0, $v['organic'] ?? 0, $v['paid'] ?? 0, $v['users'] ?? null]);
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
        if (self::isPaid($channel)) {
            $byDate[$d]['paid'] = ($byDate[$d]['paid'] ?? 0) + $sessions;
        }
    }

    /** GA4 default channel groups that come from ads (Google Ads search, PMax, shopping, video, display, paid social). */
    public static function isPaid(string $channel): bool
    {
        return (bool)preg_match('/^(paid |cross-network$|display$)/i', $channel);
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
        return $msg . self::competitors($site, $api, $loc ?: 2036) . self::backlinks($site, $api) . self::aiOverviews($site, $api, $loc ?: 2036);
    }

    /** Weekly: does Google show an AI Overview for each target keyword, and does it cite this site (DataForSEO SERP). */
    private static function aiOverviews(array $site, DataForSeoApi $api, int $loc): string
    {
        // shortcut: first 20 target keywords only (one paid SERP call each, run one by one); raise if the list grows.
        $kws = array_slice(self::keywordList($site), 0, 20);
        if (!$kws) return '';
        $last = (string)setting('ai_overviews_checked_' . $site['id']);
        if ($last !== '' && $last > date('Y-m-d H:i:s', strtotime('-7 days'))) return '; AI overviews: up to date';
        $domain = DataForSeoApi::domainOf($site['base_url']);
        $ins = db()->prepare('REPLACE INTO ai_overviews (site_id, keyword, d, has_overview, cited, cited_url, organic_pos) VALUES (?,?,?,?,?,?,?)');
        $shown = $cited = 0;
        foreach ($kws as $kw) {
            try {
                $r = $api->aiOverview($kw, $domain, $loc);
            } catch (Throwable $ex) {
                return '; AI overviews failed: ' . $ex->getMessage();
            }
            $shown += $r['has'] ? 1 : 0;
            $cited += $r['cited'] ? 1 : 0;
            $ins->execute([$site['id'], $kw, date('Y-m-d'), $r['has'] ? 1 : 0, $r['cited'] ? 1 : 0, mb_substr($r['url'], 0, 500), $r['pos']]);
        }
        set_setting('ai_overviews_checked_' . $site['id'], date('Y-m-d H:i:s'));
        return sprintf('; AI overviews: %d of %d keywords, cited in %d', $shown, count($kws), $cited);
    }

    /** AI assistants as they appear in GA4 "session source" (label => pattern). */
    public const AI_SOURCES = [
        'ChatGPT' => '/chatgpt|openai/i',
        'Perplexity' => '/perplexity/i',
        'Gemini' => '/gemini|bard\./i',
        'Copilot' => '/copilot/i',
        'Claude' => '/claude|anthropic/i',
        'Other AI' => '/you\.com|poe\.com|deepseek|meta\.ai|mistral|grok/i',
    ];

    public static function aiSource(string $source): ?string
    {
        foreach (self::AI_SOURCES as $label => $re) {
            if (preg_match($re, $source)) return $label;
        }
        return null;
    }

    /** Sessions and key events from AI assistants, per day, assistant and landing page (GA4). */
    private static function aiTraffic(array $site, string $from, string $to): string
    {
        $filter = ['filter' => ['fieldName' => 'sessionSource', 'stringFilter' => ['matchType' => 'FULL_REGEXP', 'caseSensitive' => false,
            'value' => '.*(chatgpt|openai|perplexity|gemini|bard\.|copilot|claude|anthropic|you\.com|poe\.com|deepseek|meta\.ai|mistral|grok).*']]];
        $rows = self::google()->ga4Report($site['ga4_property'], $from, $to, ['date', 'sessionSource', 'landingPage'], ['sessions', 'keyEvents'], 100000, $filter);
        $agg = [];
        foreach ($rows as $r) {
            $label = self::aiSource($r['sessionSource']);
            if ($label === null) continue;
            $d = substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2);
            $k = "$d|$label|" . mb_substr($r['landingPage'], 0, 500);
            $agg[$k]['s'] = ($agg[$k]['s'] ?? 0) + (int)$r['sessions'];
            $agg[$k]['e'] = ($agg[$k]['e'] ?? 0) + (int)$r['keyEvents'];
        }
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM ai_traffic WHERE site_id = ? AND d >= ?')->execute([$site['id'], $from]);
        $ins = $pdo->prepare('INSERT INTO ai_traffic (site_id, d, source, page, sessions, key_events) VALUES (?,?,?,?,?,?)');
        foreach ($agg as $k => $v) {
            [$d, $label, $page] = explode('|', $k, 3);
            $ins->execute([$site['id'], $d, $label, $page, $v['s'], $v['e']]);
        }
        $pdo->commit();
        return array_sum(array_column($agg, 's')) . ' sessions from AI assistants';
    }

    /** Google searches phrased as questions (how / what / best / cost / near me ...), the queries AI answers compete for. */
    public const QUESTION_RE = '^(how|what|which|who|where|when|why|can|do|does|is|are|should|will)\s|\b(best|cost|costs|price|prices|how much|near me|vs)\b';

    public static function questionType(string $q): string
    {
        $q = mb_strtolower($q);
        if (preg_match('/\b(cost|costs|price|prices|how much)\b/', $q)) return 'Cost / price';
        if (preg_match('/\bnear me\b|^where\s/', $q)) return 'Where / near me';
        if (preg_match('/\bbest\b|\bvs\b|^which\s/', $q)) return 'Best / compare';
        if (preg_match('/^how\s/', $q)) return 'How';
        if (preg_match('/^what\s/', $q)) return 'What';
        return 'Other questions';
    }

    private static function questions(array $site, string $from, string $to): string
    {
        // shortcut: 25,000 rows (Search Console max per call); enough for these sites, page through startRow if it ever fills up.
        $rows = self::google()->gscQuery($site['gsc_property'], $from, $to, ['date', 'query', 'page'], 25000,
            [['dimension' => 'query', 'operator' => 'includingRegex', 'expression' => self::QUESTION_RE]]);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM question_queries WHERE site_id = ? AND d >= ?')->execute([$site['id'], $from]);
        $ins = $pdo->prepare('INSERT INTO question_queries (site_id, d, query, page, clicks, impressions, position) VALUES (?,?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $ins->execute([$site['id'], $r['date'], mb_substr($r['query'], 0, 255), mb_substr($r['page'], 0, 500), $r['clicks'], $r['impressions'], round($r['position'], 2)]);
        }
        $pdo->commit();
        return count(array_unique(array_column($rows, 'query'))) . ' question queries';
    }

    /** Weekly list of new and lost backlinks (DataForSEO). */
    private static function backlinks(array $site, DataForSeoApi $api): string
    {
        // kept in settings, not the table: a week with no new/lost links leaves the table empty
        $last = (string)setting('backlinks_checked_' . $site['id']);
        if ($last !== '' && $last > date('Y-m-d H:i:s', strtotime('-7 days'))) return '; backlinks: up to date';
        try {
            $ch = $api->backlinkChanges(DataForSeoApi::domainOf($site['base_url']));
        } catch (Throwable $ex) {
            return '; backlinks failed: ' . $ex->getMessage(); // keep the keyword snapshot that was already saved
        }
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM backlink_changes WHERE site_id = ?')->execute([$site['id']]);
        $ins = $pdo->prepare('INSERT INTO backlink_changes (site_id, status, url_from, url_to, domain_from, anchor, dofollow, domain_rank, seen, fetched_at)
            VALUES (?,?,?,?,?,?,?,?,?,NOW())');
        foreach (['new' => 'first_seen', 'lost' => 'last_seen'] as $status => $dateField) {
            foreach ($ch[$status] as $b) {
                $ins->execute([$site['id'], $status, (string)($b['url_from'] ?? ''), (string)($b['url_to'] ?? ''), (string)($b['domain_from'] ?? ''),
                    mb_substr((string)($b['anchor'] ?? ''), 0, 500), empty($b['dofollow']) ? 0 : 1, $b['domain_from_rank'] ?? null,
                    !empty($b[$dateField]) ? substr($b[$dateField], 0, 10) : null]);
            }
        }
        $pdo->commit();
        set_setting('backlinks_checked_' . $site['id'], date('Y-m-d H:i:s'));
        return sprintf('; backlinks: %d new, %d lost', count($ch['new']), count($ch['lost']));
    }

    /** Clicks per page: last 28 days vs the 28 days before, to find declining pages. */
    private static function pageTrends(array $site, string $to): string
    {
        $g = self::google();
        $to = self::gscEnd($site, $to);
        $from28 = date('Y-m-d', strtotime("$to -27 days"));
        $prevTo = date('Y-m-d', strtotime("$from28 -1 day"));
        $prevFrom = date('Y-m-d', strtotime("$prevTo -27 days"));
        $rows = [];
        foreach ([['cur', $from28, $to], ['prev', $prevFrom, $prevTo]] as [$k, $a, $b]) {
            foreach ($g->gscQuery($site['gsc_property'], $a, $b, ['page'], 1000) as $r) {
                $rows[$r['page']][$k] = $r;
            }
        }
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM page_trends WHERE site_id = ?')->execute([$site['id']]);
        $ins = $pdo->prepare('INSERT INTO page_trends (site_id, page, clicks_cur, clicks_prev, impr_cur, impr_prev, pos_cur, pos_prev, updated_at) VALUES (?,?,?,?,?,?,?,?,NOW())');
        foreach ($rows as $page => $p) {
            $ins->execute([$site['id'], mb_substr($page, 0, 700), $p['cur']['clicks'] ?? 0, $p['prev']['clicks'] ?? 0,
                $p['cur']['impressions'] ?? 0, $p['prev']['impressions'] ?? 0,
                isset($p['cur']) ? round($p['cur']['position'], 2) : null, isset($p['prev']) ? round($p['prev']['position'], 2) : null]);
        }
        $pdo->commit();
        set_setting('page_trends_range_' . $site['id'], "$prevFrom|$prevTo|$from28|$to");
        return count($rows) . " pages compared ($from28 – $to vs $prevFrom – $prevTo)";
    }

    /** Last full Search Console day: GSC lags 2-3 days and its newest day is partial; empty days would look like drops. */
    private static function gscEnd(array $site, string $to): string
    {
        $st = db()->prepare('SELECT MAX(d) FROM metrics_daily WHERE site_id = ? AND gsc_clicks IS NOT NULL');
        $st->execute([$site['id']]);
        $last = $st->fetchColumn();
        return $last ? min($to, date('Y-m-d', strtotime("$last -1 day"))) : $to;
    }

    /** Query + page pairs of the last 28 full days: source for quick wins, low-CTR pages and competing pages. */
    private static function queryPages(array $site, string $to): string
    {
        $to = self::gscEnd($site, $to);
        // shortcut: 25,000 rows (Search Console max per call); plenty for these sites, page with startRow if it fills up.
        $rows = self::google()->gscQuery($site['gsc_property'], date('Y-m-d', strtotime("$to -27 days")), $to, ['query', 'page'], 25000);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM query_pages WHERE site_id = ?')->execute([$site['id']]);
        $ins = $pdo->prepare('INSERT INTO query_pages (site_id, query, page, clicks, impressions, position) VALUES (?,?,?,?,?,?)');
        foreach ($rows as $r) {
            $ins->execute([$site['id'], mb_substr($r['query'], 0, 255), mb_substr($r['page'], 0, 500), $r['clicks'], $r['impressions'], round($r['position'], 2)]);
        }
        $pdo->commit();
        return count($rows) . ' search/page pairs';
    }

    /** Daily Search Console numbers for each page named in the Work Log, to measure before/after impact. */
    private static function workPages(array $site, string $to): string
    {
        $st = db()->prepare("SELECT DISTINCT page FROM work_log WHERE site_id = ? AND page <> '' AND work_date >= (CURDATE() - INTERVAL 180 DAY)");
        $st->execute([$site['id']]);
        $pages = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$pages) return 'no pages in the Work Log';
        $from = date('Y-m-d', strtotime("$to -210 days")); // 28 days before the oldest entry
        $pdo = db();
        $ins = $pdo->prepare('INSERT INTO page_daily (site_id, page, d, clicks, impressions, position) VALUES (?,?,?,?,?,?)');
        foreach ($pages as $page) {
            $url = rtrim($site['base_url'], '/') . '/' . ltrim($page, '/');
            $rows = self::google()->gscQuery($site['gsc_property'], $from, $to, ['date'], 1000,
                [['dimension' => 'page', 'operator' => 'equals', 'expression' => $url]]);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM page_daily WHERE site_id = ? AND page = ?')->execute([$site['id'], $page]);
            foreach ($rows as $r) $ins->execute([$site['id'], $page, $r['date'], $r['clicks'], $r['impressions'], round($r['position'], 2)]);
            $pdo->commit();
        }
        return count($pages) . ' page(s) measured';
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
    private static function targetKeywords(array $site, string $to): string
    {
        $from7 = date('Y-m-d', strtotime("$to -6 days"));
        $rows = self::google()->gscQuery($site['gsc_property'], $from7, $to, ['query'], 5000);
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

    /** GA4 key events (formerly "conversions") per day, split into organic search and ads. */
    private static function conversions(array $site, string $from, string $to): string
    {
        $byDate = [];
        foreach (self::google()->ga4Report($site['ga4_property'], $from, $to, ['date', 'sessionDefaultChannelGroup'], ['keyEvents']) as $r) {
            $d = substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2);
            $n = (int)$r['keyEvents'];
            $byDate[$d] = $byDate[$d] ?? ['all' => 0, 'organic' => 0, 'paid' => 0];
            $byDate[$d]['all'] += $n;
            if (strcasecmp($r['sessionDefaultChannelGroup'], 'Organic Search') === 0) $byDate[$d]['organic'] += $n;
            if (self::isPaid($r['sessionDefaultChannelGroup'])) $byDate[$d]['paid'] += $n;
        }
        $st = db()->prepare('INSERT INTO metrics_daily (site_id, d, ga_conversions, conv_organic, conv_paid) VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE ga_conversions = VALUES(ga_conversions), conv_organic = VALUES(conv_organic), conv_paid = VALUES(conv_paid)');
        foreach ($byDate as $d => $c) $st->execute([$site['id'], $d, $c['all'], $c['organic'], $c['paid']]);
        return array_sum(array_column($byDate, 'all')) . ' key events in ' . count($byDate) . ' days';
    }

    /** Google Ads clicks and cost, read through GA4 (needs Google Ads linked to the GA4 property). */
    private static function ads(array $site, string $from, string $to): string
    {
        // GA4 only returns advertiser* metrics together with a campaign dimension,
        // so ask per date + campaign and sum the campaigns back into one row per day.
        $rows = self::google()->ga4Report($site['ga4_property'], $from, $to,
            ['date', 'sessionCampaignName'], ['advertiserAdClicks', 'advertiserAdCost'], 100000);
        $byDate = [];
        foreach ($rows as $r) {
            $d = substr($r['date'], 0, 4) . '-' . substr($r['date'], 4, 2) . '-' . substr($r['date'], 6, 2);
            $byDate[$d]['clicks'] = ($byDate[$d]['clicks'] ?? 0) + (int)$r['advertiserAdClicks'];
            $byDate[$d]['cost'] = ($byDate[$d]['cost'] ?? 0) + (float)$r['advertiserAdCost'];
        }
        $st = db()->prepare('INSERT INTO metrics_daily (site_id, d, ads_clicks, ads_cost) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE ads_clicks = VALUES(ads_clicks), ads_cost = VALUES(ads_cost)');
        foreach ($byDate as $d => $v) {
            $st->execute([$site['id'], $d, $v['clicks'], round($v['cost'], 2)]);
        }
        $clicks = array_sum(array_column($byDate, 'clicks'));
        return $byDate ? "$clicks ad clicks, $" . number_format(array_sum(array_column($byDate, 'cost')), 2) . ' spend'
            : 'no Google Ads data (link Google Ads to GA4: Admin → Product links)';
    }
}
