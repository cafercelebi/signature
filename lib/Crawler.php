<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Daily site-change crawler.
 *  1. Reads the XML sitemap (incl. sitemap indexes) and diffs the URL list (new / removed URLs).
 *  2. Fetches the key pages and compares title, meta description, H1, canonical, robots,
 *     HTTP status and main text content with the previous snapshot.
 */
class Crawler
{
    const MAX_SITEMAPS = 60;
    const MAX_URLS = 50000;

    public static function run(array $site): array
    {
        @set_time_limit(900);
        $pdo = db();
        $sid = (int)$site['id'];
        $baseline = (int)$pdo->query("SELECT COUNT(*) FROM site_urls WHERE site_id = $sid")->fetchColumn() === 0
            && (int)$pdo->query("SELECT COUNT(*) FROM page_snapshots WHERE site_id = $sid")->fetchColumn() === 0;

        $pdo->prepare('INSERT INTO crawls (site_id, started_at, is_baseline) VALUES (?, NOW(), ?)')->execute([$sid, $baseline ? 1 : 0]);
        $crawlId = (int)$pdo->lastInsertId();
        $stats = ['urls_total' => 0, 'urls_added' => 0, 'urls_removed' => 0, 'pages_checked' => 0, 'changes_count' => 0];
        $messages = [];
        $status = 'ok';

        try {
            // ---- 1. Sitemap diff
            [$urls, $smErrors] = self::sitemapUrls($site);
            $messages = array_merge($messages, $smErrors);
            $stats['urls_total'] = count($urls);
            if (count($urls) === 0) {
                $status = 'warning';
                $messages[] = 'Sitemap returned no URLs; URL diff skipped to avoid false "removed" alerts.';
            } else {
                $res = self::diffUrls($site, $crawlId, $urls, $baseline);
                $stats['urls_added'] = $res['added'];
                $stats['urls_removed'] = $res['removed'];
                $stats['changes_count'] += $baseline ? 0 : $res['added'] + $res['removed'];
            }

            // ---- 2. Key pages
            $pages = self::keyPages($site);
            $fetched = Http::getMany($pages, 4, 30);
            foreach ($pages as $url) {
                $r = $fetched[$url] ?? ['status' => 0, 'body' => '', 'error' => 'not fetched'];
                $snap = self::extract($r);
                $stats['pages_checked']++;
                $stats['changes_count'] += self::comparePage($site, $crawlId, $url, $snap, $baseline);
            }
        } catch (Throwable $ex) {
            $status = 'error';
            $messages[] = $ex->getMessage();
        }

        $pdo->prepare('UPDATE crawls SET finished_at = NOW(), status = ?, urls_total = ?, urls_added = ?, urls_removed = ?,
            pages_checked = ?, changes_count = ?, message = ? WHERE id = ?')
            ->execute([$status, $stats['urls_total'], $stats['urls_added'], $stats['urls_removed'], $stats['pages_checked'],
                $stats['changes_count'], implode("\n", $messages), $crawlId]);

        log_activity('crawl', sprintf('%s – %s%d URLs, +%d / -%d, %d pages, %d changes',
            $site['name'], $baseline ? 'baseline, ' : '', $stats['urls_total'], $stats['urls_added'], $stats['urls_removed'],
            $stats['pages_checked'], $stats['changes_count']), $status === 'error' ? 'error' : 'ok', null);

        return $stats + ['status' => $status, 'baseline' => $baseline, 'crawl_id' => $crawlId, 'messages' => $messages];
    }

    public static function baseUrl(array $site): string
    {
        return rtrim($site['base_url'], '/');
    }

    /** @return array{0: array<string,string>, 1: string[]} url => lastmod */
    private static function sitemapUrls(array $site): array
    {
        $errors = [];
        $start = trim((string)$site['sitemap_url']);
        $queue = [];
        if ($start !== '') {
            $queue[] = $start;
        } else {
            $robots = Http::get(self::baseUrl($site) . '/robots.txt', [], 20);
            if ($robots['status'] === 200 && preg_match_all('/^\s*sitemap:\s*(\S+)/im', $robots['body'], $m)) {
                $queue = $m[1];
            }
            if (!$queue) {
                $queue[] = self::baseUrl($site) . '/sitemap.xml';
            }
        }
        $seen = [];
        $urls = [];
        while ($queue && count($seen) < self::MAX_SITEMAPS) {
            $sm = array_shift($queue);
            if (isset($seen[$sm])) continue;
            $seen[$sm] = true;
            $r = Http::get($sm, [], 60);
            if ($r['status'] !== 200 || $r['body'] === '') {
                $errors[] = "Sitemap $sm returned HTTP {$r['status']} {$r['error']}";
                continue;
            }
            $body = $r['body'];
            if (substr($body, 0, 2) === "\x1f\x8b") {
                $body = (string)@gzdecode($body);
            }
            $prev = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            libxml_use_internal_errors($prev);
            if ($xml === false) {
                $errors[] = "Sitemap $sm is not valid XML";
                continue;
            }
            $root = strtolower($xml->getName());
            foreach ($xml->children() as $node) {
                $loc = trim((string)$node->loc);
                if ($loc === '') continue;
                if ($root === 'sitemapindex') {
                    $queue[] = $loc;
                } elseif (count($urls) < self::MAX_URLS) {
                    $urls[$loc] = trim((string)$node->lastmod);
                }
            }
        }
        return [$urls, $errors];
    }

    private static function diffUrls(array $site, int $crawlId, array $urls, bool $baseline): array
    {
        $pdo = db();
        $sid = (int)$site['id'];
        $existing = [];
        $st = $pdo->prepare('SELECT url_hash, url, active FROM site_urls WHERE site_id = ?');
        $st->execute([$sid]);
        foreach ($st as $r) {
            $existing[$r['url_hash']] = $r;
        }
        $added = $removed = 0;
        $now = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        $ins = $pdo->prepare('INSERT INTO site_urls (site_id, url_hash, url, lastmod, first_seen, last_seen, active) VALUES (?,?,?,?,?,?,1)');
        $upd = $pdo->prepare('UPDATE site_urls SET last_seen = ?, lastmod = ?, active = 1 WHERE site_id = ? AND url_hash = ?');
        $current = [];
        foreach ($urls as $url => $lastmod) {
            $h = sha1($url);
            $current[$h] = true;
            if (!isset($existing[$h])) {
                $ins->execute([$sid, $h, $url, $lastmod, $now, $now]);
                $added++;
                if (!$baseline) self::change($sid, $crawlId, 'url_added', 'info', $url, null, 'Added to sitemap');
            } else {
                $upd->execute([$now, $lastmod, $sid, $h]);
                if ((int)$existing[$h]['active'] === 0) {
                    $added++;
                    self::change($sid, $crawlId, 'url_added', 'info', $url, 'Previously removed', 'Back in sitemap');
                }
            }
        }
        $deact = $pdo->prepare('UPDATE site_urls SET active = 0 WHERE site_id = ? AND url_hash = ?');
        foreach ($existing as $h => $r) {
            if ((int)$r['active'] === 1 && !isset($current[$h])) {
                $deact->execute([$sid, $h]);
                $removed++;
                self::change($sid, $crawlId, 'url_removed', 'warning', $r['url'], 'In sitemap', 'Removed from sitemap');
            }
        }
        $pdo->commit();
        return ['added' => $added, 'removed' => $removed];
    }

    public static function keyPages(array $site): array
    {
        $base = self::baseUrl($site);
        $pages = [$base . '/'];
        foreach (preg_split('/\R/', (string)$site['key_pages']) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $pages[] = preg_match('#^https?://#i', $line) ? $line : $base . '/' . ltrim($line, '/');
        }
        return array_slice(array_values(array_unique($pages)), 0, 200);
    }

    /** Extract SEO fields from an HTTP response. */
    public static function extract(array $r): array
    {
        $snap = ['status_code' => $r['status'], 'title' => null, 'meta_description' => null, 'h1' => null,
            'canonical' => null, 'robots' => null, 'word_count' => null, 'content_hash' => null];
        if ($r['status'] < 200 || $r['status'] >= 400 || $r['body'] === '') {
            return $snap;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $r['body'], LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($doc);
        $clean = fn($s) => trim(preg_replace('/\s+/u', ' ', (string)$s));

        $t = $xp->query('//title')->item(0);
        $snap['title'] = $t ? $clean($t->textContent) : '';
        foreach ($xp->query('//meta[@name]') as $m) {
            $n = strtolower($m->getAttribute('name'));
            if ($n === 'description') $snap['meta_description'] = $clean($m->getAttribute('content'));
            if ($n === 'robots') $snap['robots'] = $clean($m->getAttribute('content'));
        }
        $snap['meta_description'] = $snap['meta_description'] ?? '';
        $snap['robots'] = $snap['robots'] ?? '';
        $h1s = [];
        foreach ($xp->query('//h1') as $h) {
            $h1s[] = $clean($h->textContent);
        }
        $snap['h1'] = implode(' | ', array_filter($h1s));
        $c = $xp->query('//link[@rel="canonical"]')->item(0);
        $snap['canonical'] = $c ? $clean($c->getAttribute('href')) : '';

        foreach (['//script', '//style', '//noscript', '//svg', '//header', '//footer', '//nav', '//form'] as $q) {
            foreach (iterator_to_array($xp->query($q)) as $n) {
                $n->parentNode->removeChild($n);
            }
        }
        $body = $xp->query('//main')->item(0) ?: $xp->query('//body')->item(0);
        $text = $body ? $clean($body->textContent) : '';
        $text = preg_replace('/\b\d{1,2}[:\/.-]\d{1,2}([:\/.-]\d{2,4})?\b/', '', $text); // ignore dates/times
        $snap['word_count'] = $text === '' ? 0 : count(preg_split('/\s+/u', $text));
        $snap['content_hash'] = sha1(mb_strtolower($text));
        return $snap;
    }

    private static function comparePage(array $site, int $crawlId, string $url, array $snap, bool $baseline): int
    {
        $pdo = db();
        $sid = (int)$site['id'];
        $h = sha1($url);
        $st = $pdo->prepare('SELECT * FROM page_snapshots WHERE site_id = ? AND url_hash = ?');
        $st->execute([$sid, $h]);
        $old = $st->fetch();
        $count = 0;

        if ($old) {
            if ((int)$old['status_code'] !== (int)$snap['status_code']) {
                $sev = ($snap['status_code'] >= 400 || $snap['status_code'] === 0) ? 'critical' : 'warning';
                self::change($sid, $crawlId, 'status_code', $sev, $url, (string)$old['status_code'], (string)$snap['status_code']);
                $count++;
            }
            if ($snap['content_hash'] !== null && $old['content_hash'] !== null) {
                foreach (['title' => 'warning', 'meta_description' => 'info', 'h1' => 'warning', 'canonical' => 'warning', 'robots' => 'critical'] as $f => $sev) {
                    if ((string)$old[$f] !== (string)$snap[$f]) {
                        if ($f === 'robots' && stripos((string)$snap[$f], 'noindex') === false) $sev = 'warning';
                        self::change($sid, $crawlId, $f, $sev, $url, (string)$old[$f], (string)$snap[$f]);
                        $count++;
                    }
                }
                if ($old['content_hash'] !== $snap['content_hash']) {
                    $diff = (int)$snap['word_count'] - (int)$old['word_count'];
                    self::change($sid, $crawlId, 'content', abs($diff) > 150 ? 'warning' : 'info', $url,
                        $old['word_count'] . ' words', $snap['word_count'] . ' words (' . ($diff >= 0 ? '+' : '') . $diff . ')');
                    $count++;
                }
            }
        }

        // Keep the last good snapshot fields if the page failed this time (so we detect recovery correctly).
        if ($snap['content_hash'] === null && $old) {
            foreach (['title', 'meta_description', 'h1', 'canonical', 'robots', 'word_count', 'content_hash'] as $f) {
                $snap[$f] = $old[$f];
            }
        }
        $pdo->prepare('REPLACE INTO page_snapshots (site_id, url_hash, url, status_code, title, meta_description, h1, canonical, robots, word_count, content_hash, checked_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,NOW())')
            ->execute([$sid, $h, $url, $snap['status_code'], $snap['title'], $snap['meta_description'], $snap['h1'], $snap['canonical'],
                $snap['robots'], $snap['word_count'], $snap['content_hash']]);
        return $count;
    }

    private static function change(int $sid, int $crawlId, string $type, string $sev, string $url, ?string $old, ?string $new): void
    {
        db()->prepare('INSERT INTO changes (site_id, crawl_id, change_type, severity, url, old_value, new_value, detected_at) VALUES (?,?,?,?,?,?,?,NOW())')
            ->execute([$sid, $crawlId, $type, $sev, $url, $old, $new]);
    }
}
