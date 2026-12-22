<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Turns stored Search Console / GA4 data into actions: quick wins, weak titles, competing pages,
 * work log impact, traffic-drop alerts, the monthly email and the weekly AI summary.
 */
class Insights
{
    /** Typical organic CTR by Google position; used to spot titles that get fewer clicks than they should. */
    public const EXPECTED_CTR = [1 => .28, 2 => .15, 3 => .10, 4 => .07, 5 => .055, 6 => .045, 7 => .035, 8 => .03, 9 => .025, 10 => .02];

    public static function expectedCtr(float $position): float
    {
        return self::EXPECTED_CTR[max(1, min(10, (int)round($position)))];
    }

    /** Query + page rows of the last 28 full days (stored by Sync). */
    public static function rows(int $siteId): array
    {
        $st = db()->prepare('SELECT query, page, clicks, impressions, position FROM query_pages WHERE site_id = ?');
        $st->execute([$siteId]);
        return $st->fetchAll();
    }

    /** Sums rows per $key (query or page); position is impression-weighted; 'parts' = impressions per other dimension. */
    public static function group(array $rows, string $key): array
    {
        $other = $key === 'query' ? 'page' : 'query';
        $out = [];
        foreach ($rows as $r) {
            $g = &$out[$r[$key]];
            $g['clicks'] = ($g['clicks'] ?? 0) + (int)$r['clicks'];
            $g['impressions'] = ($g['impressions'] ?? 0) + (int)$r['impressions'];
            $g['pw'] = ($g['pw'] ?? 0) + (float)$r['position'] * (int)$r['impressions'];
            $g['parts'][$r[$other]] = ($g['parts'][$r[$other]] ?? 0) + (int)$r['impressions'];
            $g['pos_by'][$r[$other]] = (float)$r['position'];
            unset($g);
        }
        foreach ($out as &$g) {
            $g['position'] = $g['impressions'] ? $g['pw'] / $g['impressions'] : 0.0;
            arsort($g['parts']);
        }
        unset($g);
        return $out;
    }

    /** Searches on positions 8-20 with real demand: a little work moves them onto page one / into the top 3. */
    public static function quickWins(array $rows, int $minImpr = 20): array
    {
        $out = [];
        foreach (self::group($rows, 'query') as $q => $g) {
            if ($g['position'] < 8 || $g['position'] > 20 || $g['impressions'] < $minImpr) continue;
            $out[] = ['query' => (string)$q, 'page' => (string)array_key_first($g['parts'])] + $g
                + ['gain' => max(0, (int)round($g['impressions'] * self::expectedCtr(3) - $g['clicks']))];
        }
        usort($out, fn($a, $b) => $b['gain'] <=> $a['gain']);
        return $out;
    }

    /** Pages on page one whose CTR is under half of what that position normally gets: rewrite title / description. */
    public static function lowCtr(array $rows, int $minImpr = 100): array
    {
        $out = [];
        foreach (self::group($rows, 'page') as $p => $g) {
            if ($g['impressions'] < $minImpr || $g['position'] > 10) continue;
            $exp = self::expectedCtr($g['position']);
            $ctr = $g['clicks'] / $g['impressions'];
            if ($ctr >= $exp / 2) continue;
            $out[] = ['page' => (string)$p, 'query' => (string)array_key_first($g['parts']), 'ctr' => $ctr, 'expected' => $exp] + $g
                + ['missed' => (int)round($g['impressions'] * $exp - $g['clicks'])];
        }
        usort($out, fn($a, $b) => $b['missed'] <=> $a['missed']);
        return $out;
    }

    /** Searches where two or more of the site's pages each get 10%+ of the impressions (keyword cannibalisation). */
    public static function competing(array $rows, int $minImpr = 20): array
    {
        $out = [];
        foreach (self::group($rows, 'query') as $q => $g) {
            if ($g['impressions'] < $minImpr) continue;
            $pages = array_filter($g['parts'], fn($n) => $n >= $g['impressions'] * 0.1);
            if (count($pages) < 2) continue;
            $list = [];
            foreach ($pages as $page => $n) $list[] = ['page' => (string)$page, 'share' => $n / $g['impressions'], 'position' => $g['pos_by'][$page]];
            $out[] = ['query' => (string)$q, 'pages' => $list] + $g;
        }
        usort($out, fn($a, $b) => $b['impressions'] <=> $a['impressions']);
        return $out;
    }

