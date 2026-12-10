<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

/**
 * Windsor.ai connector API (alternative to Google service account).
 * https://connectors.windsor.ai/{connector}?api_key=...&date_from=...&date_to=...&fields=...
 */
class WindsorApi
{
    private string $key;

    public function __construct(string $apiKey)
    {
        if ($apiKey === '') {
            throw new RuntimeException('Windsor.ai API key is not set.');
        }
        $this->key = $apiKey;
    }

    private static function norm(string $s): string
    {
        return rtrim(strtolower(trim($s)), '/');
    }

    public function fetch(string $connector, string $account, string $from, string $to, array $fields): array
    {
        if (!in_array('account_id', $fields, true)) {
            $fields[] = 'account_id';
        }
        $url = 'https://connectors.windsor.ai/' . rawurlencode($connector) . '?' . http_build_query([
            'api_key' => $this->key,
            'date_from' => $from,
            'date_to' => $to,
            'fields' => implode(',', $fields),
            '_renderer' => 'json',
        ]);
        $r = Http::get($url, [], 120);
        $j = json_decode($r['body'], true);
        if ($r['status'] >= 400 || !is_array($j)) {
            $msg = is_array($j) ? ($j['error'] ?? $j['message'] ?? json_encode($j)) : ($r['error'] ?: substr($r['body'], 0, 300));
            throw new RuntimeException("Windsor.ai error ({$r['status']}): " . (is_string($msg) ? $msg : json_encode($msg)));
        }
        $rows = $j['data'] ?? $j;
        if (!is_array($rows)) {
            return [];
        }
        $want = self::norm($account);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($want !== '' && isset($row['account_id']) && self::norm((string)$row['account_id']) !== $want) {
                continue;
            }
            if (isset($row['date'])) {
                $row['date'] = self::normDate((string)$row['date']);
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function normDate(string $d): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m)) {
            return "$m[1]-$m[2]-$m[3]";
        }
        return substr($d, 0, 10);
    }
}
