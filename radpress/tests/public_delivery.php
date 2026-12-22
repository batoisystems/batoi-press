<?php
declare(strict_types=1);

use Batoi\Press\Core\{App, FileStore, PublicDelivery, Request};

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/esc.php';
require dirname(__DIR__) . '/helpers/url.php';
require dirname(__DIR__) . '/helpers/date.php';

function deliveryCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-public-delivery-' . bin2hex(random_bytes(5));
$files = new FileStore();
$base = 'https://www.chamber.example/press';
$request = static function (string $path, array $server = [], array $query = [], string $method = 'GET'): Request {
    return new Request($method, $path, $query, [], $server + [
        'HTTP_HOST' => 'www.chamber.example',
        'SCRIPT_NAME' => '/press/index.php',
        'REQUEST_URI' => '/press' . $path,
    ]);
};

try {
    $config = $root . '/radpress/config';
    $theme = $root . '/radpress/theme/custom';
    $content = $root . '/radpress/content/pages';
    $files->writeJson($config . '/paths.json', [
        'config' => 'radpress/config', 'data' => 'radpress/data', 'content' => 'radpress/content',
        'theme' => 'radpress/theme', 'public_root' => 'public_html',
    ]);
    $files->writeJson($config . '/site.json', ['name' => 'Chamber & Industry', 'base_url' => $base, 'homepage' => 'welcome', 'theme' => 'custom']);
    $files->writeJson($theme . '/theme.json', ['name' => 'Custom', 'author' => 'Fixture', 'version' => '1.0.0']);
    $files->write($theme . '/layouts/base.php', '<html><head></head><body><main id="custom"><?php echo $content; ?></main></body></html>');
    $files->write($theme . '/layouts/page.php', '<?php echo $page["body"];');
    $files->writeJson($content . '/welcome/meta.json', ['title' => 'Home', 'slug' => 'welcome', 'status' => 'published', 'seo_title' => 'Home', 'seo_description' => 'Home']);
    $files->write($content . '/welcome/body.html', '<h1>Chamber</h1><p>Meet the local businesses and discover upcoming events.</p>' . str_repeat('<p>Membership information.</p>', 80));
    $files->writeJson($content . '/news/meta.json', ['title' => 'News', 'slug' => 'news', 'status' => 'published', 'seo_title' => 'Our news', 'seo_description' => 'An authored summary.']);
    $files->write($content . '/news/body.html', '<h1>News</h1><p>Announcements.</p>');
    $posts = $root . '/radpress/content/posts';
    $files->writeJson($posts . '/talk/meta.json', ['title' => 'Talk', 'slug' => 'talk', 'status' => 'published', 'post_type' => 'events', 'template' => 'post']);
    $files->write($posts . '/talk/body.html', '<p>Talk.</p>');
    $files->writeJson($posts . '/speaker/meta.json', ['title' => 'Speaker', 'slug' => 'speaker', 'status' => 'published', 'post_type' => 'events', 'parent_slug' => 'talk']);
    $files->write($posts . '/speaker/body.html', '<p>Speaker.</p>');
    $protected = [$config . '/site.json', $theme . '/layouts/base.php', $content . '/welcome/meta.json', $content . '/welcome/body.html'];
    $hashes = array_map(static fn(string $path): string => hash_file('sha256', $path), $protected);

    $app = new App($root);
    $cookie = ['HTTP_COOKIE' => 'session=test'];
    foreach (['site.css', 'site.js', 'font.woff2', 'hero.webp'] as $filename) {
        $files->write($theme . '/assets/' . $filename, 'fixture');
        $asset = '/theme-assets/custom/' . $filename;
        $query = ['v' => '1.0', 'h' => substr(hash('sha256', 'fixture'), 0, 16)];
        $response = $app->handle($request($asset, $cookie, $query));
        deliveryCheck($response->status() === 200 && $response->headers()['Cache-Control'] === 'private, max-age=600, must-revalidate'
            && $response->headers()['Vary'] === 'Cookie, Authorization', 'cookie-bearing theme assets allow brief browser reuse');
        $conditional = $app->handle($request($asset, $cookie + ['HTTP_IF_NONE_MATCH' => $response->headers()['ETag']], $query));
        deliveryCheck($conditional->status() === 304 && $conditional->headers()['Cache-Control'] === $response->headers()['Cache-Control'], 'private asset revalidation');
        deliveryCheck(str_contains($app->handle($request($asset, [], $query))->headers()['Cache-Control'], 'immutable'), 'anonymous fingerprint is immutable');
    }
    foreach ([[['HTTP_AUTHORIZATION' => 'Bearer test'], []], [['REMOTE_USER' => 'owner'], []], [[], ['preview' => '1']], [[], ['h' => 'stale']]] as [$headers, $query]) {
        deliveryCheck($app->handle($request($asset, $headers + $cookie, $query))->headers()['Cache-Control'] === 'private, no-store', 'sensitive and unexpected requests stay uncached');
    }
    $analytics = ['HTTP_COOKIE'=>'_ga=GA1.2.567.123; _ga_GTEST=GS2.1.s123$o1'];
    $query = ['v' => '1.0', 'h' => substr(hash('sha256', 'fixture'), 0, 16)];
    deliveryCheck($app->handle($request($asset, $analytics, $query))->headers()['Cache-Control'] === 'private, max-age=31536000, immutable', 'fingerprinted analytics-only theme asset');
    deliveryCheck($app->handle($request($asset, $analytics + ['HTTP_AUTHORIZATION'=>'Bearer test'], $query))->headers()['Cache-Control'] === 'private, no-store', 'authorized fingerprint bypass');
    $files->write($root . '/radpress/content/assets/images/site/logo.png', 'public');
    $logo = '/assets/images/site/logo.png';
    deliveryCheck($app->handle($request($logo, $analytics))->headers()['Cache-Control'] === 'private, max-age=600, must-revalidate', 'analytics-only image reuse');
    deliveryCheck($app->handle($request($logo, $cookie))->headers()['Cache-Control'] === 'private, no-store', 'session image remains private');
    $pdf = '/assets/batoi-press/website-health-checklist.pdf';
    $legacy = '/assets/docs/batoi-website-health-checklist.pdf';
    deliveryCheck($app->handle($request($pdf))->status() === 404, 'missing checklist');
    $files->write($root . '/public_html' . $legacy, '%PDF-fixture');
    $download = $app->handle($request($pdf, $cookie));
    ob_start();
    $download->send();
    deliveryCheck(ob_get_clean() === '%PDF-fixture' && $download->headers()['Content-Type'] === 'application/pdf'
        && $download->headers()['Content-Disposition'] === 'attachment; filename="batoi-website-health-checklist.pdf"'
        && $download->headers()['Cache-Control'] === 'private, max-age=600, must-revalidate', 'same-origin PDF download');
    deliveryCheck($app->handle($request($legacy, [], [], 'HEAD'))->status() === 200, 'previous checklist URL');
    $server = $_SERVER;
    $_SERVER = $request('/favicon.ico')->server;
    $defaultIcon = $app->handle($request('/favicon.ico'))->headers();
    deliveryCheck($defaultIcon['Location'] === '/press/assets/img/batoi-press/press-color-tile-32.png', 'mounted default favicon');
    deliveryCheck($defaultIcon['Cache-Control'] === 'private, no-store', 'favicon redirect follows theme changes immediately');
    $site = $files->readJson($config . '/site.json');
    $files->write($root . '/radpress/content/assets/images/site/icon.png', 'icon');
    $files->writeJson($config . '/site.json', $site + ['favicon' => '/assets/images/site/icon.png', 'asset_cache_max_age' => 90]);
    deliveryCheck($app->handle($request('/favicon.ico'))->headers()['Location'] === '/press/assets/images/site/icon.png', 'mounted custom favicon');
    deliveryCheck($app->handle($request($asset, $cookie, [], 'HEAD'))->headers()['Cache-Control'] === 'private, max-age=90, must-revalidate', 'shorter site cache duration wins');
    $files->writeJson($config . '/site.json', $site + ['asset_cache_max_age' => 0]);
    deliveryCheck($app->handle($request($pdf, $cookie))->headers()['Cache-Control'] === 'private, no-store', 'disabled browser reuse');
    deliveryCheck($app->handle($request($asset, $analytics, $query))->headers()['Cache-Control'] === 'private, no-store', 'zero disables private fingerprint reuse');
    $files->writeJson($config . '/site.json', $site);
    $_SERVER = $server;

    $robots = $app->handle($request('/robots.txt'));
    deliveryCheck($robots->status() === 200 && str_contains($robots->content(), "Sitemap: $base/sitemap.xml")
        && str_contains($robots->content(), 'Disallow: /press/admin'), 'robots uses the configured mount and domain');
    $sitemap = $app->handle($request('/sitemap.xml'))->content();
    deliveryCheck(substr_count($sitemap, "<loc>$base/</loc>") === 1 && !str_contains($sitemap, '/welcome</loc>'), 'sitemap uses the configured homepage');
    deliveryCheck(substr_count($sitemap, "<loc>$base/events</loc>") === 1
        && str_contains($sitemap, "<loc>$base/events/talk/speaker</loc>"), 'sitemap includes published archives and nested paths once');
    $alias = $app->handle($request('/news', ['HTTP_HOST' => 'chamber.example', 'REQUEST_URI' => '/press/news?ref=mail'], ['ref' => 'mail']));
    deliveryCheck($alias->status() === 301 && $alias->headers()['Location'] === "$base/news?ref=mail", 'public host redirect retains path and query');
    deliveryCheck(PublicDelivery::canonicalHost($request('/admin/login', ['HTTP_HOST' => 'chamber.example']), $base) === null
        && PublicDelivery::canonicalHost($request('/news', ['HTTP_HOST' => 'preview.example']), $base) === null
        && PublicDelivery::canonicalHost($request('/news', ['HTTP_HOST' => 'chamber.example'], [], 'POST'), $base) === null, 'admin, preview host and write requests keep their URL');
    $homepageAlias = $app->handle($request('/welcome', [], ['ref' => 'mail']));
    deliveryCheck($homepageAlias->status() === 301 && $homepageAlias->headers()['Location'] === '/press/?ref=mail', 'homepage slug redirects within the installation');

    $home = $app->handle($request('/'));
    deliveryCheck($home->status() === 200 && str_contains($home->content(), '<title>Chamber &amp; Industry</title>')
        && str_contains($home->content(), "href=\"$base/\"") && str_contains($home->content(), 'Meet the local businesses')
        && str_contains($home->content(), 'id="custom"'), 'missing metadata is supplied to the custom theme');
    $news = $app->handle($request('/news'))->content();
    deliveryCheck(str_contains($news, '<title>Our news</title>') && str_contains($news, 'content="An authored summary."'), 'authored metadata remains authoritative');
    deliveryCheck($hashes === array_map(static fn(string $path): string => hash_file('sha256', $path), $protected), 'rendering leaves site, content and theme files intact');

    if (function_exists('gzencode') && !(bool)ini_get('zlib.output_compression')) {
        $gzip = $app->handle($request('/', ['HTTP_ACCEPT_ENCODING' => 'br, gzip;q=0.8']));
        deliveryCheck(($gzip->headers()['Content-Encoding'] ?? '') === 'gzip' && gzdecode($gzip->content()) === $home->content(), 'anonymous HTML uses negotiated gzip');
        foreach ([
            $request('/', ['HTTP_ACCEPT_ENCODING' => '*;q=1, gzip;q=0']),
            $request('/', ['HTTP_ACCEPT_ENCODING' => 'gzip', 'HTTP_COOKIE' => 'fixture=1']),
            $request('/', ['HTTP_ACCEPT_ENCODING' => 'gzip'], ['q' => 'fixture']),
            $request('/contact', ['HTTP_ACCEPT_ENCODING' => 'gzip']),
        ] as $uncompressed) {
            $response = PublicDelivery::compress($uncompressed, $home, []);
            deliveryCheck(!isset($response->headers()['Content-Encoding']), 'excluded representations retain identity bytes');
        }
        $tracked = PublicDelivery::compress($request('/', $analytics + ['HTTP_ACCEPT_ENCODING'=>'gzip']), $home, []);
        deliveryCheck(gzdecode($tracked->content()) === $home->content(), 'analytics-only gzip');
        $mixed = PublicDelivery::compress($request('/', ['HTTP_COOKIE'=>'_ga=abc; session=id','HTTP_ACCEPT_ENCODING'=>'gzip']), $home, []);
        deliveryCheck(!isset($mixed->headers()['Content-Encoding']), 'analytics and a session remain excluded');
        $private = PublicDelivery::compress($request('/', ['HTTP_ACCEPT_ENCODING' => 'gzip']), $home->withHeader('Cache-Control', 'private, no-store'), []);
        deliveryCheck(!isset($private->headers()['Content-Encoding']), 'private response is never compressed');
    }
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true]);
    $files->writeJson($config . '/integrations.json', ['analytics_measurement_id'=>'G-TEST1234']);
    $dir = $root . '/radpress/data/cache';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $get = static fn(string $path = '/', array $headers = [], array $query = [], string $method = 'GET') =>
        $app->handle($request($path, $headers + ['HTTPS'=>'on'], $query, $method));
    $state = static fn($response) => $response->headers()['X-Press-Cache'] ?? 'BYPASS';
    $files->write($theme . '/layouts/404.php', '<h1>Unavailable</h1>');
    $files->write($theme . '/layouts/post.php', '<?php echo $post["body"], count(array_column($recentPosts, "body")), " related bodies";');
    $files->writeJson($config . '/site.json', $site);
    $article = $get('/events/talk');
    deliveryCheck($state($article) === 'BYPASS' && str_contains($article->content(), '<p>Talk.</p>2 related bodies'), 'custom themes retain related bodies, cache off by default');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true, 'related_post_bodies'=>false]);
    $article = $get('/events/talk');
    deliveryCheck(str_contains($article->content(), '<p>Talk.</p>0 related bodies') && $state($article) === 'MISS' && $state($get('/events/talk')) === 'HIT', 'standard post templates cache the article with metadata-only related posts');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true, 'comments_enabled'=>true]);
    deliveryCheck($state($get('/events/talk')) === 'BYPASS', 'article discussions bypass page caching');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true, 'public_page_cache_paths'=>['/']]);
    deliveryCheck($state($get()) === 'MISS' && $state($get()) === 'HIT' && $state($get('/events/talk')) === 'BYPASS', 'cache only explicitly selected public routes');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true, 'public_page_cache_paths'=>['/', '/events'], 'public_page_cache_analytics'=>true]);
    deliveryCheck($state($get('/', $analytics)) === 'BYPASS' && $state($get()) === 'MISS', 'analytics cannot populate the shared cache');
    deliveryCheck($state($get('/', $analytics)) === 'HIT', 'analytics can reuse the anonymous entry when selected');
    foreach ([$analytics + ['HTTP_AUTHORIZATION'=>'Basic test'], $analytics + ['REMOTE_USER'=>'user'],
        $analytics + ['REDIRECT_HTTP_AUTHORIZATION'=>'Basic test'], $analytics + ['PHP_AUTH_USER'=>'user'],
        ['HTTP_COOKIE'=>'_ga=abc; session=test'], ['HTTP_COOKIE'=>'_ga=abc; preference=dark']] as $headers) {
        deliveryCheck($state($get('/', $headers)) === 'BYPASS', 'analytics never overrides private state');
    }
    $files->write($theme . '/layouts/blog.php', '<h1>Events</h1>');
    $talkMeta = $files->readJson($posts . '/talk/meta.json');
    $files->writeJson($posts . '/talk/meta.json', $talkMeta + ['category'=>'Events']);
    $archive = $get('/events');
    deliveryCheck(str_contains($archive->content(), 'bp-category-filter') && $state($archive) === 'MISS'
        && $state($get('/events', $analytics)) === 'HIT', 'explicitly selected public archive with category filter');
    deliveryCheck($state($get('/events', [], ['page'=>'1'])) === 'BYPASS', 'archive query bypass');
    $files->write($theme . '/layouts/blog.php', '<form method="post"><button>Send</button></form>');
    deliveryCheck($state($get('/events')) === 'BYPASS', 'archive with additional form cannot populate cache');
    $files->writeJson($posts . '/talk/meta.json', $talkMeta);
    $files->write($theme . '/layouts/blog.php', '<h1>Events</h1>');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true]);
    deliveryCheck($state($get('/events')) === 'BYPASS', 'no implicit archive caching');
    $first = $get();
    $hit = $get();
    deliveryCheck($state($first) === 'MISS' && $state($hit) === 'HIT' && $first->content() === $hit->content(), 'public cache reuses HTML');
    deliveryCheck($first->inlineScriptHashes() !== [] && $hit->inlineScriptHashes() === $first->inlineScriptHashes()
        && $hit->headers()['X-Request-ID'] !== $first->headers()['X-Request-ID'], 'CSP hashes retained and request identity refreshed');
    foreach ([$cookie, $analytics, ['HTTP_AUTHORIZATION'=>'Basic test'], ['REMOTE_USER'=>'user'], ['HTTP_HOST'=>'other.test'],
        ['HTTP_RANGE'=>'bytes=0-1'], ['REQUEST_URI'=>'/press/?a=1'], ['HTTPS'=>'off'], ['HTTP_CACHE_CONTROL'=>'no-cache'],
        ['HTTP_CACHE_CONTROL'=>'no-store'], ['HTTP_PRAGMA'=>'no-cache']] as $headers) {
        deliveryCheck($state($get('/', $headers)) === 'BYPASS', 'private or noncanonical request');
    }
    deliveryCheck($state($get('/', [], ['preview'=>'1'])) === 'BYPASS' && $state($get('/', [], [], 'POST')) === 'BYPASS'
        && $state($get('/missing')) === 'BYPASS', 'preview, POST and error bypass');
    if (function_exists('gzencode') && !(bool)ini_get('zlib.output_compression')) {
        $compressed = $get('/', ['HTTP_ACCEPT_ENCODING'=>'gzip']);
        deliveryCheck($state($compressed) === 'HIT' && gzdecode($compressed->content()) === $first->content(), 'compression after cache hit');
    }
    $body = $content . '/welcome/body.html';
    $original = $files->read($body);
    $mtime = filemtime($body);
    $files->write($body, str_replace('Chamber', 'Updated', $original));
    touch($body, $mtime);
    $changed = $get();
    deliveryCheck($state($changed) === 'MISS' && str_contains($changed->content(), '<h1>Updated</h1>'), 'same size same timestamp file edit');
    $files->write($body, '<form method="post"><input name="csrf_token"></form>');
    $files->write($theme . '/layouts/page.php', '<form method="post"><input name="csrf_token"></form>');
    deliveryCheck($state($get()) === 'BYPASS', 'theme form and tokens never stored');
    $files->write($theme . '/layouts/page.php', '<?php echo $page["body"];');
    $files->write($body, $original);
    $files->writeJson($root . '/radpress/content/menus/main.json', ['items'=>[]]);
    deliveryCheck($state($get()) === 'MISS' && $state($get()) === 'HIT', 'menu invalidation');
    $files->write($root . '/radpress/content/assets/images/derived/fixture.webp', 'fixture');
    deliveryCheck($state($get()) === 'MISS', 'new image variants invalidate HTML');
    $cacheFile = $dir . '/public-page-home.json';
    $row = $files->readJson($cacheFile);
    $row['at'] = time() - 60;
    $files->writeJson($cacheFile, $row);
    deliveryCheck($state($get()) === 'MISS', 'expired records are regenerated');
    $files->writeJson($root . '/radpress/data/plugins/registry.json', ['enabled'=>['forms'=>true]]);
    deliveryCheck($state($get()) === 'BYPASS', 'active plugin bypass');
    $files->writeJson($root . '/radpress/data/plugins/registry.json', []);
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true, 'maintenance_enabled'=>true]);
    deliveryCheck($get()->status() === 503, 'maintenance precedes cache');
    $files->writeJson($config . '/site.json', $site + ['public_page_cache'=>true]);
    $meta = $files->readJson($content . '/welcome/meta.json');
    $files->writeJson($content . '/welcome/meta.json', $meta + ['template'=>'checkout']);
    deliveryCheck($state($get()) === 'BYPASS', 'commerce template on the homepage bypasses storage');
    $until = time()+2;
    $files->writeJson($content . '/news/meta.json', array_replace($files->readJson($content . '/news/meta.json'),
        ['status'=>'scheduled', 'publish_at'=>date(DATE_ATOM, $until)]));
    $files->writeJson($content . '/welcome/meta.json', $meta + ['unpublish_at'=>date(DATE_ATOM, $until)]);
    deliveryCheck($get('/news')->status() === 404, 'future publication excluded');
    deliveryCheck($state($get()) === 'MISS' && $state($get()) === 'HIT', 'cache before unpublishing');
    while (time() < $until) usleep(20000);
    deliveryCheck($get()->status() === 404, 'automatic unpublish without a write');
    deliveryCheck($get('/news')->status() === 200 && $state($get('/news')) === 'HIT', 'automatic publication without a write');
    $files->writeJson($content . '/welcome/meta.json', $meta);
    $files->write($dir . '/public-page-home.json', '{broken');
    deliveryCheck($state($get()) === 'MISS', 'broken cache rebuilt');
    (new \Batoi\Press\Core\Cache(\Batoi\Press\Core\Config::load($root)->paths()))->clear();
    deliveryCheck($state($get()) === 'MISS', 'admin cache clear');
    $variants = $root . '/radpress/content/assets/images/derived';
    for ($i = 0; $i < 4150; $i++) touch($variants . '/' . $i . '.webp');
    deliveryCheck($state($get()) === 'MISS' && $state($get()) === 'HIT', 'image-heavy site can cache anonymous pages');
    $files->write($variants . '/4149.webp', 'updated');
    deliveryCheck($state($get()) === 'MISS', 'image changes above the old limit still invalidate pages');
    for (; $i < 8193; $i++) touch($variants . '/' . $i . '.webp');
    deliveryCheck($state($get()) === 'BYPASS', 'oversized inventories bypass cache instead of validating a partial listing');
    rename($dir, $dir . '-offline');
    deliveryCheck($state($get()) === 'BYPASS', 'missing cache storage falls back to rendering');
} finally {
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        rmdir($root);
    }
}
echo "Public delivery checks passed\n";
