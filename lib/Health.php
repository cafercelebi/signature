<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/** Daily site health: uptime, SSL expiry, AI-bot access and mobile PageSpeed. */
class Health
{
    /** Runs all checks, stores today's row and returns alert messages (empty = healthy). */
    public static function run(array $site): array
    {
        $base = Crawler::baseUrl($site);
        $home = Http::get($base . '/', [], 30);
        $robots = Http::get($base . '/robots.txt', [], 20);
        $robotsTxt = $robots['status'] === 200 ? $robots['body'] : '';
        $blocked = array_values(array_filter(array_keys(AiVisibility::BOTS), fn($b) => AiVisibility::robotsBlocked($robotsTxt, $b)));
        $ssl = self::sslDays((string)parse_url($base, PHP_URL_HOST));
        $psi = self::pageSpeed($base . '/');

        $prev = db()->prepare('SELECT ai_blocked FROM site_health WHERE site_id = ? AND d < CURDATE() ORDER BY d DESC LIMIT 1');
        $prev->execute([$site['id']]);
        $prevBlocked = array_filter(explode(',', (string)$prev->fetchColumn()));

        db()->prepare('REPLACE INTO site_health (site_id, d, http_status, ssl_days, ai_blocked, psi_score, lcp_ms, cls, checked_at) VALUES (?,?,?,?,?,?,?,?,NOW())')
            ->execute([$site['id'], date('Y-m-d'), $home['status'], $ssl, implode(',', $blocked), $psi['score'], $psi['lcp_ms'], $psi['cls']]);

        $alerts = [];
        if ($home['status'] < 200 || $home['status'] >= 400) {
            $alerts[] = 'Homepage is DOWN (HTTP ' . $home['status'] . ($home['error'] ? ', ' . $home['error'] : '') . ')';
        }
        if ($ssl !== null && $ssl <= 14) {
            $alerts[] = $ssl < 0 ? 'SSL certificate has EXPIRED' : "SSL certificate expires in $ssl day(s)";
        }
        if ($new = array_diff($blocked, $prevBlocked)) {
            $alerts[] = 'robots.txt now blocks AI bots: ' . implode(', ', $new);
        }
        return $alerts;
    }

    /** Days until the HTTPS certificate expires, null if it can't be read. */
    public static function sslDays(string $host): ?int
    {
        if ($host === '') return null;
        $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $s = @stream_socket_client("ssl://$host:443", $errno, $err, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) return null;
        $cert = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null;
        fclose($s);
        $info = $cert ? openssl_x509_parse($cert) : null;
        return isset($info['validTo_time_t']) ? (int)floor(($info['validTo_time_t'] - time()) / 86400) : null;
    }

    /** Google PageSpeed Insights (mobile). Nulls when the API is unavailable or over quota. */
    public static function pageSpeed(string $url): array
    {
        $out = ['score' => null, 'lcp_ms' => null, 'cls' => null];
        $q = ['url' => $url, 'strategy' => 'mobile', 'category' => 'performance'];
        if (($key = (string)setting('psi_api_key')) !== '') $q['key'] = $key;
        $r = Http::get('https://www.googleapis.com/pagespeedonline/v5/runPagespeed?' . http_build_query($q), [], 120);
        $lh = json_decode($r['body'], true)['lighthouseResult'] ?? null;
        if (!$lh) return $out;
        $score = $lh['categories']['performance']['score'] ?? null;
        $out['score'] = $score === null ? null : (int)round($score * 100);
        $lcp = $lh['audits']['largest-contentful-paint']['numericValue'] ?? null;
        $out['lcp_ms'] = $lcp === null ? null : (int)round($lcp);
        $cls = $lh['audits']['cumulative-layout-shift']['numericValue'] ?? null;
        $out['cls'] = $cls === null ? null : round((float)$cls, 3);
        return $out;
    }
}
