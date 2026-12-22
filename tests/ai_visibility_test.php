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
$serp = ['items' => [
    ['type' => 'ai_overview', 'items' => [['type' => 'ai_overview_element', 'references' => [['url' => 'https://other.com/x'], ['url' => 'https://www.signaturegarage.com.au/service']]]]],
    ['type' => 'organic', 'rank_group' => 1, 'url' => 'https://notsignaturegarage.com.au/'],
    ['type' => 'organic', 'rank_group' => 4, 'url' => 'https://signaturegarage.com.au/'],
]];
assert(DataForSeoApi::parseAiOverview($serp, 'signaturegarage.com.au') === ['has' => true, 'cited' => true, 'url' => 'https://www.signaturegarage.com.au/service', 'pos' => 4]);
assert(DataForSeoApi::parseAiOverview(['items' => [['type' => 'organic', 'rank_group' => 2, 'url' => 'https://x.com']]], 'signaturegarage.com.au')
    === ['has' => false, 'cited' => false, 'url' => '', 'pos' => null]);

require APP_ROOT . '/lib/Sync.php';
assert(Sync::aiSource('chatgpt.com') === 'ChatGPT');
assert(Sync::aiSource('perplexity.ai') === 'Perplexity');
assert(Sync::aiSource('gemini.google.com') === 'Gemini');
assert(Sync::aiSource('google') === null);
assert(Sync::questionType('how much is a chauffeur in melbourne') === 'Cost / price');
assert(Sync::questionType('limo hire near me') === 'Where / near me');
assert(Sync::questionType('best wedding cars melbourne') === 'Best / compare');
assert(Sync::questionType('how to book a limo') === 'How');
assert(Sync::questionType('is uber cheaper than a chauffeur') === 'Other questions');
foreach (['how to book a limo' => 1, 'best limo melbourne' => 1, 'limo hire near me' => 1, 'limo cost' => 1, 'signature limousines' => 0, 'showroom' => 0] as $q => $want) {
    assert(preg_match('/' . Sync::QUESTION_RE . '/i', $q) === $want, $q);
}
echo "unit ok\n";

if (!empty($argv[1])) {
    $r = AiVisibility::check(['base_url' => $argv[1], 'key_pages' => '']);
    foreach ($r['checks'] as [$area, $label, $ok, $detail]) printf("%-4s %-50s %s\n", $ok ? 'OK' : 'FIX', $label, $detail);
}
