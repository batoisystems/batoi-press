<?php
declare(strict_types=1);

use Batoi\Press\Application\SiteSearch;
use Batoi\Press\Content\{PageRepository, PostRepository, ProductRepository};
use Batoi\Press\Core\{App, FileStore, HtmlContent, Paths, Request, Theme};

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/esc.php';
require dirname(__DIR__) . '/helpers/url.php';
require dirname(__DIR__) . '/helpers/date.php';

$root = sys_get_temp_dir() . '/press-site-search-' . bin2hex(random_bytes(5));
$files = new FileStore();
$paths = new Paths($root);
$server = ['SCRIPT_NAME' => '/press/index.php', 'HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/press/search'];
$_SERVER = $server;
$site = ['name' => 'Search fixture', 'base_url' => 'http://localhost/press', 'homepage' => 'home', 'theme' => 'custom'];
$config = $paths->configPath('site.json');

try {
    $files->writeJson($config, $site);
    $files->writeJson($paths->configPath('integrations.json'), ['analytics_measurement_id' => 'G-TEST1234']);
    $files->writeJson($paths->themePath('custom/theme.json'), [
        'slug' => 'custom', 'name' => 'Custom', 'version' => '1.0.0', 'author' => 'Test',
    ]);
    $files->write($paths->themePath('custom/layouts/base.php'), '<html><head></head><body data-custom-theme><main><?= $content ?></main></body></html>');
    foreach (['page', 'post', 'blog', 'archive', '404'] as $layout) {
        $files->write($paths->themePath('custom/layouts/' . $layout . '.php'), '<h1><?= bp_esc($title) ?></h1>');
    }
    $files->write($paths->themePath('default/layouts/search.php'), (string)file_get_contents(dirname(__DIR__) . '/theme/default/layouts/search.php'));
    $html = new HtmlContent();
    $pages = new PageRepository($paths, $files, $html);
    $posts = new PostRepository($paths, $files, $html);
    $products = new ProductRepository($paths, $files, $html);
    $page = fn(array $data): array => $pages->save($data + ['status' => 'published', 'body' => '<p>Details</p>'], 'owner');
    $post = fn(array $data): array => $posts->save($data + ['status' => 'published', 'body' => '<p>Article</p>'], 'owner');

    $page(['title' => 'École Planet', 'slug' => 'home']);
    $page(['title' => 'Downloads', 'slug' => 'downloads', 'parent_slug' => 'home', 'body' => '<p>Planet&nbsp;manual.</p>']);
    $post(['title' => 'Reports', 'slug' => 'reports', 'post_type' => 'news']);
    $post(['title' => 'Annual reports', 'slug' => 'annual', 'parent_slug' => 'reports', 'body' => '<p>Planet report.</p>']);
    $post(['title' => 'Planet Draft', 'slug' => 'draft', 'status' => 'draft']);
    $post(['title' => 'Planet Expired', 'slug' => 'expired', 'unpublish_at' => '2000-01-01T00:00:00Z']);
    $page(['title' => 'Planet Future', 'slug' => 'future', 'status' => 'scheduled', 'publish_at' => '2099-01-01T00:00:00Z']);
    $page(['title' => 'Planet Scheduled', 'slug' => 'scheduled', 'status' => 'scheduled', 'publish_at' => '2000-01-01T00:00:00Z']);
    $products->save(['title' => 'Planet Kit', 'slug' => 'planet-kit', 'status' => 'published'], 'owner');
    $products->save(['title' => 'Planet Prototype', 'slug' => 'prototype'], 'owner');
    for ($i = 1; $i <= 12; $i++) {
        $page(['title' => 'Example ' . $i, 'slug' => 'example-' . $i, 'body' => '<p>Planet example.</p>']);
    }

    $app = new App($root);
    $request = fn(array $query = [], string $method = 'GET', string $path = '/search') =>
        $app->handle(new Request($method, $path, $query, [], $server));
    checkSearch($request()->status() === 404, 'Search defaults off on existing installations.');

    $search = new SiteSearch($pages, $posts, $products, 'home');
    $result = $search->find('planet', 1);
    checkSearch($result['count'] === 17 && $result['lastPage'] === 2, 'Count only currently public matches.');
    checkSearch(count($result['results']) === 12 && $search->find('planet', 2)['page'] === 2, 'Paginate results.');
    checkSearch($search->find('ÉCOLE planet', 1)['results'][0]['path'] === '/', 'Rank the Unicode title and use the configured home URL.');
    checkSearch($search->find('planet manual', 1)['results'][0]['path'] === '/home/downloads', 'Search decoded body text and link nested pages.');
    checkSearch($search->find('planet report', 1)['results'][0]['path'] === '/news/reports/annual', 'Link nested custom post types.');
    checkSearch($search->find('planet kit', 1)['results'][0]['path'] === '/product/planet-kit', 'Link published products.');
    $page(['title' => 'Checklist', 'slug' => 'checklist', 'blocks' => [
        ['type' => 'grid', 'title' => 'Fieldwork', 'cells' => [
            ['type' => 'html', 'title' => 'Instruments', 'body' => '<p>Pack carefully.</p>'],
            ['type' => 'form', 'title' => 'Unavailable survey', 'form' => 'unavailable'],
        ]],
    ]]);
    checkSearch($search->find('fieldwork instruments', 1)['results'][0]['path'] === '/checklist', 'Find visible page and grid headings.');
    checkSearch($search->find('unavailable survey', 1)['count'] === 0, 'Exclude headings of blocks that may be disabled.');

    $files->writeJson($config, $site + ['search_enabled' => true]);
    $response = $request(['q' => 'planet']);
    $contents = $response->content();
    checkSearch($response->status() === 200 && str_contains($contents, 'data-custom-theme'), 'Use the active custom shell with the bundled search layout.');
    checkSearch(str_contains($contents, 'action="/press/search"') && str_contains($contents, '/press/search?q=planet&amp;page=2'), 'Localize search and pagination links.');
    checkSearch(($response->headers()['X-Robots-Tag'] ?? '') === 'noindex, follow' && ($response->headers()['Cache-Control'] ?? '') === 'private, no-store', 'Search results must not be indexed or cached.');
    checkSearch(!str_contains($contents, 'googletagmanager'), 'Built-in analytics must not receive search terms.');
    checkSearch($request([], 'POST')->status() === 405 && $request([], 'HEAD')->status() === 200, 'Search accepts GET and HEAD.');
    checkSearch(str_contains($request(['q' => ['planet']])->content(), 'Search published pages'), 'Ignore malformed query values.');
    $special = '"< Planet &>';
    checkSearch(str_contains($request(['q' => $special])->content(), bp_attr($special)), 'Escape the reflected input.');
    checkSearch($search->find(str_repeat('é', 300), 1)['query'] === str_repeat('é', 120), 'Bound multibyte input without splitting characters.');
    checkSearch(!str_contains($request([], 'GET', '/sitemap.xml')->content(), '/press/search'), 'Omit generated search URLs from the sitemap.');

    foreach ([
        fn() => $page(['title' => 'Search', 'slug' => 'search']),
        fn() => $post(['title' => 'Search post', 'slug' => 'search-post', 'post_type' => 'search']),
    ] as $collision) {
        try {
            $collision();
            throw new RuntimeException('The search path should have been reserved.');
        } catch (RuntimeException $error) {
            checkSearch(str_contains($error->getMessage(), '/search path is reserved'), 'Reject content routes that conflict with active search.');
        }
    }
    $files->writeJson($config, $site);
    $page(['title' => 'Existing search page', 'slug' => 'search']);
    $files->writeJson($config, $site + ['search_enabled' => true]);
    checkSearch(str_contains($request()->content(), 'Existing search page'), 'Preserve a legacy page when an installation already uses /search.');
    echo "Public website search checks passed\n";
} finally {
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) rmdir($item->getPathname());
            else unlink($item->getPathname());
        }
        rmdir($root);
    }
}

function checkSearch(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