    /**
     * Before/after for one work entry: average per day in the 28 days before vs the days after (max 28).
     * $daily = [Y-m-d => ['clicks' =>, 'impressions' =>, 'position' =>]]. Null while fewer than 7 days are measured.
     */
    public static function impact(array $daily, string $workDate, string $lastDay): ?array
    {
        $from = date('Y-m-d', strtotime("$workDate -28 days"));
        $after = date('Y-m-d', strtotime("$workDate +28 days"));
        $end = min($after, $lastDay);
        $daysAfter = (int)((strtotime($end) - strtotime($workDate)) / 86400);
        if ($daysAfter < 7) return null;
        $sum = ['b' => ['c' => 0, 'i' => 0, 'pw' => 0], 'a' => ['c' => 0, 'i' => 0, 'pw' => 0]];
        foreach ($daily as $d => $v) {
            $k = $d >= $from && $d < $workDate ? 'b' : ($d > $workDate && $d <= $end ? 'a' : null);
            if (!$k) continue;
            $sum[$k]['c'] += (int)$v['clicks'];
            $sum[$k]['i'] += (int)$v['impressions'];
            $sum[$k]['pw'] += (float)$v['position'] * (int)$v['impressions'];
        }
        $per = fn($k, $days) => ['clicks' => $sum[$k]['c'] / $days, 'impressions' => $sum[$k]['i'] / $days,
            'position' => $sum[$k]['i'] ? $sum[$k]['pw'] / $sum[$k]['i'] : null];
        return ['days_after' => $daysAfter, 'before' => $per('b', 28), 'after' => $per('a', $daysAfter)];
    }

