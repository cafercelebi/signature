<?php
declare(strict_types=1);
if (!defined('APP_ROOT')) { exit; }

$id = (int)($_GET['id'] ?? 0);
$site = ['id' => 0, 'name' => '', 'base_url' => 'https://', 'sitemap_url' => '', 'gsc_property' => '', 'ga4_property' => '',
    'key_pages' => '', 'target_keywords' => '', 'competitors' => '', 'color' => '#6d4aff', 'active' => 1, 'crawl_enabled' => 1];
if ($id) {
    $st = db()->prepare('SELECT * FROM sites WHERE id = ?');
    $st->execute([$id]);
    $site = $st->fetch() ?: $site;
}
$errors = [];
if (is_post()) {
    csrf_check();
    $in = [
        'name' => trim((string)($_POST['name'] ?? '')),
        'base_url' => rtrim(trim((string)($_POST['base_url'] ?? '')), '/'),
        'sitemap_url' => trim((string)($_POST['sitemap_url'] ?? '')),
        // The form sends URL-prefix properties without "https://" because the host's ModSecurity blocks it (406).
        'gsc_property' => preg_replace('#^(?!sc-domain:|https?://)(?=.)#', 'https://', trim((string)($_POST['gsc_property'] ?? ''))),
        'ga4_property' => preg_replace('/\D/', '', (string)($_POST['ga4_property'] ?? '')),
        'key_pages' => trim((string)($_POST['key_pages'] ?? '')),
        'target_keywords' => trim((string)($_POST['target_keywords'] ?? '')),
        // domains only: the host's ModSecurity rejects "https://" in most form fields
        'competitors' => trim(preg_replace('#https?://#i', '', (string)($_POST['competitors'] ?? ''))),
        'color' => preg_match('/^#[0-9a-f]{6}$/i', (string)($_POST['color'] ?? '')) ? $_POST['color'] : '#6d4aff',
        'active' => isset($_POST['active']) ? 1 : 0,
        'crawl_enabled' => isset($_POST['crawl_enabled']) ? 1 : 0,
    ];
    if ($in['name'] === '') $errors[] = 'Name is required.';
    if (!filter_var($in['base_url'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#', $in['base_url'])) $errors[] = 'Website URL must start with https://';
    if ($in['sitemap_url'] !== '' && !filter_var($in['sitemap_url'], FILTER_VALIDATE_URL)) $errors[] = 'Sitemap URL is not valid.';
    if (!$errors) {
        if ($id) {
            db()->prepare('UPDATE sites SET name=?, base_url=?, sitemap_url=?, gsc_property=?, ga4_property=?, key_pages=?, target_keywords=?, competitors=?, color=?, active=?, crawl_enabled=? WHERE id=?')
                ->execute([...array_values($in), $id]);
            log_activity('site_update', $in['name']);
        } else {
            db()->prepare('INSERT INTO sites (name, base_url, sitemap_url, gsc_property, ga4_property, key_pages, target_keywords, competitors, color, active, crawl_enabled) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(array_values($in));
            log_activity('site_create', $in['name']);
        }
        flash('success', 'Website saved.');
        redirect(url_for('sites'));
    }
    $site = array_merge($site, $in);
}

layout_start($id ? 'Edit website' : 'Add website', 'sites');
?>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
<form method="post" class="card">
  <?= csrf_field() ?>
  <div class="card-h"><h3>Website details</h3></div>
  <div class="card-b form-grid">
    <div><label class="lbl">Name</label><input type="text" name="name" value="<?= e($site['name']) ?>" required placeholder="Signature Chauffeurs"></div>
    <div><label class="lbl">Website URL</label><input type="url" name="base_url" value="<?= e($site['base_url']) ?>" required placeholder="https://signaturechauffeurs.com.au"></div>
    <div><label class="lbl">Sitemap URL (optional)</label><input type="url" name="sitemap_url" value="<?= e($site['sitemap_url']) ?>" placeholder="https://example.com/sitemap.xml">
      <div class="hint">Leave empty to read it from robots.txt or /sitemap.xml automatically.</div></div>
    <div><label class="lbl">Colour</label><input type="color" name="color" value="<?= e($site['color']) ?>" style="height:42px;width:80px;padding:4px"></div>
    <div><label class="lbl">Search Console property</label><input type="text" name="gsc_property" value="<?= e(preg_replace('#^https://#', '', $site['gsc_property'])) ?>" placeholder="sc-domain:example.com.au">
      <div class="hint">Domain property: <code>sc-domain:example.com.au</code> · URL-prefix property: <code>www.example.com.au/</code> (https:// is added automatically)</div></div>
    <div><label class="lbl">GA4 property ID</label><input type="text" name="ga4_property" value="<?= e($site['ga4_property']) ?>" placeholder="371277676">
      <div class="hint">Numbers only. GA4 → Admin → Property details → Property ID.</div></div>
    <div class="full"><label class="lbl">Key pages to monitor (one per line)</label>
      <textarea name="key_pages" placeholder="/&#10;/airport-transfers/&#10;/wedding-cars/&#10;/contact-us/"><?= e($site['key_pages']) ?></textarea>
      <div class="hint">The homepage is always included. The crawler compares title, meta description, H1, canonical, robots, HTTP status and text content of these pages every day. Up to 200 pages.</div></div>
    <div><label class="lbl">Target keywords (one per line, max 50)</label>
      <textarea name="target_keywords" placeholder="chauffeur service melbourne&#10;airport transfers melbourne&#10;wedding car hire melbourne"><?= e($site['target_keywords'] ?? '') ?></textarea>
      <div class="hint">Daily Google position from Search Console (7-day average). Shown under Keywords &amp; Pages → Target keywords.</div></div>
    <div><label class="lbl">Competitors (domains, one per line, max 5)</label>
      <textarea name="competitors" placeholder="competitor1.com.au&#10;competitor2.com.au"><?= e($site['competitors'] ?? '') ?></textarea>
      <div class="hint">Needs DataForSEO. Updated once a week (about $0.03 per competitor).</div></div>
    <div class="full actions">
      <label class="check"><input type="checkbox" name="active" <?= $site['active'] ? 'checked' : '' ?>> Active (shown in dashboard and synced)</label>
      <label class="check" style="margin-left:20px"><input type="checkbox" name="crawl_enabled" <?= $site['crawl_enabled'] ? 'checked' : '' ?>> Daily change crawl enabled</label>
    </div>
  </div>
  <div class="card-b actions" style="border-top:1px solid var(--line)">
    <button class="btn btn-primary" type="submit">Save website</button>
    <a class="btn btn-light" href="<?= e(url_for('sites')) ?>">Cancel</a>
  </div>
</form>
<?php layout_end();
