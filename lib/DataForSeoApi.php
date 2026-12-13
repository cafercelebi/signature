<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * DataForSEO (optional): organic keyword count, estimated traffic, domain rank, backlinks.
 */
class DataForSeoApi
{
    private string $auth;

    public function __construct(string $login, string $password)
    {
        if ($login === '' || $password === '') {
            throw new RuntimeException('DataForSEO login/password not set.');
        }
        $this->auth = 'Authorization: Basic ' . base64_encode("$login:$password");
    }

    private function call(string $path, array $task): array
    {
        $r = Http::postJson('https://api.dataforseo.com/v3/' . $path, [$task], [$this->auth], 90);
        $j = json_decode($r['body'], true);
        if (!is_array($j) || ($j['status_code'] ?? 0) !== 20000) {
            throw new RuntimeException('DataForSEO error: ' . ($j['status_message'] ?? $r['error'] ?: ('HTTP ' . $r['status'])));
        }
        $t = $j['tasks'][0] ?? [];
        if (($t['status_code'] ?? 0) !== 20000) {
            throw new RuntimeException('DataForSEO task error: ' . ($t['status_message'] ?? 'unknown'));
        }
        return $t['result'][0] ?? [];
    }

    public static function domainOf(string $url): string
    {
        $h = parse_url(preg_match('#^[a-z]+://#i', $url) ? $url : "http://$url", PHP_URL_HOST) ?: $url;
        return preg_replace('/^www\./i', '', strtolower($h));
    }

    public function overview(string $domain, int $locationCode = 2036, string $lang = 'en'): array
    {
        $out = [];
        $res = $this->call('dataforseo_labs/google/domain_rank_overview/live', [
            'target' => $domain, 'location_code' => $locationCode, 'language_code' => $lang,
        ]);
        $org = $res['items'][0]['metrics']['organic'] ?? [];
        $out['organic_keywords'] = isset($org['count']) ? (int)$org['count'] : null;
        $out['organic_traffic_est'] = isset($org['etv']) ? (int)round($org['etv']) : null;
        $out['top3'] = isset($org['pos_1']) ? (int)$org['pos_1'] + (int)($org['pos_2_3'] ?? 0) : null;
        $out['top10'] = $out['top3'] !== null ? $out['top3'] + (int)($org['pos_4_10'] ?? 0) : null;
        try {
            $b = $this->call('backlinks/summary/live', ['target' => $domain, 'include_subdomains' => true]);
            $out['domain_rank'] = isset($b['rank']) ? (int)$b['rank'] : null;
            $out['backlinks'] = isset($b['backlinks']) ? (int)$b['backlinks'] : null;
            $out['ref_domains'] = isset($b['referring_domains']) ? (int)$b['referring_domains'] : null;
        } catch (Throwable $ex) {
            // Backlinks API needs a separate subscription; keep keyword data.
            $out['domain_rank'] = $out['backlinks'] = $out['ref_domains'] = null;
        }
        return $out;
    }
}