    /** Work log entries with a page, each with its before/after numbers and the whole site's change for comparison. */
    public static function workImpact(array $site): array
    {
        $sid = (int)$site['id'];
        $st = db()->prepare("SELECT w.*, u.username, u.full_name FROM work_log w LEFT JOIN users u ON u.id = w.user_id
            WHERE w.site_id = ? AND w.page <> '' AND w.work_date >= (CURDATE() - INTERVAL 180 DAY) ORDER BY w.work_date DESC, w.id DESC");
        $st->execute([$sid]);
        $entries = $st->fetchAll();
        $pd = db()->prepare('SELECT page, d, clicks, impressions, position FROM page_daily WHERE site_id = ?');
        $pd->execute([$sid]);
        $byPage = [];
        foreach ($pd as $r) $byPage[$r['page']][$r['d']] = $r;
        $ms = db()->prepare('SELECT d, gsc_clicks clicks, gsc_impressions impressions, gsc_position position FROM metrics_daily WHERE site_id = ? AND gsc_clicks IS NOT NULL');
        $ms->execute([$sid]);
        $siteDaily = [];
        foreach ($ms as $r) $siteDaily[$r['d']] = $r;
        $last = $siteDaily ? max(array_keys($siteDaily)) : date('Y-m-d');
        $last = date('Y-m-d', strtotime("$last -1 day")); // newest Search Console day is partial
        foreach ($entries as &$e) {
            $e['impact'] = isset($byPage[$e['page']]) ? self::impact($byPage[$e['page']], $e['work_date'], $last) : null;
            $e['site_impact'] = self::impact($siteDaily, $e['work_date'], $last);
            $e['has_data'] = isset($byPage[$e['page']]);
        }
        return $entries;
    }

    /**
     * Drop check on a daily series: the last day vs the same weekday in the 4 weeks before.
     * Returns [day, value, usual] when the day is 40%+ below usual (usual >= $min), else null.
     */
    public static function dropCheck(array $series, string $day, int $min = 20): ?array
    {
        if (!isset($series[$day])) return null;
        $prev = [];
        for ($w = 1; $w <= 4; $w++) {
            $d = date('Y-m-d', strtotime("$day -" . (7 * $w) . ' days'));
            if (isset($series[$d])) $prev[] = (float)$series[$d];
        }
        if (count($prev) < 2) return null;
        $usual = array_sum($prev) / count($prev);
        return $usual >= $min && $series[$day] < $usual * 0.6 ? [$day, (float)$series[$day], $usual] : null;
    }

    /** Traffic / Google click drops for the daily email. Each day is reported once. */
    public static function dropAlerts(array $site): array
    {
        $st = db()->prepare('SELECT d, ga_sessions, gsc_clicks FROM metrics_daily WHERE site_id = ? AND d >= (CURDATE() - INTERVAL 40 DAY)');
        $st->execute([$site['id']]);
        $ga = $gsc = [];
        foreach ($st as $r) {
            if ($r['ga_sessions'] !== null) $ga[$r['d']] = (int)$r['ga_sessions'];
            if ($r['gsc_clicks'] !== null) $gsc[$r['d']] = (int)$r['gsc_clicks'];
        }
        $alerts = [];
        $checks = [
            ['ga', 'Website visits (GA4)', $ga, $ga ? max(array_keys($ga)) : null],
            // newest Search Console day is partial, so check the one before
            ['gsc', 'Google clicks', $gsc, $gsc ? date('Y-m-d', strtotime(max(array_keys($gsc)) . ' -1 day')) : null],
        ];
        foreach ($checks as [$k, $label, $series, $day]) {
            if ($day === null || setting("drop_alert_{$k}_" . $site['id']) === $day) continue;
            if ($hit = self::dropCheck($series, $day)) {
                set_setting("drop_alert_{$k}_" . $site['id'], $day);
                $alerts[] = sprintf('%s dropped on %s: %d vs usual %d for that weekday (−%d%%)', $label, date('D j M', strtotime($day)),
                    $hit[1], round($hit[2]), round((1 - $hit[1] / $hit[2]) * 100));
            }
        }
        return $alerts;
    }

    /** Monthly email body: per site last month vs the month before, plus the work done. */
    public static function monthlyReport(array $sites, string $month): string
    {
        $start = "$month-01";
        $end = date('Y-m-t', strtotime($start));
        $pStart = date('Y-m-01', strtotime("$start -1 month"));
        $pEnd = date('Y-m-t', strtotime($pStart));
        $sum = db()->prepare('SELECT SUM(gsc_clicks) clicks, SUM(gsc_impressions) impr, SUM(ga_sessions) sessions, SUM(ga_organic) organic,
            SUM(ga_conversions) conv, SUM(ads_cost) ad_cost FROM metrics_daily WHERE site_id = ? AND d BETWEEN ? AND ?');
        $ai = db()->prepare('SELECT SUM(sessions) FROM ai_traffic WHERE site_id = ? AND d BETWEEN ? AND ?');
        $wl = db()->prepare('SELECT title, category, hours, page FROM work_log WHERE site_id = ? AND work_date BETWEEN ? AND ? ORDER BY work_date');
        $cell = function ($now, $before, bool $money = false): string {
            $v = $now === null ? '–' : ($money ? '$' . number_format((float)$now, 0) : number_format((float)$now));
            if ($now === null || !$before) return $v;
            $p = ((float)$now - (float)$before) / (float)$before * 100;
            return $v . ' <span style="color:' . ($p >= 0 ? '#047857' : '#be123c') . ';font-size:12px">' . ($p >= 0 ? '+' : '') . round($p) . '%</span>';
        };
        $html = '<div style="font-family:Arial,sans-serif;color:#0f172a;max-width:720px">'
            . '<div style="background:linear-gradient(120deg,#4f2bd9,#1fa2ff);color:#fff;padding:20px 24px;border-radius:12px">'
            . '<h2 style="margin:0">Monthly report – ' . e(date('F Y', strtotime($start))) . '</h2><p style="margin:6px 0 0">Compared with ' . e(date('F', strtotime($pStart))) . '</p></div>';
        foreach ($sites as $s) {
            $sum->execute([$s['id'], $start, $end]);
            $c = $sum->fetch();
            $sum->execute([$s['id'], $pStart, $pEnd]);
            $p = $sum->fetch();
            $ai->execute([$s['id'], $start, $end]);
            $aiNow = $ai->fetchColumn();
            $ai->execute([$s['id'], $pStart, $pEnd]);
            $aiPrev = $ai->fetchColumn();
            $wl->execute([$s['id'], $start, $end]);
            $work = $wl->fetchAll();
            $rows = [['Google clicks', $c['clicks'], $p['clicks']], ['Google impressions', $c['impr'], $p['impr']], ['Website visits', $c['sessions'], $p['sessions']],
                ['Organic visits', $c['organic'], $p['organic']], ['Conversions', $c['conv'], $p['conv']], ['Visits from AI assistants', $aiNow, $aiPrev]];
            $html .= '<h3 style="margin:24px 0 8px">' . e($s['name']) . '</h3><table cellpadding="7" style="border-collapse:collapse;width:100%;font-size:14px">';
            foreach ($rows as [$label, $now, $before]) {
                $html .= '<tr style="border-bottom:1px solid #e6e9f2"><td>' . e($label) . '</td><td style="text-align:right"><b>' . $cell($now, $before) . '</b></td></tr>';
            }
            if ((float)$c['ad_cost'] > 0) {
                $html .= '<tr style="border-bottom:1px solid #e6e9f2"><td>Google Ads spend</td><td style="text-align:right"><b>' . $cell($c['ad_cost'], $p['ad_cost'], true) . '</b></td></tr>';
            }
            $html .= '</table>';
            if ($work) {
                $hours = array_sum(array_map(fn($w) => (float)$w['hours'], $work));
                $html .= '<p style="margin:12px 0 4px"><b>Work done:</b> ' . count($work) . ' task' . (count($work) === 1 ? '' : 's') . ($hours ? ', ' . round($hours, 1) . ' hours' : '') . '</p><ul style="margin:0;padding-left:18px;font-size:13px">';
                foreach (array_slice($work, 0, 15) as $w) {
                    $html .= '<li>' . e($w['title'] ?: '(untitled)') . ' <span style="color:#94a3b8">· ' . e($w['category']) . ($w['page'] !== '' ? ' · ' . e($w['page']) : '') . '</span></li>';
                }
                $html .= (count($work) > 15 ? '<li>… and ' . (count($work) - 15) . ' more</li>' : '') . '</ul>';
            }
        }
        return $html . '<p style="color:#94a3b8;font-size:12px;margin-top:24px">Sent by Signature CRM.</p></div>';
    }

    /** Facts handed to Claude for the weekly summary (kept small: totals and short top lists). */
    public static function summaryFacts(array $site): array
    {
        $sid = (int)$site['id'];
        $last = db()->prepare('SELECT MAX(d) FROM metrics_daily WHERE site_id = ? AND gsc_clicks IS NOT NULL');
        $last->execute([$sid]);
        $end = date('Y-m-d', strtotime(($last->fetchColumn() ?: date('Y-m-d')) . ' -1 day'));
        $start = date('Y-m-d', strtotime("$end -27 days"));
        $pEnd = date('Y-m-d', strtotime("$start -1 day"));
        $pStart = date('Y-m-d', strtotime("$pEnd -27 days"));
        $sum = db()->prepare('SELECT SUM(gsc_clicks) google_clicks, SUM(gsc_impressions) google_impressions, ROUND(SUM(gsc_position*gsc_impressions)/NULLIF(SUM(gsc_impressions),0),1) avg_position,
            SUM(ga_sessions) visits, SUM(ga_organic) organic_visits, SUM(ga_conversions) conversions, SUM(ads_cost) ads_spend FROM metrics_daily WHERE site_id = ? AND d BETWEEN ? AND ?');
        $sum->execute([$sid, $start, $end]);
        $cur = $sum->fetch();
        $sum->execute([$sid, $pStart, $pEnd]);
        $prev = $sum->fetch();
        $rows = self::rows($sid);
        $pick = fn(array $list, array $keys) => array_map(fn($r) => array_map(fn($v) => is_float($v) ? round($v, 3) : $v, array_intersect_key($r, array_flip($keys))), array_slice($list, 0, 8));
        $dec = db()->prepare('SELECT page, clicks_prev, clicks_cur FROM page_trends WHERE site_id = ? AND clicks_prev >= 5 AND clicks_cur <= clicks_prev * 0.7 ORDER BY clicks_prev - clicks_cur DESC LIMIT 8');
        $dec->execute([$sid]);
        $wl = db()->prepare('SELECT work_date, category, title, page FROM work_log WHERE site_id = ? AND work_date >= ? ORDER BY work_date');
        $wl->execute([$sid, $start]);
        $aeo = db()->prepare('SELECT passed, total, failed FROM aeo_scores WHERE site_id = ? ORDER BY d DESC LIMIT 1');
        $aeo->execute([$sid]);
        $ai = db()->prepare('SELECT source, SUM(sessions) sessions FROM ai_traffic WHERE site_id = ? AND d BETWEEN ? AND ? GROUP BY source');
        $ai->execute([$sid, $start, $end]);
        return [
            'website' => $site['name'] . ' (' . $site['base_url'] . ')',
            'period' => "$start to $end vs $pStart to $pEnd",
            'last_28_days' => $cur, 'previous_28_days' => $prev,
            'declining_pages' => $dec->fetchAll(),
            'quick_win_searches_pos_8_to_20' => $pick(self::quickWins($rows), ['query', 'page', 'impressions', 'clicks', 'position']),
            'low_ctr_pages' => $pick(self::lowCtr($rows), ['page', 'query', 'impressions', 'clicks', 'position', 'ctr']),
            'competing_pages' => array_map(fn($c) => ['query' => $c['query'], 'pages' => array_column($c['pages'], 'page')], array_slice(self::competing($rows), 0, 5)),
            'work_done' => $wl->fetchAll(),
            'ai_assistant_visits' => $ai->fetchAll(),
            'aeo_score' => $aeo->fetch() ?: null,
        ];
    }

    /** Weekly plain-English summary + top actions written by Claude; stored in settings for the dashboard. */
    public static function aiSummary(array $site): string
    {
        $key = (string)setting('anthropic_api_key');
        if ($key === '') throw new RuntimeException('Claude API key not set (Settings → Claude AI).');
        $r = Http::postJson('https://api.anthropic.com/v1/messages', [
            'model' => 'claude-opus-5-5',
            'max_tokens' => 16000,
            'output_config' => ['effort' => 'medium'],
            'fallbacks' => 'default', // on a safety decline the API retries on a suitable model instead of returning nothing
            'system' => 'You are the SEO analyst for a small Australian business. From the JSON data, write a short weekly briefing for the owner in plain English. '
                . 'Format: one line "Summary:" (2 sentences, mention the most important number), then "What happened:" with 3 short bullets, '
                . 'then "Do this week:" with the 3 most valuable actions as a numbered list, each naming the exact page or search term and why. '
                . 'Use only the data given; if data is missing, say what to set up instead. Under 220 words. Plain text, no markdown headings or bold.',
            'messages' => [['role' => 'user', 'content' => json_encode(self::summaryFacts($site), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
        ], ['x-api-key: ' . $key, 'anthropic-version: 2026-10-21', 'anthropic-beta: server-side-fallback-2026-07-01'], 300);
        $j = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($j)) {
            throw new RuntimeException('Claude API error (' . $r['status'] . '): ' . ($j['error']['message'] ?? ($r['error'] ?: substr($r['body'], 0, 200))));
        }
        if (($j['stop_reason'] ?? '') === 'refusal') throw new RuntimeException('Claude declined to write the summary.');
        $text = trim(implode("\n", array_map(fn($b) => $b['text'], array_filter($j['content'] ?? [], fn($b) => ($b['type'] ?? '') === 'text'))));
        if ($text === '') throw new RuntimeException('Claude returned an empty summary.');
        set_setting('ai_summary_' . $site['id'], json_encode(['text' => $text, 'at' => date('Y-m-d H:i:s')]));
        return $text;
    }
}
