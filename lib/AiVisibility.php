<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/** AEO / GEO readiness checks: can AI engines crawl, understand and quote the site? */
class AiVisibility
{
    const BOTS = [
        'GPTBot' => 'ChatGPT training', 'OAI-SearchBot' => 'ChatGPT search', 'ChatGPT-User' => 'ChatGPT browsing',
        'ClaudeBot' => 'Claude', 'PerplexityBot' => 'Perplexity', 'Google-Extended' => 'Gemini / AI Overviews',
        'Bingbot' => 'Bing / Copilot', 'Applebot-Extended' => 'Apple Intelligence',
    ];
    const ORG_TYPES = ['Organization', 'LocalBusiness', 'Corporation', 'AutomotiveBusiness', 'AutoRepair', 'TaxiService', 'TravelAgency'];

    /** True when robots.txt blocks the whole site for this bot. */
    public static function robotsBlocked(string $robots, string $bot): bool
    {
        // shortcut: only checks "Disallow: /" (whole site), not path rules or wildcards; enough for AI-bot access.
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\R/', $robots) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if (!preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m)) continue;
            $k = strtolower($m[1]);
            $v = trim($m[2]);
            if ($k === 'user-agent') {
                if ($inRules) { $agents = []; $inRules = false; }
                $agents[] = strtolower($v);
                foreach ($agents as $a) { $groups[$a] = $groups[$a] ?? []; }
            } elseif ($k === 'allow' || $k === 'disallow') {
                $inRules = true;
                foreach ($agents as $a) { $groups[$a][] = [$k, $v]; }
            }
        }
        $rules = $groups[strtolower($bot)] ?? $groups['*'] ?? [];
        $blocked = false;
        foreach ($rules as [$k, $v]) {
            if ($v === '/' || $v === '/*') {
                if ($k === 'allow') return false;
                $blocked = true;
            }
        }
        return $blocked;
    }

    /** All schema.org @type values found in JSON-LD blocks. */
    public static function schemaTypes(string $html): array
    {
        $types = [];
        $walk = function ($node) use (&$walk, &$types) {
            if (!is_array($node)) return;
            foreach ((array)($node['@type'] ?? []) as $t) {
                if (is_string($t)) $types[$t] = true;
            }
            foreach ($node as $child) $walk($child);
        };
        preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m);
        foreach ($m[1] as $json) {
            $walk(json_decode(trim($json), true));
        }
        return array_keys($types);
    }

    /** Keeps one score per day so the AEO page can chart progress. */
    public static function save(array $site, array $r): void
    {
        $failed = array_values(array_map(fn($c) => $c[1], array_filter($r['checks'], fn($c) => !$c[2])));
        db()->prepare('REPLACE INTO aeo_scores (site_id, d, passed, total, failed) VALUES (?,?,?,?,?)')
            ->execute([$site['id'], date('Y-m-d'), count($r['checks']) - count($failed), count($r['checks']), json_encode($failed)]);
    }

    /** @return array{checks: array, pages: array} */
    public static function check(array $site): array
    {
        $base = Crawler::baseUrl($site);
        $pages = Crawler::keyPages($site);
        $res = Http::getMany(array_merge([$base . '/robots.txt', $base . '/llms.txt'], $pages), 5, 20);
        $robots = $res[$base . '/robots.txt'] ?? ['status' => 0, 'body' => ''];
        $llms = $res[$base . '/llms.txt'] ?? ['status' => 0, 'body' => ''];
        $robotsTxt = $robots['status'] === 200 ? $robots['body'] : '';

        $checks = [];
        foreach (self::BOTS as $bot => $label) {
            $bad = self::robotsBlocked($robotsTxt, $bot);
            $checks[] = ['AI crawlers', "$bot ($label)", !$bad, $bad ? 'Blocked in robots.txt' : 'Allowed'];
        }
        $isLlms = $llms['status'] === 200 && stripos(ltrim($llms['body']), '<') !== 0;
        $checks[] = ['AI guidance', 'llms.txt', $isLlms, $isLlms ? 'Found (' . strlen($llms['body']) . ' bytes)' : 'Missing – add /llms.txt with a short summary and key links'];

        $rows = [];
        foreach ($pages as $url) {
            $r = $res[$url] ?? ['status' => 0, 'body' => ''];
            $snap = Crawler::extract($r);
            $types = $r['status'] === 200 ? self::schemaTypes($r['body']) : [];
            $rows[] = ['url' => $url, 'status' => $r['status'], 'types' => $types, 'faq' => in_array('FAQPage', $types, true),
                'h1' => $snap['h1'], 'meta' => $snap['meta_description'], 'words' => $snap['word_count']];
        }
        $home = $rows[0];
        $checks[] = ['Structured data', 'Business schema (Organization / LocalBusiness)', (bool)array_intersect(self::ORG_TYPES, $home['types']),
            $home['types'] ? implode(', ', $home['types']) : 'No JSON-LD on homepage'];
        $checks[] = ['Structured data', 'FAQPage schema on homepage', $home['faq'], $home['faq'] ? 'Found' : 'Add a FAQ block with FAQPage schema – AI answers quote Q&A'];
        $checks[] = ['Structured data', 'WebSite schema', in_array('WebSite', $home['types'], true), ''];
        $faqPages = count(array_filter($rows, fn($p) => $p['faq']));
        $checks[] = ['Answer-ready content', 'Key pages with FAQ schema', $faqPages === count($rows), "$faqPages of " . count($rows) . ' pages'];
        $thin = count(array_filter($rows, fn($p) => $p['status'] === 200 && $p['words'] < 300));
        $checks[] = ['Answer-ready content', 'Pages with 300+ words', $thin === 0, $thin ? "$thin thin page(s)" : 'All pages'];
        $noMeta = count(array_filter($rows, fn($p) => $p['status'] === 200 && $p['meta'] === ''));
        $checks[] = ['Answer-ready content', 'Meta descriptions', $noMeta === 0, $noMeta ? "$noMeta page(s) missing" : 'All pages'];
        return ['checks' => $checks, 'pages' => $rows];
    }
}
