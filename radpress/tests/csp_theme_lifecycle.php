<?php
declare(strict_types=1);

use Batoi\Press\Admin\ThemeTemplateController;
use Batoi\Press\Core\{App, AuditLog, Config, FileStore, Request, Response, Theme, ThemeCompatibilityInspector, ThemeInstaller, UifThemeKit};
use Batoi\Press\Security\{CspManager, Csrf, SecurityHeaders, Session};

require dirname(__DIR__) . '/autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require dirname(__DIR__) . "/helpers/$helper.php";

if (!class_exists(ZipArchive::class)) {
    echo "CSP package fixtures need the optional ZIP extension.\n";
    exit;
}

function themePolicyCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-csp-theme-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
try {
    $files = new FileStore();
    $files->writeJson("$root/radpress/config/paths.json", [
        'config'=>'radpress/config', 'theme'=>'radpress/theme', 'data'=>'radpress/data',
        'public_root'=>'public_html', 'content'=>'radpress/content',
    ]);
    $files->writeJson("$root/radpress/config/security.json", ['headers'=>['csp_mode'=>'enforce']]);
    $files->writeJson("$root/radpress/config/site.json", ['name'=>'Fixture', 'base_url'=>'https://site.example', 'theme'=>'default']);
    $paths = Config::load($root)->paths();
    $installer = new ThemeInstaller($paths);
    $manager = new CspManager($paths);
    $csrf = new Csrf(new Session('csp_theme_test', $paths->dataPath('sessions')));
    $controller = static fn() => new ThemeTemplateController(Config::load($root), $files, $csrf, new AuditLog($paths, $files), ['role'=>'owner', 'username'=>'owner']);
    $activate = static fn(string $slug) => $controller()->activate(new Request('POST', '/admin/themes/activate', [], ['theme'=>$slug,'csrf_token'=>$csrf->token()], []));
    $page = static function () use ($root, $paths): Response {
        $config = Config::load($root);
        return (new Theme($paths, $config->site()))->render('page', ['page'=>['title'=>'Home', 'slug'=>'home', 'body'=>'<script>userInput()</script>']]);
    };
    $header = static function (Response $response, string $route = '/') use ($root): string {
        $request = new Request('GET', $route, [], [], ['HTTPS'=>'on']);
        return SecurityHeaders::apply($response, $request, Config::load($root))->headers()['Content-Security-Policy'] ?? '';
    };
    $hash = static fn(string $script): string => base64_encode(hash('sha256', $script, true));
    $package = static function (string $slug, string $code, string $version = '1.0.0', array $extra = []) use ($root): string {
        $archive = "$root/$slug-$version.zip";
        $zip = new ZipArchive();
        themePolicyCheck($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Create fixture package');
        $zip->addFromString('theme.json', json_encode(['schema'=>1, 'slug'=>$slug, 'name'=>'Test', 'version'=>$version, 'author'=>'Press'] + $extra, JSON_THROW_ON_ERROR));
        $zip->addFromString('layouts/base.php', '<html><head></head><body><?php echo $content; ?>'.$code.'</body></html>');
        $zip->addFromString('layouts/page.php', '<main><?php echo $page["body"] ?? ""; ?></main>');
        foreach (['post','blog','archive','404'] as $name) $zip->addFromString("layouts/$name.php", '<main>Fixture</main>');
        $zip->close();
        return $archive;
    };
    $inspect = static fn(string $path) => (new ThemeCompatibilityInspector())->inspect($path, basename($path))['installable'];
    $installer->copyDirectory(dirname(__DIR__) . '/theme/default', $paths->themePath('default'));
    $first = 'window.firstTheme = true;';
    $second = 'window.secondTheme = true;';
    $zip = $package('daily', "<script>$first</script>");
    themePolicyCheck($inspect($zip) && $installer->install($zip, 'daily.zip') === 'daily', 'Compatible theme should stage without running its templates');
    $original = $header($page());
    $preview = $controller()->preview('daily', 'page');
    themePolicyCheck(!str_contains($original, $hash($first)) && str_contains($header($preview, '/admin/themes/preview/daily'), $hash($first)), 'Only preview may use the candidate hash');
    themePolicyCheck($activate('daily')->status() === 302, 'Activate the compatible theme');
    $live = $header($page());
    themePolicyCheck(str_contains($live, $hash($first)) && !str_contains($live, $hash('userInput()')), 'Only trusted template code receives a hash');
    themePolicyCheck(!str_contains($header(Response::html('<p>Admin</p>'), '/admin/themes'), $hash($first)), 'No public permission on Admin');
    $installer->install($package('daily', "<script>$second</script>", '1.1.0'), 'daily.zip');
    $updated = $header($page());
    themePolicyCheck(str_contains($updated, $hash($second)) && !str_contains($updated, $hash($first)), 'Update replaces prior grants');
    $unknown = 'https://cdn.vendor.example/v2/carousel.js';
    $base = '<html><head></head><body><script src="' . $unknown . '"></script></body></html>';
    $template = $paths->themePath('daily/layouts/base.php');
    $previous = $files->read($template);
    $edit = static fn(string $source) => $controller()->save(new Request('POST', '/admin/theme-templates/save', [], [
        'csrf_token'=>$csrf->token(), 'theme'=>'daily', 'template'=>'base', 'source'=>$source,
    ], []));
    themePolicyCheck($edit($base)->status() === 409 && $files->read($template) === $previous, 'New live permission must be approved before saving');
    $review = $manager->review('daily');
    themePolicyCheck(count($review['pending']) === 1 && !str_contains($header($page()), $unknown), 'Pending candidate does not change current policy');
    themePolicyCheck($manager->decide('daily', $review['pending'][0]['id'], true), 'Approve the reviewed dependency');
    themePolicyCheck($edit($base)->status() === 303 && str_contains($header($page()), $unknown), 'Approval enables the matching template change');
    $snapshot = basename(glob($paths->dataPath('versions/theme/daily/base/*.php'))[0]);
    $restore = $controller()->restore(new Request('POST', '/admin/theme-templates/restore', [], [
        'csrf_token'=>$csrf->token(), 'theme'=>'daily', 'template'=>'base', 'snapshot'=>$snapshot,
    ], []));
    themePolicyCheck($restore->status() === 302 && $files->read($template) === $previous && !str_contains($header($page()), $unknown), 'Restore removes obsolete permission');
    $other = $package('other', '<script src="'.$unknown.'"></script>');
    themePolicyCheck($inspect($other) && $installer->install($other, 'other.zip') === 'other', 'Install inactive to review new permission');
    themePolicyCheck($activate('other')->status() === 409 && Config::load($root)->site()['theme'] === 'daily', 'A second theme cannot inherit permission');
    $bad = $package('daily', '<button onclick="run()">Test</button>', '1.2.0');
    themePolicyCheck(!$inspect($bad), 'Legacy handlers require migration');
    try { $installer->install($bad, 'daily.zip'); $blocked = false; } catch (RuntimeException) { $blocked = true; }
    themePolicyCheck($blocked && $files->read($template) === $previous, 'Blocked update leaves current files intact');
    $future = $package('daily', '', '2.0.0', ['compatibility'=>['press'=>['min'=>'99.0.0','max_exclusive'=>'100.0.0']]]);
    try { $installer->install($future, 'future.zip'); $blocked = false; } catch (RuntimeException) { $blocked = true; }
    themePolicyCheck($blocked && $files->read($template) === $previous, 'An unsupported package cannot replace the working theme');
    $bad = $package('invalid', '', '1.0.0', ['security'=>['schema'=>1, 'dependencies'=>[['type'=>'script', 'source'=>'*']]]]);
    themePolicyCheck(!$inspect($bad), 'Manifest cannot grant unrestricted access');
    $journal = $paths->dataPath('locks/theme-publication.json');
    $token = bin2hex(random_bytes(8));
    $files->writeJson($journal, ['slug'=>'daily', 'token'=>$token]);
    rename($paths->themePath('daily'), $paths->themePath('.rollback-daily-'.$token));
    $read = static fn() => (new App($root))->handle(new Request('GET','/blog',[],[],['HTTP_HOST'=>'site.example','HTTPS'=>'on']));
    $response = $read();
    themePolicyCheck(!file_exists($journal) && $files->read($template) === $previous && str_contains($response->headers()['Content-Security-Policy'] ?? '', $hash($second)), 'Recover interrupted package replacement with matching policy before rendering');
    $optional = $package('optional', '<script src="'.$unknown.'"></script>', '1.0.0', ['security'=>['schema'=>1, 'dependencies'=>[
        ['type'=>'script', 'source'=>$unknown, 'component'=>'layouts/base.php', 'purpose'=>'Optional carousel', 'required'=>false],
    ]]]);
    themePolicyCheck($inspect($optional) && $installer->install($optional, 'optional.zip') === 'optional' && $activate('optional')->status() === 302, 'Optional requests should not prevent activation');
    themePolicyCheck($manager->summary()['pending_count'] === 1 && !str_contains($header($page()), $unknown), 'Optional requests stay disabled pending consent');
    (new UifThemeKit())->writeZip(UifThemeKit::starter(), "$root/generated.zip");
    themePolicyCheck($inspect("$root/generated.zip") && $installer->install("$root/generated.zip", 'generated.zip') === 'consultancy'
        && $activate('consultancy')->status() === 302 && $manager->summary()['theme'] === 'consultancy', 'Generated kit packages use the same activation and policy flow');
    themePolicyCheck($activate('default')->status() === 302 && !str_contains($header($page()), $hash($second)), 'Switch removes previous hash');
    echo "Theme CSP upload, preview, activation, consent, edit, restore and interrupted update passed.\n";
} finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || $item->isFile()) unlink($item->getPathname());
        else rmdir($item->getPathname());
    }
    rmdir($root);
}
