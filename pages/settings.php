<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$testResult = null;
if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'save');
    if ($action === 'save') {
        $src = in_array($_POST['data_source'] ?? '', ['none', 'google', 'windsor'], true) ? $_POST['data_source'] : 'none';
        set_setting('data_source', $src);
        $sa = trim((string)($_POST['google_sa_json'] ?? ''));
        if ($sa !== '') {
            try {
                new GoogleApi($sa);
                set_setting('google_sa_json', $sa);
            } catch (Throwable $ex) {
                flash('error', $ex->getMessage());
            }
        }
        if (!empty($_POST['clear_google'])) set_setting('google_sa_json', '');
        $wk = trim((string)($_POST['windsor_api_key'] ?? ''));
        if ($wk !== '') set_setting('windsor_api_key', $wk);
        if (!empty($_POST['clear_windsor'])) set_setting('windsor_api_key', '');
        set_setting('dataforseo_login', trim((string)($_POST['dataforseo_login'] ?? '')));
        $dp = (string)($_POST['dataforseo_password'] ?? '');
        if ($dp !== '') set_setting('dataforseo_password', $dp);
        if (!empty($_POST['clear_dfs'])) { set_setting('dataforseo_password', ''); set_setting('dataforseo_login', ''); }
        set_setting('dataforseo_location', (string)(int)($_POST['dataforseo_location'] ?? 2036));
        $pk = trim((string)($_POST['psi_api_key'] ?? ''));
        if ($pk !== '') set_setting('psi_api_key', $pk);
        if (!empty($_POST['clear_psi'])) set_setting('psi_api_key', '');
        set_setting('report_emails', trim((string)($_POST['report_emails'] ?? '')));
        set_setting('report_enabled', isset($_POST['report_enabled']) ? '1' : '0');
        set_setting('report_from', trim((string)($_POST['report_from'] ?? '')));
        log_activity('settings_update', 'Settings saved');
        flash('success', 'Settings saved. Secrets are stored encrypted.');
        redirect(url_for('settings'));
    }
    if ($action === 'new_token') {
        set_setting('cron_token', bin2hex(random_bytes(20)));
        flash('success', 'New cron token generated. Update your cron URL if you use the URL method.');
        redirect(url_for('settings'));
    }
    if ($action === 'test') {
        $site = db()->query('SELECT * FROM sites WHERE active = 1 ORDER BY id LIMIT 1')->fetch();
        $testResult = [];
        $src = (string)setting('data_source', 'none');
        $to = date('Y-m-d', strtotime('-3 days'));
        $from = date('Y-m-d', strtotime('-9 days'));
        try {
            if (!$site) throw new RuntimeException('Add a website first.');
            if ($src === 'google') {
                $g = new GoogleApi((string)setting('google_sa_json'));
                if ($site['gsc_property']) { $r = $g->gscQuery($site['gsc_property'], $from, $to, ['date']); $testResult[] = [true, 'Search Console OK – ' . count($r) . ' days returned for ' . $site['gsc_property']]; }
                if ($site['ga4_property']) { $r = $g->ga4Report($site['ga4_property'], $from, $to, ['date'], ['sessions']); $testResult[] = [true, 'GA4 OK – ' . count($r) . ' days returned for property ' . $site['ga4_property']]; }
            } elseif ($src === 'windsor') {
                $w = new WindsorApi((string)setting('windsor_api_key'));
                if ($site['gsc_property']) { $r = $w->fetch('searchconsole', $site['gsc_property'], $from, $to, ['date', 'clicks']); $testResult[] = [count($r) > 0, 'Windsor Search Console – ' . count($r) . ' rows for ' . $site['gsc_property']]; }
                if ($site['ga4_property']) { $r = $w->fetch('googleanalytics4', $site['ga4_property'], $from, $to, ['date', 'sessions']); $testResult[] = [count($r) > 0, 'Windsor GA4 – ' . count($r) . ' rows for ' . $site['ga4_property']]; }
            } else {
                $testResult[] = [false, 'No traffic data source selected.'];
            }
        } catch (Throwable $ex) {
            $testResult[] = [false, $ex->getMessage()];
        }
        if (setting('dataforseo_login') !== '') {
            try {
                $o = (new DataForSeoApi((string)setting('dataforseo_login'), (string)setting('dataforseo_password')))
                    ->overview(DataForSeoApi::domainOf($site['base_url'] ?? ''), (int)setting('dataforseo_location', '2036'));
                $testResult[] = [true, 'DataForSEO OK – ' . ($o['organic_keywords'] ?? 0) . ' ranking keywords'];
            } catch (Throwable $ex) {
                $testResult[] = [false, 'DataForSEO: ' . $ex->getMessage()];
            }
        }
    }
}

