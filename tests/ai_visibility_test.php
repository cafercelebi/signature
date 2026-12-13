<?php
// Run: php -d zend.assertions=1 tests/ai_visibility_test.php [https://site-to-check]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
ini_set('assert.exception', '1');
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/lib/Http.php';
require APP_ROOT . '/lib/Crawler.php';
require APP_ROOT . '/lib/AiVisibility.php';

$robots = "User-agent: CCBot\nDisallow: /\n\nUser-agent: GPTBot\nUser-agent: ClaudeBot\nDisallow: /private/\n\nUser-agent: *\nDisallow: /  # all\n";
assert(AiVisibility::robotsBlocked($robots, 'CCBot') === true);
assert(AiVisibility::robotsBlocked($robots, 'GPTBot') === false);    // own group, only /private/
assert(AiVisibility::robotsBlocked($robots, 'claudebot') === false);  // case-insensitive, shared group
assert(AiVisibility::robotsBlocked($robots, 'PerplexityBot') === true); // falls back to *
assert(AiVisibility::robotsBlocked("User-agent: *\nDisallow:\n", 'GPTBot') === false);
assert(AiVisibility::robotsBlocked('', 'GPTBot') === false);

$html = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":["LocalBusiness","TaxiService"]},{"@type":"FAQPage","mainEntity":[{"@type":"Question"}]}]}</script>'
      . '<script type="application/ld+json">broken{</script>';
$t = AiVisibility::schemaTypes($html);
sort($t);
assert($t === ['FAQPage', 'LocalBusiness', 'Question', 'TaxiService']);
require APP_ROOT . '/lib/DataForSeoApi.php';
foreach (['competitor.com.au/' => 'competitor.com.au', 'www.Comp.com.au' => 'comp.com.au', 'https://www.x.com/a' => 'x.com', 'https://signaturechauffeurs.com.au' => 'signaturechauffeurs.com.au'] as $in => $want) {
    assert(DataForSeoApi::domainOf($in) === $want, "$in => " . DataForSeoApi::domainOf($in));
}
echo "unit ok\n";

if (!empty($argv[1])) {
    $r = AiVisibility::check(['base_url' => $argv[1], 'key_pages' => '']);
    foreach ($r['checks'] as [$area, $label, $ok, $detail]) printf("%-4s %-50s %s\n", $ok ? 'OK' : 'FIX', $label, $detail);
}
