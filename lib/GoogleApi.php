<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Minimal Google API client using a service-account JSON key (no Composer needed).
 * Used for Search Console (searchAnalytics) and GA4 Data API (runReport).
 */
class GoogleApi
{
    private array $sa;
    private array $tokens = [];

    public function __construct(string $serviceAccountJson)
    {
        $sa = json_decode($serviceAccountJson, true);
        if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) {
            throw new RuntimeException('Google service account JSON is invalid (client_email / private_key missing).');
        }
        $this->sa = $sa;
    }

    public function clientEmail(): string
    {
        return $this->sa['client_email'];
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function token(string $scope): string
    {
        if (isset($this->tokens[$scope]) && $this->tokens[$scope]['exp'] > time() + 60) {
            return $this->tokens[$scope]['token'];
        }
        $now = time();
        $header = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url(json_encode([
            'iss' => $this->sa['client_email'],
            'scope' => $scope,
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $sig = '';
        if (!openssl_sign("$header.$claims", $sig, $this->sa['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign Google JWT (check the private key).');
        }
        $jwt = "$header.$claims." . self::b64url($sig);
        $r = Http::request('POST', 'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
        $j = json_decode($r['body'], true);
        if (empty($j['access_token'])) {
            throw new RuntimeException('Google auth failed: ' . ($j['error_description'] ?? $r['error'] ?: $r['body']));
        }
        $this->tokens[$scope] = ['token' => $j['access_token'], 'exp' => $now + (int)($j['expires_in'] ?? 3600)];
        return $j['access_token'];
    }

    private function post(string $url, array $body, string $scope): array
    {
        $r = Http::postJson($url, $body, ['Authorization: Bearer ' . $this->token($scope)]);
        $j = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($j)) {
            $msg = $j['error']['message'] ?? ($r['error'] ?: substr($r['body'], 0, 300));
            throw new RuntimeException("Google API error ({$r['status']}): $msg");
        }
        return $j;
    }

    /** Search Console search analytics query. */
    public function gscQuery(string $property, string $from, string $to, array $dimensions, int $rowLimit = 1000, array $filters = []): array
    {
        $site = 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode($property);
        $body = ['startDate' => $from, 'endDate' => $to, 'dimensions' => $dimensions, 'rowLimit' => $rowLimit, 'dataState' => 'all'];
        if ($filters) $body['dimensionFilterGroups'] = [['filters' => $filters]];
        try {
            $j = $this->post("$site/searchAnalytics/query", $body, 'https://www.googleapis.com/auth/webmasters.readonly');
        } catch (RuntimeException $ex) {
            if (strpos($ex->getMessage(), '(403)') === false) throw $ex;
            // Not in the service account's site list yet: add it once (works when the domain is already verified), then retry.
            $r = Http::request('PUT', $site, ['Authorization: Bearer ' . $this->token('https://www.googleapis.com/auth/webmasters'), 'Content-Length: 0'], '');
            if ($r['status'] >= 300) throw $ex;
            $j = $this->post("$site/searchAnalytics/query", $body, 'https://www.googleapis.com/auth/webmasters.readonly');
        }
        $rows = [];
        foreach ($j['rows'] ?? [] as $row) {
            $r = ['clicks' => (int)$row['clicks'], 'impressions' => (int)$row['impressions'],
                'ctr' => (float)$row['ctr'], 'position' => (float)$row['position']];
            foreach ($dimensions as $i => $d) {
                $r[$d] = $row['keys'][$i] ?? '';
            }
            $rows[] = $r;
        }
        return $rows;
    }

    /** GA4 Data API runReport. Returns rows as assoc arrays keyed by dimension/metric names. */
    public function ga4Report(string $propertyId, string $from, string $to, array $dimensions, array $metrics, int $limit = 10000, ?array $dimensionFilter = null): array
    {
        $propertyId = preg_replace('/\D/', '', $propertyId);
        $url = "https://analyticsdata.googleapis.com/v1beta/properties/$propertyId:runReport";
        $body = [
            'dateRanges' => [['startDate' => $from, 'endDate' => $to]],
            'dimensions' => array_map(fn($d) => ['name' => $d], $dimensions),
            'metrics' => array_map(fn($m) => ['name' => $m], $metrics),
            'limit' => $limit,
        ];
        if ($dimensionFilter) $body['dimensionFilter'] = $dimensionFilter;
        $j = $this->post($url, $body, 'https://www.googleapis.com/auth/analytics.readonly');
        $rows = [];
        foreach ($j['rows'] ?? [] as $row) {
            $r = [];
            foreach ($dimensions as $i => $d) {
                $r[$d] = $row['dimensionValues'][$i]['value'] ?? '';
            }
            foreach ($metrics as $i => $m) {
                $r[$m] = (float)($row['metricValues'][$i]['value'] ?? 0);
            }
            $rows[] = $r;
        }
        return $rows;
    }
}