if (setting('cron_token') === '') {
    set_setting('cron_token', bin2hex(random_bytes(20)));
}
$src = (string)setting('data_source', 'none');
$saEmail = '';
if (setting('google_sa_json') !== '') {
    try { $saEmail = (new GoogleApi((string)setting('google_sa_json')))->clientEmail(); } catch (Throwable $ex) { $saEmail = '(invalid key)'; }
}
$hasWindsor = setting('windsor_api_key') !== '';
$hasDfs = setting('dataforseo_password') !== '';
$phpBin = PHP_BINDIR . '/php';
$cronPath = APP_ROOT . '/cron/run.php';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$baseUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-domain') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

layout_start('Settings & APIs', 'settings');
?>
<?php if ($testResult !== null): ?>
  <?php foreach ($testResult as [$ok, $msg]): ?><div class="alert alert-<?= $ok ? 'success' : 'error' ?>"><?= e($msg) ?></div><?php endforeach; ?>
<?php endif; ?>

<form method="post" autocomplete="off">
<?= csrf_field() ?><input type="hidden" name="action" value="save">
<div class="grid cols-even" style="margin-bottom:20px">
  <div class="card">
    <div class="card-h"><div><h3>Traffic data source</h3><div class="sub">Where Search Console and GA4 data come from</div></div></div>
    <div class="card-b">
      <label class="check" style="margin-bottom:8px"><input type="radio" name="data_source" value="google" <?= $src === 'google' ? 'checked' : '' ?>> <b>Google APIs directly</b> (free, service account)</label>
      <label class="check" style="margin-bottom:8px"><input type="radio" name="data_source" value="windsor" <?= $src === 'windsor' ? 'checked' : '' ?>> <b>Windsor.ai</b> (API key)</label>
      <label class="check"><input type="radio" name="data_source" value="none" <?= $src === 'none' ? 'checked' : '' ?>> None (only site-change monitoring)</label>
    </div>
    <div class="card-h" style="border-top:1px solid var(--line)"><h3>Google service account</h3>
      <?= $saEmail ? '<span class="badge b-ok">saved</span>' : '<span class="badge b-muted">not set</span>' ?></div>
    <div class="card-b">
      <?php if ($saEmail): ?><p style="margin-top:0">Service account: <code><?= e($saEmail) ?></code><br><span class="muted">Add this email as a user in Search Console (Restricted) and in GA4 (Viewer).</span></p><?php endif; ?>
      <label class="lbl">Service account JSON key</label>
      <textarea name="google_sa_json" placeholder='Paste the full JSON key file content here ({"type": "service_account", ...})'></textarea>
      <div class="hint">Leave empty to keep the saved key. Google Cloud → IAM → Service accounts → Keys → Add key → JSON. Enable “Google Search Console API” and “Google Analytics Data API”.</div>
      <?php if ($saEmail): ?><label class="check" style="margin-top:8px"><input type="checkbox" name="clear_google" value="1"> Remove saved key</label><?php endif; ?>
    </div>
    <div class="card-h" style="border-top:1px solid var(--line)"><h3>Windsor.ai</h3><?= $hasWindsor ? '<span class="badge b-ok">saved</span>' : '<span class="badge b-muted">not set</span>' ?></div>
    <div class="card-b">
      <label class="lbl">API key</label>
      <input type="password" name="windsor_api_key" placeholder="<?= $hasWindsor ? '•••••••• (saved – leave empty to keep)' : 'Paste your Windsor.ai API key' ?>">
      <div class="hint">Windsor.ai → Settings → API key. Search Console and GA4 must be connected in your Windsor account.</div>
      <?php if ($hasWindsor): ?><label class="check" style="margin-top:8px"><input type="checkbox" name="clear_windsor" value="1"> Remove saved key</label><?php endif; ?>
    </div>
  </div>

  <div>
    <div class="card" style="margin-bottom:20px">
      <div class="card-h"><div><h3>DataForSEO (optional)</h3><div class="sub">Ranking keywords, domain rank, backlinks</div></div><?= $hasDfs ? '<span class="badge b-ok">saved</span>' : '<span class="badge b-muted">not set</span>' ?></div>
      <div class="card-b form-grid">
        <div><label class="lbl">API login</label><input type="text" name="dataforseo_login" value="<?= e(setting('dataforseo_login')) ?>"></div>
        <div><label class="lbl">API password</label><input type="password" name="dataforseo_password" placeholder="<?= $hasDfs ? '•••••••• (saved)' : '' ?>"></div>
        <div><label class="lbl">Location code</label><input type="number" name="dataforseo_location" value="<?= e(setting('dataforseo_location', '2036')) ?>"><div class="hint">2036 = Australia</div></div>
        <?php if ($hasDfs): ?><div style="align-self:end"><label class="check"><input type="checkbox" name="clear_dfs" value="1"> Remove credentials</label></div><?php endif; ?>
      </div>
    </div>
    <div class="card" style="margin-bottom:20px">
      <div class="card-h"><div><h3>Google PageSpeed (optional)</h3><div class="sub">Mobile speed score in the daily health check</div></div><?= setting('psi_api_key') !== '' ? '<span class="badge b-ok">saved</span>' : '<span class="badge b-muted">not set</span>' ?></div>
      <div class="card-b form-grid">
        <div class="full"><label class="lbl">API key</label><input type="password" name="psi_api_key" placeholder="<?= setting('psi_api_key') !== '' ? '•••••••• (saved)' : 'AIza…' ?>">
          <div class="hint">Free. Google Cloud Console → APIs &amp; Services → enable “PageSpeed Insights API” → Credentials → API key. Works without a key but Google often rate-limits it.</div>
          <?php if (setting('psi_api_key') !== ''): ?><label class="check" style="margin-top:8px"><input type="checkbox" name="clear_psi" value="1"> Remove saved key</label><?php endif; ?></div>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><div><h3>Daily email report</h3><div class="sub">Sent after the daily crawl when there are changes, health alerts or new work log entries</div></div></div>
      <div class="card-b form-grid">
        <div class="full"><label class="check"><input type="checkbox" name="report_enabled" <?= setting('report_enabled') === '1' ? 'checked' : '' ?>> Send daily change report by email</label></div>
        <div class="full"><label class="lbl">Recipients</label><input type="text" name="report_emails" value="<?= e(setting('report_emails')) ?>" placeholder="seo@example.com, manager@example.com"><div class="hint">Comma separated.</div></div>
        <div class="full"><label class="lbl">From address</label><input type="email" name="report_from" value="<?= e(setting('report_from')) ?>" placeholder="crm@your-domain.com.au"><div class="hint">Use an address on your own domain so the email isn't marked as spam.</div></div>
      </div>
    </div>
  </div>
