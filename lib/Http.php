<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

class Http
{
    const UA = 'Mozilla/5.0 (compatible; SignatureCRM/1.0; +site-monitor)';

    /** @return array{status:int, body:string, error:string, final_url:string} */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => self::UA,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_ENCODING => '',
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $out = [
            'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body' => $resp === false ? '' : (string)$resp,
            'error' => $resp === false ? curl_error($ch) : '',
            'final_url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
        ];
        curl_close($ch);
        return $out;
    }

    public static function get(string $url, array $headers = [], int $timeout = 30): array
    {
        return self::request('GET', $url, $headers, null, $timeout);
    }

    public static function postJson(string $url, $data, array $headers = [], int $timeout = 60): array
    {
        $headers[] = 'Content-Type: application/json';
        return self::request('POST', $url, $headers, json_encode($data), $timeout);
    }

    /**
     * Fetch many URLs in parallel.
     * @return array<string, array{status:int, body:string, error:string, final_url:string}>
     */
    public static function getMany(array $urls, int $concurrency = 5, int $timeout = 30): array
    {
        $results = [];
        $queue = array_values(array_unique($urls));
        $mh = curl_multi_init();
        $active = [];
        $add = function () use (&$queue, &$active, $mh, $timeout) {
            $url = array_shift($queue);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_USERAGENT => self::UA,
                CURLOPT_ENCODING => '',
            ]);
            curl_multi_add_handle($mh, $ch);
            $active[(int)$ch] = [$ch, $url];
        };
        while ($queue && count($active) < $concurrency) {
            $add();
        }
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 1.0);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                [$h, $url] = $active[(int)$ch];
                $body = curl_multi_getcontent($ch);
                $results[$url] = [
                    'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                    'body' => (string)$body,
                    'error' => $info['result'] !== CURLE_OK ? curl_error($ch) : '',
                    'final_url' => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
                ];
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                unset($active[(int)$ch]);
                if ($queue) {
                    $add();
                }
            }
        } while ($running || $active);
        curl_multi_close($mh);
        return $results;
    }
}
