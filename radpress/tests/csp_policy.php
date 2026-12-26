<?php
declare(strict_types=1);

use Batoi\Press\Core\{Config, FileStore, PublicPageCache, Request, Response, Theme, ThemeInstaller};
use Batoi\Press\Security\{CspManager, CspPolicy, SecurityHeaders};

require dirname(__DIR__) . '/autoload.php';
foreach (['url','esc','date'] as $helper) require dirname(__DIR__) . "/helpers/$helper.php";

function policyCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-policy-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
    $files = new FileStore();
    $dir = "$root/radpress/config";
    $files->writeJson("$dir/paths.json", ['config'=>'radpress/config','data'=>'radpress/data','theme'=>'radpress/theme',
        'content'=>'radpress/content','public_root'=>'public_html']);
    $files->writeJson("$dir/site.json", ['name'=>'Fixture','theme'=>'default','base_url'=>'https://site.example/press',
        'public_page_cache'=>true]);
    $files->writeJson("$dir/security.json", ['headers'=>['csp_mode'=>'enforce']]);
    $config = Config::load($root);
    $paths = $config->paths();
    mkdir($paths->dataPath('cache'), 0700, true);
    (new ThemeInstaller($paths))->copyDirectory(dirname(__DIR__) . '/theme/default', $paths->themePath('default'));
    $manager = new CspManager($paths);
    $theme = new Theme($paths, $config->site());
    $request = static fn(string $path) => new Request('GET', $path, [], [], [
        'HTTPS'=>'on','SCRIPT_NAME'=>'/press/index.php','REQUEST_URI'=>'/press' . $path,'HTTP_HOST'=>'site.example']);
    $policy = new CspPolicy();
    $header = static fn(Response $html, string $path = '/') => $policy->build(Config::load($root), $request($path), $html, true);

    $registered = "window.example = true;\r\n // whitespace\r";
    $hash = "'sha256-" . base64_encode(hash('sha256', "window.example = true;\n // whitespace\n", true)) . "'";
    $html = Response::html("<script>$registered</script>" . str_repeat(' ', 4096))->withInlineScript($registered);
    $secured = SecurityHeaders::apply($html, $request('/'), $config);
    $before = $secured->headers()['Content-Security-Policy'];
    policyCheck(str_contains($before, $hash) && str_contains($before, 'report-uri /press/csp-report'), 'Mounted header and HTML newline normalization');
    if (function_exists('gzencode')) {
        $gz = $secured->gzip();
        policyCheck($gz->headers()['Content-Security-Policy'] === $before && gzdecode($gz->content()) === $html->content(), 'Compression preserves bytes and policy');
    }
    $other = $html->withContent('<script>altered()</script>');
    policyCheck(!str_contains($header($other), 'sha256-'), 'Removed or changed scripts do not inherit registrations');
    $one = Response::html('')->withScriptNonce();
    $two = Response::html('')->withScriptNonce();
    $cache = PublicPageCache::begin($config, $request('/'));
    policyCheck($one->scriptNonce() !== $two->scriptNonce() && str_contains($header($one), "'nonce-" . $one->scriptNonce() . "'")
        && $cache && $cache->store($one)->headers()['Cache-Control'] === 'private, no-store' && $cache->read() === null, 'Nonces are private and never cached');

    $source = 'https://stats.example.org/count';
    $script = 'fetch("' . $source . '?visitor=private");';
    $page = ['title'=>'Home','slug'=>'home','status'=>'published','custom_js'=>$script,'body'=>'<script>injected()</script>'];
    $render = static fn(array $page) => $theme->render('page', ['page'=>$page]);
    policyCheck(!$render($page)->inlineScriptHashes(), 'An unsaved page object is not authorised code');
    try {
        $manager->checkPage('home', '', $script);
        throw new LogicException('New API endpoint must require permission');
    } catch (RuntimeException $expected) {
        policyCheck(str_contains($expected->getMessage(), 'Security'), 'Pending page permission guidance');
    }
    $proposed = $manager->review('default')['pending'][0];
    policyCheck($proposed['source'] === $source && $proposed['page_slug'] === 'home'
        && !$manager->decide('default', str_repeat('0', 64), true)
        && $manager->decide('default', $proposed['id'], true), 'Permission bound to page and origin without query');
    $manager->checkPage('home', '', $script);
    $meta = $paths->contentPath('pages/home/meta.json');
    $files->writeJson($meta, array_diff_key($page, ['body'=>true]));
    $files->write(dirname($meta) . '/body.html', '<p>Home</p>');
    $manager->invalidate();
    $live = $render($page);
    $current = $header($live);
    policyCheck(!str_contains($current, 'style-src-elem') && str_contains($current, "style-src 'self' 'sha256-"),
        'Core palette uses its known hash without a blanket style element grant');
    policyCheck(str_contains($current, $source) && str_contains($current, CspManager::hash($script))
        && !str_contains($current, CspManager::hash('injected()')) && !str_contains($current, 'visitor'), 'Saved code and exact page grant');
    $revision = $manager->summary()['revision'];
    policyCheck($manager->validate()['revision'] === $revision, 'Stable revision for unmodified files');
    foreach (['/admin/security','/api/v2/site','/mcp'] as $route) {
        $restricted = $header($live, $route);
        policyCheck(!str_contains($restricted, $source) && !str_contains($restricted, $hash)
            && !str_contains($restricted, CspManager::hash($script)), 'Public grants never travel to ' . $route);
    }
    policyCheck(!str_contains($header($live->withCspContext('default','page','home')), $source), 'A page slug alone is not the approved component');
    policyCheck($manager->decide('default', $proposed['id'], false) && !str_contains($header($live), $source)
        && $manager->restore() && str_contains($header($live), $source), 'Revoke and restore exact permission');
    $page['custom_js'] .= "\n// revision";
    $files->writeJson($meta, array_diff_key($page, ['body'=>true]));
    policyCheck(!str_contains($header($render($page)), $source) && $manager->summary()['pending_count'] === 1, 'Edited code loses the old grant');
    foreach (['www.youtube.com','youtube.com','www.youtube-nocookie.com','youtube-nocookie.com','player.vimeo.com'] as $host) {
        $prefix = 'https://' . $host . ($host === 'player.vimeo.com' ? '/video/' : '/embed/');
        $video = $render(['title'=>'Video','body'=>'<iframe src="' . $prefix . '123"></iframe>']);
        policyCheck(str_contains($header($video), $prefix) && !str_contains($header($html), $host), 'Only the relevant embed path is allowed');
    }
    $math = $render(['title'=>'Math','body'=>'<p>\(2+3\)</p>']);
    policyCheck(str_contains($header($math), '/mathjax@4.0.0/tex-mml-chtml.js') && !str_contains($header($html), 'jsdelivr'), 'Pinned math renderer is scoped to prose');
    $files->writeJson("$dir/security.json", ['headers'=>['csp_mode'=>'enforce','content_security_policy'=>"object-src 'none'"]]);
    $preview = $request('/admin/themes/preview/default');
    $custom = Config::load($root);
    $sandbox = SecurityHeaders::apply($html->withHeader('Content-Security-Policy', 'sandbox'), $preview, $custom);
    $combined = $sandbox->headers()['Content-Security-Policy'];
    policyCheck(str_starts_with($combined, "sandbox, object-src 'none', ") && str_contains($combined, 'sandbox allow-scripts')
        && SecurityHeaders::apply($sandbox, $preview, $custom)->headers()['Content-Security-Policy'] === $combined, 'Preview intersects existing restrictions only once');
    echo "CSP page provenance, grants, caches, mounted paths, nonces and integration isolation passed.\n";
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || $item->isFile()) unlink($item->getPathname());
        else rmdir($item->getPathname());
    }
    rmdir($root);
}
