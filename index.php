<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';
migrate();

$user = require_login();

$routes = [
    'dashboard' => ['pages/dashboard.php', false],
    'changes'   => ['pages/changes.php', false],
    'keywords'  => ['pages/keywords.php', false],
    'crawls'    => ['pages/crawls.php', false],
    'profile'   => ['pages/profile.php', false],
    'worklog'   => ['pages/worklog.php', false],
    'aeo'       => ['pages/aeo.php', false],
    'ai_traffic'   => ['pages/ai_traffic.php', false],
    'ai_questions' => ['pages/ai_questions.php', false],
    'ai_overviews' => ['pages/ai_overviews.php', false],
    'quick_wins'   => ['pages/opportunities.php', false],
    'low_ctr'      => ['pages/opportunities.php', false],
    'competing'    => ['pages/opportunities.php', false],
    'work_impact'  => ['pages/work_impact.php', false],
    'declining' => ['pages/declining.php', false],
    'backlinks' => ['pages/backlinks.php', false],
    'sites'     => ['pages/sites.php', true],
    'site_edit' => ['pages/site_edit.php', true],
    'users'     => ['pages/users.php', true],
    'user_edit' => ['pages/user_edit.php', true],
    'settings'  => ['pages/settings.php', true],
    'activity'  => ['pages/activity.php', true],
    'run'       => ['pages/run.php', true],
];
$p = (string)($_GET['p'] ?? 'dashboard');
if (!isset($routes[$p])) {
    $p = 'dashboard';
}
[$file, $adminOnly] = $routes[$p];
if ($adminOnly) {
    require_admin();
}
require __DIR__ . '/' . $file;
