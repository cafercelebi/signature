<?php
/**
 * Daily job: sync traffic/SEO data and crawl websites for changes.
 *
 * CLI (recommended):  php /home/USER/public_html/crm/cron/run.php all
 *                     php .../cron/run.php sync      (only data sync)
 *                     php .../cron/run.php crawl     (only change crawl)
 *                     php .../cron/run.php all 3     (only site id 3)
 *                     php .../cron/run.php uptime    (hourly: email when a site goes down / comes back)
 * URL:                https://your-domain/crm/cron/run.php?token=XXXX&task=all
 */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if ($cli) {
    $task = $argv[1] ?? 'all';
    $only = (int)($argv[2] ?? 0);
} else {
    $token = (string)($_GET['token'] ?? '');
    $saved = (string)setting('cron_token');
    if ($saved === '' || !hash_equals($saved, $token)) {
        http_response_code(403);
        exit('Forbidden');
    }
    header('Content-Type: text/plain; charset=utf-8');
    ignore_user_abort(true);
    $task = (string)($_GET['task'] ?? 'all');
    $only = (int)($_GET['site'] ?? 0);
}
if (!in_array($task, ['all', 'sync', 'crawl', 'uptime'], true)) {
    exit("Unknown task. Use all, sync, crawl or uptime.\n");
}
migrate();

if ($task === 'uptime') {
    // Own branch without the daily lock, so it still runs while a long daily sync is busy.
    $alerts = [];
    foreach (db()->query('SELECT * FROM sites WHERE active = 1 ORDER BY id') as $site) {
        $url = Crawler::baseUrl($site) . '/';
        $r = Http::get($url, [], 30);
        if ($r['status'] < 200 || $r['status'] >= 400) {
            sleep(20); // retry once so a single slow response is not reported as an outage
            $r = Http::get($url, [], 30);
        }
        $up = $r['status'] >= 200 && $r['status'] < 400;
        $was = setting('uptime_' . $site['id'], '1') === '1';
        echo $site['name'] . ': ' . ($up ? 'up' : 'DOWN') . " (HTTP {$r['status']})\n";
        if ($up !== $was) {
            set_setting('uptime_' . $site['id'], $up ? '1' : '0');
            $msg = $up ? 'is back ONLINE' : 'is DOWN (HTTP ' . $r['status'] . ($r['error'] ? ', ' . $r['error'] : '') . ')';
            $alerts[] = $site['name'] . ' ' . $msg;
            log_activity('uptime', $site['name'] . ' ' . $msg, $up ? 'ok' : 'error', null);
        }
    }
    if ($alerts && setting('report_enabled') === '1' && trim((string)setting('report_emails')) !== '') {
        send_change_report([], $alerts, []);
    }
    exit;
}
@set_time_limit(3600);
ini_set('memory_limit', '512M');

// prevent overlapping runs
$lockFile = APP_ROOT . '/storage/cron.lock';
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Another run is still in progress.\n");
}

function out(string $s): void
{
    echo '[' . date('H:i:s') . "] $s\n";
    @ob_flush();
    flush();
}

$sites = db()->query('SELECT * FROM sites WHERE active = 1 ORDER BY id')->fetchAll();
if ($only) {
    $sites = array_values(array_filter($sites, fn($s) => (int)$s['id'] === $only));
}
out('Signature CRM cron – task: ' . $task . ', websites: ' . count($sites));
log_activity('cron', "Task $task started for " . count($sites) . ' website(s)', 'ok', null);