</div>
<div class="actions" style="margin-bottom:28px">
  <button class="btn btn-primary" type="submit">Save settings</button>
</div>
</form>

<div class="grid cols-even">
  <div class="card">
    <div class="card-h"><div><h3>Test connections</h3><div class="sub">Uses the first active website</div></div></div>
    <div class="card-b"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="test"><button class="btn btn-light" type="submit">Run connection test</button></form></div>
  </div>
  <div class="card">
    <div class="card-h"><div><h3>Cron jobs (cPanel → Cron Jobs)</h3><div class="sub">Run once per day, e.g. 06:00</div></div></div>
    <div class="card-b">
      <label class="lbl">Recommended – command line</label>
      <input type="text" readonly value="<?= e("$phpBin $cronPath all >/dev/null 2>&1") ?>" onclick="this.select()">
      <label class="lbl" style="margin-top:14px">Alternative – URL (if CLI PHP is not available)</label>
      <input type="text" readonly value="<?= e('wget -q -O /dev/null "' . $baseUrl . '/cron/run.php?token=' . setting('cron_token') . '&task=all"') ?>" onclick="this.select()">
      <form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="new_token"><button class="btn btn-light btn-sm" type="submit" data-confirm="Generate a new token? The old URL will stop working.">Generate new token</button></form>
      <p class="muted" style="margin-bottom:0">Last cron run: <?= e(time_ago(setting('last_cron') ?: null)) ?></p>
    </div>
  </div>
</div>
<?php layout_end();
