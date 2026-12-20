<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';
use Batoi\Press\Core\Config;
use Batoi\Press\Admin\HealthController;
function mediaPerfCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$root = dirname(__DIR__, 2);
$config = Config::load($root);
foreach (['editor','author','viewer'] as $role) mediaPerfCheck((new HealthController($config,['role'=>$role]))->index()->status() === 403, 'health role restriction');
$checklist = '/assets/docs/batoi-website-health-checklist.pdf';
mediaPerfCheck(file_get_contents($root . '/public_html' . $checklist, false, null, 0, 5) === '%PDF-', 'printable checklist is bundled');
foreach (['owner', 'admin'] as $role) {
    $health = (new HealthController($config, ['role' => $role]))->index();
    mediaPerfCheck($health->headers()['Cache-Control'] === 'private, no-store' && str_contains($health->content(), 'Not verified') && !str_contains($health->content(), $root), 'health is private with honest compression status and no paths');
    foreach (['https://www.batoi.com/blogs/developers/website-health-checks-seo-aeo-security', 'https://www.youtube.com/watch?v=LwJfd1UNzxw'] as $url) {
        mediaPerfCheck(substr_count($health->content(), 'href="' . $url . '" target="_blank" rel="noopener"') === 1, 'health resource opens separately');
    }
    mediaPerfCheck(str_contains($health->content(), 'href="' . bp_url('/assets/batoi-press/website-health-checklist.pdf') . '" download'), 'health checklist downloads from the installation');
}
echo "Hosting health checks passed\n";
