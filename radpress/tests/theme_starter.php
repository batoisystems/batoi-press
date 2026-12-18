<?php
declare(strict_types=1);

use Batoi\Press\Admin\ThemeTemplateController;
use Batoi\Press\Application\ThemeStarter;
use Batoi\Press\Content\{CollectionRepository, MenuRepository, PageRepository, PostRepository};
use Batoi\Press\Core\{AssetManager, AuditLog, Config, FileStore, HtmlContent, Request, ThemeCompatibilityInspector, ThemeInstaller};
use Batoi\Press\Security\{Csrf, Session};

require dirname(__DIR__) . '/autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require_once dirname(__DIR__) . '/helpers/' . $helper . '.php';

if (!class_exists(ZipArchive::class)) {
    echo "Theme starter checks skipped. PHP Zip is required.\n";
    exit(0);
}

$root = sys_get_temp_dir() . '/press-theme-starter-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$files = new FileStore();
$site = ['name' => 'Example Studio', 'base_url' => 'https://example.test/site', 'theme' => 'default', 'homepage' => 'home'];
$integrations = ['google_maps_embed' => false, 'analytics_measurement_id' => 'G-EXAMPLE123'];
$image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$url = '/assets/images/demo/sample.png';
$archive = $root . '/demo.zip';
try {
    $manifest = [
        'schema' => 1, 'slug' => 'demo', 'name' => 'Demo', 'author' => 'Test', 'version' => '1.2.0', 'starter' => 'starter.json',
        'menu_locations' => ['demo' => 'Demo menu'], 'page_templates' => ['demo-home' => ['label' => 'Demo home', 'layout' => 'page']],
    ];
    $data = [
        'schema' => 1, 'theme' => 'demo', 'version' => '1.2.0', 'homepage' => 'demo-home',
        'pages' => [['title' => 'Demo home', 'slug' => 'demo-home', 'template' => 'demo-home',
            'seo_title' => 'Demo site', 'seo_description' => 'Our team and its work.']],
        'posts' => [['title' => 'Opening day', 'slug' => 'opening-day', 'post_type' => 'journal', 'category' => 'News',
            'published_at' => '2025-01-01T00:00:00+00:00', 'featured_image' => $url, 'featured_image_alt' => 'Studio entrance',
            'seo_title' => 'Opening day', 'seo_description' => 'Our studio opens.', 'body' => '<p>Welcome to the studio.</p>']],
        'collections' => ['demo-team' => ['title' => 'Studio team', 'fields' => [
            ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'public' => true],
            ['key' => 'photo', 'label' => 'Photo', 'type' => 'media', 'public' => true],
        ], 'rows' => [['name' => 'Sam', 'photo' => $url], ['name' => 'Lee', 'photo' => $url]]]],
        'media' => ['sample.png' => hash('sha256', $image)],
        'menu' => ['location' => 'demo', 'items' => [['label' => 'Home', 'url' => '/'], ['label' => 'News', 'url' => '/journal']]],
    ];
    $zip = new ZipArchive();
    starterCheck($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Create the starter archive.');
    $zip->addFromString('demo/theme.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $zip->addFromString('demo/starter.json', json_encode($data, JSON_THROW_ON_ERROR));
    $zip->addFromString('demo/assets/img/sample.png', $image);
    foreach (['base', 'page', 'post', 'blog', 'archive', '404'] as $layout) {
        $zip->addFromString('demo/layouts/' . $layout . '.php', '<main>Demo</main>');
    }
    $zip->close();
    starterCheck((new ThemeCompatibilityInspector())->inspect($archive, 'demo.zip')['installable'], 'Inspect a complete starter ZIP.');

    $fixture = static function (string $name) use ($root, $files, $site, $integrations, $archive): Config {
        $dir = $root . '/' . $name;
        $files->writeJson($dir . '/radpress/config/paths.json', [
            'config' => 'radpress/config', 'theme' => 'radpress/theme', 'data' => 'radpress/data',
            'content' => 'radpress/content', 'public_root' => 'public_html', 'radpress' => 'radpress',
        ]);
        $files->writeJson($dir . '/radpress/config/site.json', $site);
        $files->writeJson($dir . '/radpress/config/integrations.json', $integrations);
        $config = Config::load($dir);
        $paths = $config->paths();
        (new PageRepository($paths, $files, new HtmlContent()))->save([
            'slug' => 'home', 'title' => 'Existing home', 'status' => 'published', 'body' => '<p>Keep this page.</p>',
        ], 'owner');
        $installer = new ThemeInstaller($paths, $files);
        starterCheck($installer->install($archive, 'demo.zip') === 'demo', 'Stage the theme through the regular installer.');
        return $config;
    };

    $config = $fixture('owner');
    $paths = $config->paths();
    $starter = new ThemeStarter($config, $files);
    $review = $starter->review('demo');
    starterCheck(!$review['installed'] && $review['homepage'] === 'demo-home' &&
        [$review['pages'], $review['posts'], $review['collections'], $review['records'], $review['media']] === [1, 1, 1, 2, 1],
        'Review must count each type of content and identify the homepage.');
    $csrf = new Csrf(new Session('starter_test', $paths->dataPath('sessions')));
    $controller = static fn (string $role) => new ThemeTemplateController($config, $files, $csrf,
        new AuditLog($paths, $files), ['username' => $role, 'role' => $role]);
    $owner = $controller('owner');
    $admin = $controller('admin');
    $form = $owner->themes()->content();
    starterCheck(str_contains($form, 'Install sample site') && str_contains($form, 'name="revision" value="' . $review['revision'] . '"')
        && str_contains($form, 'name="enable_maps"') && str_contains($form, 'Activate theme only'), 'Owner needs explicit starter and theme-only options.');
    starterCheck(!str_contains($admin->themes()->content(), 'Install sample site'), 'Only the owner can install starter content.');
    $request = static fn (array $changes = []) => new Request('POST', '/admin/themes/activate', [], $changes + [
        'csrf_token' => $csrf->token(), 'theme' => 'demo', 'install_starter' => '1', 'revision' => $review['revision'], 'enable_maps' => '1',
    ], []);
    starterCheck($admin->activate($request())->status() === 403, 'Admin may not submit the owner action.');
    starterCheck($owner->activate($request(['csrf_token' => 'invalid']))->status() === 400, 'Reject invalid CSRF.');
    starterCheck($owner->activate($request(['revision' => str_repeat('0', 64)]))->status() === 409, 'Reject a stale review.');
    $media = new AssetManager($paths);
    $pages = new PageRepository($paths, $files, new HtmlContent());
    $posts = new PostRepository($paths, $files, new HtmlContent());
    $collections = new CollectionRepository($paths);
    $menu = new MenuRepository($paths, $files);
    $checkClean = static function () use ($site, $integrations, $paths, $media, $pages, $posts, $collections, $menu): void {
        $current = Config::load($paths->root());
        starterCheck($current->site() === $site && $current->integrations() === $integrations, 'Unexpected changes to site settings.');
        starterCheck(array_column($pages->all(), 'slug') === ['home'] && !$posts->all() && !$collections->summaries()
            && !$media->all() && !$menu->load('demo')['items'], 'Found partially installed starter content.');
    };
    $checkClean();
    $source = $paths->themePath('demo/assets/img/sample.png');
    $files->write($source, $image . 'tampered');
    starterReject(fn () => $starter->review('demo'), 'Reject a changed media digest.');
    $files->write($source, $image);
    $reached = false;
    $failing = new ThemeStarter($config, $files, static function (string $step) use (&$reached): void {
        if ($step === 'before-activation') {
            $reached = true;
            throw new RuntimeException('Simulated activation failure.');
        }
    });
    starterReject(fn () => $failing->install('demo', 'owner', true, $review['revision']), 'Simulate a failure after content publication.');
    starterCheck($reached && !$starter->review('demo')['installed'], 'Rollback must leave a fresh review available.');
    $checkClean();

    starterCheck($owner->activate($request(['revision' => $starter->review('demo')['revision']]))->status() === 302, 'Install through the owner action.');
    $current = Config::load($paths->root());
    starterCheck($current->site() === array_replace($site, ['theme' => 'demo', 'homepage' => 'demo-home'])
        && $current->integrations() === array_replace($integrations, ['google_maps_embed' => true]), 'Only selected settings may change.');
    starterCheck(count($pages->allPublished()) === 2 && $pages->findBySlug('demo-home')['template'] === 'demo-home'
        && str_contains($pages->findBySlug('home')['body'], 'Keep this page.'), 'Keep the existing page and publish the starter with its template.');
    $post = $posts->findBySlug('opening-day');
    starterCheck(count($posts->allPublished()) === 1 && $posts->publicPath($post) === '/journal/opening-day'
        && $post['featured_image'] === $url && str_contains($post['body'], 'Welcome to the studio.'), 'Publish the post with its image and archive.');
    starterCheck(array_column($media->all(), 'url') === [$url] && $files->read($paths->contentPath($url)) === $image, 'Copy the image to the Press Media Library.');
    starterCheck(array_column($menu->load('demo')['items'], 'url') === ['/', '/journal'], 'Create the menu in theme order.');
    $team = $collections->get('demo-team');
    starterCheck($team['editors'] && $team['published']['rows'] === $data['collections']['demo-team']['rows'], 'Publish editable collection records.');
    $status = $owner->themes()->content();
    starterCheck(str_contains($status, 'Sample site installed') && !str_contains($status, 'Install sample site')
        && str_contains($files->read($paths->dataPath('log/audit.jsonl')), 'theme.starter.installed'), 'Show and audit a completed install.');

    $draft = $collections->saveRecord('demo-team', $team['revision'], array_key_first($team['records']), ['name' => 'Edited', 'photo' => $url]);
    $installer = new ThemeInstaller($paths, $files);
    starterCheck($installer->install($archive, 'demo.zip') === 'demo', 'Repeated uploads of the same starter should be safe.');
    $again = new ThemeStarter($current, $files);
    starterCheck($again->install('demo', 'owner', false, $review['revision'])['installed']
        && $collections->get('demo-team') === $draft && count($posts->all()) === 1 && count($pages->all()) === 2,
        'A replay must respect the receipt and preserve later edits.');
    $layout = $paths->themePath('demo/layouts/page.php');
    $files->write($layout, '<main>Customised page</main>');
    starterReject(fn () => $installer->install($archive, 'demo.zip'), 'Reject a starter upload over a customised theme.');
    starterCheck($files->read($layout) === '<main>Customised page</main>', 'Keep the customised layout.');

    $other = $fixture('no-maps');
    $otherStarter = new ThemeStarter($other, $files);
    $otherStarter->install('demo', 'owner', false, $otherStarter->review('demo')['revision']);
    starterCheck(Config::load($other->paths()->root())->integrations() === $integrations, 'Google Maps requires opt-in.');

    $occupied = $fixture('collision');
    $blocked = new ThemeStarter($occupied, $files);
    $before = $blocked->review('demo');
    $original = new PageRepository($occupied->paths(), $files, new HtmlContent());
    $original->save(['slug' => 'demo-home', 'title' => 'Existing draft', 'status' => 'draft'], 'editor');
    starterReject(fn () => $blocked->install('demo', 'owner', true, $before['revision']), 'Protect a page added after review.');
    starterReject(fn () => $blocked->review('demo'), 'Block conflicting content at preflight.');
    starterCheck($original->findBySlug('demo-home')['title'] === 'Existing draft'
        && Config::load($occupied->paths()->root())->site() === $site && !(new AssetManager($occupied->paths()))->all(),
        'Leave the conflicting draft, active site and media unchanged.');
    echo "Theme starter checks passed\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($root);
}

function starterCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function starterReject(callable $operation, string $message): void
{
    try { $operation(); } catch (RuntimeException) { return; }
    throw new RuntimeException($message);
}