$report = [];
$alerts = [];
foreach ($sites as $site) {
    out('== ' . $site['name']);
    if ($task === 'all' || $task === 'sync') {
        foreach (Sync::site($site) as [$ok, $msg]) {
            out(($ok ? 'OK   ' : 'FAIL ') . $msg);
        }
        foreach (Insights::dropAlerts($site) as $a) {
            $alerts[] = $site['name'] . ': ' . $a;
            out('ALERT ' . $a);
        }
        $last = json_decode((string)setting('ai_summary_' . $site['id']), true);
        if (setting('anthropic_api_key') !== '' && (!$last || $last['at'] < date('Y-m-d H:i:s', strtotime('-7 days')))) {
            try {
                Insights::aiSummary($site);
                out('AI briefing written.');
            } catch (Throwable $ex) {
                out('AI briefing failed: ' . $ex->getMessage());
            }
        }
    }
    if (($task === 'all' || $task === 'crawl') && (int)$site['crawl_enabled'] === 1) {
        $r = Crawler::run($site);
        out(sprintf('Crawl %s: %d URLs (+%d/-%d), %d pages, %d changes %s', $r['status'], $r['urls_total'], $r['urls_added'],
            $r['urls_removed'], $r['pages_checked'], $r['changes_count'], implode(' ', $r['messages'])));
        if ($r['changes_count'] > 0 || $r['status'] === 'error') {
            $report[] = ['site' => $site, 'crawl' => $r];
        }
    }
    if ($task === 'all' || $task === 'crawl') {
        try {
            foreach (Health::run($site) as $a) {
                $alerts[] = $site['name'] . ': ' . $a;
                out('ALERT ' . $a);
            }
        } catch (Throwable $ex) {
            out('Health check failed: ' . $ex->getMessage());
        }
        try {
            AiVisibility::save($site, AiVisibility::check($site));
        } catch (Throwable $ex) {
            out('AEO score failed: ' . $ex->getMessage());
        }
    }
}
foreach ($alerts as $a) log_activity('health_alert', $a, 'error', null);
$work = db()->query("SELECT w.*, s.name AS site_name, u.username FROM work_log w LEFT JOIN sites s ON s.id = w.site_id
    LEFT JOIN users u ON u.id = w.user_id WHERE w.created_at > (NOW() - INTERVAL 1 DAY) ORDER BY s.name, w.id")->fetchAll();

// cleanup old data
db()->exec('DELETE FROM changes WHERE detected_at < (NOW() - INTERVAL 730 DAY)');
db()->exec('DELETE FROM crawls WHERE started_at < (NOW() - INTERVAL 730 DAY)');
db()->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');

if (($report || $alerts || $work) && setting('report_enabled') === '1' && trim((string)setting('report_emails')) !== '') {
    $sent = send_change_report($report, $alerts, $work);
    out($sent ? 'Email report sent.' : 'Email report could not be sent (mail() failed).');
}

// Monthly report for last month, once, on the first run of a new month.
if (($task === 'all' || $task === 'sync') && !$only && setting('monthly_report_sent') !== date('Y-m')
    && setting('report_enabled') === '1' && trim((string)setting('report_emails')) !== '') {
    $month = date('Y-m', strtotime('first day of last month'));
    $ok = send_html_mail('Signature CRM – monthly report ' . date('F Y', strtotime("$month-01")), Insights::monthlyReport($sites, $month));
    if ($ok) set_setting('monthly_report_sent', date('Y-m'));
    out($ok ? 'Monthly report sent.' : 'Monthly report could not be sent.');
}

set_setting('last_cron', date('Y-m-d H:i:s'));
out('Done.');
flock($lock, LOCK_UN);

function send_change_report(array $report, array $alerts = [], array $work = []): bool
{
    $total = array_sum(array_map(fn($r) => $r['crawl']['changes_count'], $report));
    $subject = ($alerts ? '⚠ ' . count($alerts) . ' alert(s) – ' : '') . 'Signature CRM' . ($report ? " – $total website change" . ($total === 1 ? '' : 's') : '')
        . ($work ? ', ' . count($work) . ' work log entr' . (count($work) === 1 ? 'y' : 'ies') : '') . ' (' . date('j M Y') . ')';
    $html = '<div style="font-family:Arial,sans-serif;color:#0f172a;max-width:720px">';
    $html .= '<div style="background:linear-gradient(120deg,#4f2bd9,#1fa2ff);color:#fff;padding:20px 24px;border-radius:12px">'
        . '<h2 style="margin:0">Daily site report</h2><p style="margin:6px 0 0">' . e(date('l j F Y')) . '</p></div>';
    if ($alerts) {
        $html .= '<div style="background:#fff1f2;border:1px solid #fecdd3;border-radius:10px;padding:12px 16px;margin-top:16px"><b style="color:#be123c">Site health alerts</b><ul style="margin:8px 0 0">';
        foreach ($alerts as $a) $html .= '<li>' . e($a) . '</li>';
        $html .= '</ul></div>';
    }
    if ($work) {
        $html .= '<h3 style="margin:24px 0 8px">Work done in the last 24 hours</h3><table cellpadding="8" style="border-collapse:collapse;width:100%;font-size:13px">';
        foreach ($work as $w) {
            $html .= '<tr style="border-bottom:1px solid #e6e9f2"><td style="white-space:nowrap;font-weight:bold;vertical-align:top">' . e($w['site_name'] ?? '–') . '</td>'
                . '<td><b>' . e($w['title'] !== '' ? $w['title'] : strtok($w['note'], "\n")) . '</b>'
                . '<br><span style="color:#94a3b8">' . e($w['category']) . ($w['hours'] !== null ? ' · ' . (float)$w['hours'] . ' h' : '') . ($w['page'] !== '' ? ' · ' . e($w['page']) : '') . ' · @' . e($w['username'] ?? '') . '</span>'
                . ($w['title'] !== '' && $w['note'] !== '' ? '<div style="white-space:pre-wrap;margin-top:4px">' . e($w['note']) . '</div>' : '') . '</td></tr>';
        }
        $html .= '</table>';
    }
    foreach ($report as $r) {
        $s = $r['site'];
        $st = db()->prepare('SELECT * FROM changes WHERE crawl_id = ? ORDER BY FIELD(severity, "critical","warning","info"), id LIMIT 100');
        $st->execute([$r['crawl']['crawl_id']]);
        $html .= '<h3 style="margin:24px 0 8px">' . e($s['name']) . ' – ' . (int)$r['crawl']['changes_count'] . ' changes</h3>';
        if ($r['crawl']['status'] === 'error') {
            $html .= '<p style="color:#be123c">Crawl error: ' . e(implode(' ', $r['crawl']['messages'])) . '</p>';
        }
        $html .= '<table cellpadding="8" style="border-collapse:collapse;width:100%;font-size:13px">';
        foreach ($st as $c) {
            $col = ['critical' => '#be123c', 'warning' => '#b45309', 'info' => '#0369a1'][$c['severity']];
            $html .= '<tr style="border-bottom:1px solid #e6e9f2"><td style="color:' . $col . ';font-weight:bold;white-space:nowrap">' . e(change_label($c['change_type'])) . '</td>'
                . '<td><a href="' . e($c['url']) . '">' . e(short_url($c['url'])) . '</a>';
            if (!in_array($c['change_type'], ['url_added', 'url_removed'], true)) {
                $html .= '<br><span style="color:#be123c">' . e(mb_strimwidth((string)$c['old_value'], 0, 160, '…')) . '</span> → <span style="color:#047857">' . e(mb_strimwidth((string)$c['new_value'], 0, 160, '…')) . '</span>';
            }
            $html .= '</td></tr>';
        }
        $html .= '</table>';
    }
    $html .= '<p style="color:#94a3b8;font-size:12px;margin-top:24px">Sent by Signature CRM.</p></div>';
    return send_html_mail($subject, $html);
}

function send_html_mail(string $subject, string $html): bool
{
    $to = implode(',', array_filter(array_map('trim', explode(',', (string)setting('report_emails'))), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    if ($to === '') return false;
    $from = (string)setting('report_from');
    $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n";
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $headers .= "From: Signature CRM <$from>\r\n";
    }
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, $headers);
    log_activity('email_report', ($ok ? 'Sent to ' : 'Failed to send to ') . $to, $ok ? 'ok' : 'error', null);
    return $ok;
}
