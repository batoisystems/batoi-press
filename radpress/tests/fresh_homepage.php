<?php
declare(strict_types=1);

use Batoi\Press\Application\HealthRules;
use Batoi\Press\Core\{App, Config, FileStore, Request, Response, SocialMetadata, Theme, ThemeInstaller, UifThemeKit};

require dirname(__DIR__) . '/autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require dirname(__DIR__) . '/helpers/' . $helper . '.php';

function homepageCheck(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException('Homepage check failed for ' . $name);
}

// Match Press Studio's public HTTPS checks against the actual routed response.
function checkFreshHome(string $root, array $site): void
{
    (new FileStore())->writeJson($root . '/radpress/config/site.json', $site);
    $response = (new App($root))->handle(new Request('GET', '/', [], [], $_SERVER));
    $checks = HealthRules::homepageChecks($response);
    homepageCheck(count($checks) === 13 && !in_array(false, $checks, true),
        $site['theme'] . ' ' . implode(', ', array_keys(array_filter($checks, static fn($ok) => !$ok))));
    $doc = new DOMDocument();
    $doc->loadHTML($response->content(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($doc);
    homepageCheck($xp->query('//link[@rel="canonical" and @href="https://press.example.test/site/"]')->length === 1, 'canonical');
    $scripts = $xp->query('//script[@type="application/ld+json"]');
    $schema = json_decode($scripts->item(0)?->textContent ?? '', true, 32, JSON_THROW_ON_ERROR);
    homepageCheck($scripts->length === 1 && $schema['@type'] === 'WebSite' && $schema['name'] === $site['name']
        && $schema['url'] === $site['base_url'] . '/', 'safe site schema');
    homepageCheck(!isset($response->headers()['Content-Security-Policy-Report-Only']), 'enforcement only');
}

$root = sys_get_temp_dir() . '/press-home-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
    $_SERVER = ['REQUEST_METHOD'=>'GET', 'SCRIPT_NAME'=>'/site/index.php', 'HTTPS'=>'on',
        'HTTP_HOST'=>'press.example.test', 'REQUEST_URI'=>'/site/?ref=example'];
    $files = new FileStore();
    foreach (['paths', 'security', 'routes'] as $key) {
        $files->write($root . "/radpress/config/$key.json", file_get_contents(dirname(__DIR__) . "/config/$key.json"));
    }
    $site = ['name'=>'Housing & Design </script><script>alert(1)</script>', 'base_url'=>'https://press.example.test/site', 'theme'=>'default'];
    $files->writeJson($root . '/radpress/config/site.json', $site);
    $paths = Config::load($root)->paths();
    $installer = new ThemeInstaller($paths);
    $installer->copyDirectory(dirname(__DIR__) . '/theme/default', $paths->themePath('default'));
    $installer->copyDirectory(dirname(__DIR__) . '/content/pages/home', $paths->contentPath('pages/home'));
    checkFreshHome($root, $site);

    $kit = new UifThemeKit();
    foreach (UifThemeKit::schema()['properties']['preset']['enum'] as $preset) {
        $definition = $preset === 'newspaper' ? $kit::newspaper() : $kit::starter();
        $definition['preset'] = $definition['slug'] = $preset;
        foreach ($kit->files($definition) as $path=>$bytes) $files->write($paths->themePath("$preset/$path"), $bytes);
        checkFreshHome($root, ['theme'=>$preset] + $site);
    }
    // Theme-only delivery can add a page heading around the unmodified stock homepage.
    $body = $paths->contentPath('pages/home/body.html');
    $before = hash_file('sha256', $body);
    $landing = $paths->themePath('corporate/layouts/landing.php');
    $files->write($landing, '<h1>Batoi Press</h1><?php echo $page["body"]; ?>');
    checkFreshHome($root, ['theme'=>'corporate'] + $site);
    homepageCheck(hash_file('sha256', $body) === $before, 'retain the original homepage');
    $bad = Response::html('<main><h1>One</h1><h1>Two</h1><img src="http://example.test/image"></main>')
        ->withHeader('Content-Security-Policy-Report-Only', "default-src 'self'");
    $checks = HealthRules::homepageChecks($bad);
    homepageCheck(array_keys(array_filter($checks)) === ['main'], 'incomplete homepage and report-only policy rejected');
    homepageCheck(HealthRules::homepageChecks(Response::html('Error', 503)) === [], 'error response');
    $theme = new Theme($paths, $site);
    $data = ['page'=>['title'=>'Welcome', 'body'=>'<p>Introduction</p>', 'slug'=>'welcome'], 'isHomepage'=>true];
    foreach ([$theme->render('page', $data, 404), $theme->render('page', $data, 200, ['preview_banner'=>'Preview']),
        $theme->render('page', ['isHomepage'=>false] + $data)] as $response) {
        homepageCheck(!str_contains($response->content(), 'application/ld+json'), 'schema scope');
    }
    $graph = "<script id='custom' type='application/ld+json'>{\"@graph\":[{\"@type\":\"Organization\"}]}</script>";
    homepageCheck(SocialMetadata::homepageSchema($graph, $site, []) === '', 'keep existing graph');
    foreach (['<!--' . $graph . '-->', '<script type="application/ld+json">invalid</script>'] as $example) {
        $schema = SocialMetadata::homepageSchema($example, $site, []);
        homepageCheck(str_contains($schema, 'WebSite') && !str_contains($schema, '</script><script>'), 'safe fallback');
    }
    homepageCheck(SocialMetadata::homepageSchema('', ['base_url'=>'https://user@example.test'] + $site, []) === '', 'unsafe base');
    echo "Fresh homepage and UIF preset checks passed.\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($root);
}
