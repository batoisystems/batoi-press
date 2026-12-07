<?php
declare(strict_types=1);

use Batoi\Press\Admin\ThemeTemplateController;
use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Application\ThemeDeployment;
use Batoi\Press\Content\WebsiteDocumentStore;
use Batoi\Press\Core\{AuditLog, Config, FileStore, ThemeInstaller};
use Batoi\Press\Security\{Csrf, Session};

require dirname(__DIR__) . '/autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require_once dirname(__DIR__) . '/helpers/' . $helper . '.php';

if (!class_exists(ZipArchive::class) || !function_exists('sodium_crypto_sign_keypair')) {
    echo "Theme deployment checks skipped: PHP Zip and Sodium are required\n";
    exit(0);
}

$root = sys_get_temp_dir() . '/batoi-theme-deployment-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$files = new FileStore();
$slug = 'press-deploy-fixture-1';
$archive = $root . '/theme.zip';
$signature = $root . '/signature.json';
$site = ['theme' => 'default', 'name' => 'Example Chamber', 'base_url' => 'https://example.org/subsite', 'brand_display' => 'text'];
try {
    $files->writeJson($root . '/radpress/config/paths.json', [
        'config' => 'radpress/config', 'theme' => 'radpress/theme', 'data' => 'radpress/data',
        'content' => 'radpress/content', 'public_root' => 'public_html',
    ]);
    $files->writeJson($root . '/radpress/config/site.json', $site);
    $config = Config::load($root);
    $paths = $config->paths();
    $installer = new ThemeInstaller($paths, $files);
    $installer->copyDirectory(dirname(__DIR__) . '/theme/default', $paths->themePath('default'));
    $files->write($paths->contentPath('pages/placeholder.json'), '{}');
    $zip = new ZipArchive();
    checkDeployment($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Create fixture ZIP');
    $zip->addFromString('theme.json', json_encode(['schema' => 1, 'slug' => $slug, 'name' => 'Deployment Fixture',
        'version' => '1.0.0', 'author' => 'Test', 'supports' => ['pages', 'posts', 'menus']], JSON_THROW_ON_ERROR));
    $zip->addFromString('layouts/base.php', '<!doctype html><html><head></head><body><?php echo $content; ?></body></html>');
    foreach (['page','post','blog','archive','404'] as $layout) {
        $zip->addFromString('layouts/' . $layout . '.php', '<main>Signed ' . $layout . ' fixture</main>');
    }
    $zip->close();

    $keyPair = sodium_crypto_sign_keypair();
    $now = time();
    $trust = ['workspace_uid' => 'test-workspace', 'app_uid' => 'test-app', 'keys' => ['test-key' => [
        'status' => 'active', 'public_key' => encodeDeployment(sodium_crypto_sign_publickey($keyPair)),
        'not_before' => gmdate(DATE_ATOM, $now - 3600), 'not_after' => gmdate(DATE_ATOM, $now + 3600),
    ]]];
    $files->writeJson($paths->configPath('theme-deployment.json'), $trust);
    $payload = ['schema' => 'batoi-press-theme-result-signature/v1', 'alg' => 'EdDSA', 'kid' => 'test-key',
        'conversion_uid' => 'test-conversion', 'workspace_uid' => 'test-workspace', 'app_uid' => 'test-app',
        'source_sha256' => str_repeat('a', 64), 'compatibility_report_sha256' => str_repeat('b', 64),
        'artifact_sha256' => hash_file('sha256', $archive), 'artifact_size' => filesize($archive),
        'converter_contract_version' => 'press-theme-converter-1', 'press_contract_version' => 'press-theme-1+theme-schema-1',
        'uif_theme_kit_version' => '1.0.0', 'gate_set_sha256' => str_repeat('c', 64), 'approval_uid' => 'test-approval',
        'issued_at' => gmdate(DATE_ATOM, $now - 60), 'expires_at' => gmdate(DATE_ATOM, $now + 60),
        'nonce' => encodeDeployment(random_bytes(16))];
    $envelope = signDeployment($payload, $keyPair);
    $files->writeJson($signature, $envelope);
    $deployment = new ThemeDeployment($config);
    $store = new WebsiteDocumentStore($paths);
    $withWrongApp = signDeployment(array_replace($payload, ['app_uid' => 'different-app']), $keyPair);
    $files->writeJson($signature, $withWrongApp);
    rejectDeployment(fn () => $deployment->stage($archive, $signature), 'workspace and app');
    $expired = signDeployment(array_replace($payload, ['expires_at' => gmdate(DATE_ATOM, $now - 30)]), $keyPair);
    $files->writeJson($signature, $expired);
    rejectDeployment(fn () => $deployment->stage($archive, $signature), 'expired');
    $files->writeJson($signature, signDeployment($payload, sodium_crypto_sign_keypair()));
    rejectDeployment(fn () => $deployment->stage($archive, $signature), 'verification failed');
    $files->writeJson($signature, $envelope);
    $files->write($root . '/altered.zip', file_get_contents($archive) . 'changed');
    rejectDeployment(fn () => $deployment->stage($root . '/altered.zip', $signature), 'digest');
    rejectDeployment(fn () => $installer->install($archive, 'theme.zip'), 'Signed deployments');
    checkDeployment(!is_dir($paths->themePath($slug)), 'Rejected artifacts must never install');

    $missingActive = array_replace($site, ['theme' => $slug]);
    $store->commit('site', $missingActive, ContentRevision::for($site));
    rejectDeployment(fn () => $deployment->stage($archive, $signature), 'missing active theme slug');
    checkDeployment(!is_dir($paths->themePath($slug)), 'Staging must never implicitly restore an active slug');
    $store->commit('site', $site, ContentRevision::for($missingActive));
    $files->write($root . '/radpress/autoload.php', '<?php require ' . var_export(dirname(__DIR__) . '/autoload.php', true) . ';');
    $cli = $root . '/radpress/updates/deploy-theme.php';
    $files->write($cli, $files->read(dirname(__DIR__) . '/updates/deploy-theme.php'));
    $process = proc_open([PHP_BINARY, $cli, 'stage', $archive, $signature], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    checkDeployment(is_resource($process), 'Launch deployment CLI');
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    checkDeployment(proc_close($process) === 0, 'Stage approved artifact through CLI: ' . $stderr);
    $staged = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    checkDeployment($staged === ['staged' => $slug, 'preview_path' => '/subsite/admin/themes/preview/' . $slug . '?layout=home'], 'CLI preview uses the configured subdirectory');
    checkDeployment(str_contains($files->read($paths->dataPath('log/audit.jsonl')), 'theme.deployment.stage'), 'CLI stage records an audit entry');
    checkDeployment($deployment->stage($archive, $signature) === $slug, 'Repeated staging is safe');
    checkDeployment($store->read('site') === $site, 'Staging preserves active theme and settings');

    $controller = new ThemeTemplateController($config, $files, new Csrf(new Session('press_deployment_test', $paths->dataPath('sessions'))),
        new AuditLog($paths, $files), ['username' => 'owner', 'role' => 'owner']);
    $preview = $controller->preview($slug, 'blog');
    checkDeployment($preview->status() === 200 && str_contains($preview->content(), 'Signed blog fixture'), 'Preview renders the staged Blog Layout');
    checkDeployment($controller->edit($slug . '/blog')->status() === 409, 'Signed theme is protected from browser editing');

    $revoked = $trust;
    $revoked['keys']['test-key']['status'] = 'revoked';
    $files->writeJson($paths->configPath('theme-deployment.json'), $revoked);
    rejectDeployment(fn () => $deployment->activate($slug), 'lifetime or scope');
    checkDeployment($controller->preview($slug, 'blog')->status() === 409, 'Revoked staged signature is refused by preview');
    $files->writeJson($paths->configPath('theme-deployment.json'), $trust);

    $layoutPath = $paths->themePath($slug . '/layouts/blog.php');
    $original = file_get_contents($layoutPath);
    $files->write($layoutPath, '<main>Changed</main>');
    checkDeployment($controller->preview($slug, 'blog')->status() === 409, 'Preview refuses altered staged files');
    rejectDeployment(fn () => $deployment->activate($slug), 'differ from the signed deployment');
    checkDeployment($store->read('site') === $site, 'Failed activation preserves the site');
    $files->write($layoutPath, $original);

    checkDeployment($deployment->activate($slug)['previous'] === 'default', 'Activation records previous theme');
    checkDeployment($store->read('site') === array_replace($site, ['theme' => $slug]), 'Activation changes only theme selection');
    checkDeployment($deployment->activate($slug)['changed'] === false, 'Repeated activation preserves rollback');
    rejectDeployment(fn () => $deployment->rollback('press-deploy-fixture-2'), 'currently active');
    checkDeployment($deployment->rollback($slug)['active'] === 'default', 'Rollback reselects previous theme');
    checkDeployment($store->read('site') === $site && is_file($layoutPath), 'Rollback preserves settings and staged version');

    // Directly authored themes use a separate offline signing key.
    $seedFile = $root . '/offline.seed';
    $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $files->write($seedFile, encodeDeployment($seed));
    chmod($seedFile, 0600);
    $trust['keys']['native-key'] = array_replace($trust['keys']['test-key'], [
        'source' => 'native', 'public_key' => encodeDeployment(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))),
    ]);
    $files->writeJson($paths->configPath('theme-deployment.json'), $trust);
    $nativeSlug = 'press-deploy-fixture-2';
    $nativeArchive = $root . '/native.zip';
    copy($archive, $nativeArchive);
    checkDeployment($zip->open($nativeArchive) === true, 'Open native fixture ZIP');
    $manifest = json_decode($zip->getFromName('theme.json'), true, 16, JSON_THROW_ON_ERROR);
    $manifest['slug'] = $nativeSlug;
    $zip->addFromString('theme.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $zip->close();
    rejectDeployment(fn () => $deployment->signNative($nativeArchive, 'test-key', $seedFile), 'lifetime or scope');
    $files->writeJson($signature, $deployment->signNative($nativeArchive, 'native-key', $seedFile));
    checkDeployment($deployment->stage($nativeArchive, $signature) === $nativeSlug, 'Stage the offline-signed native ZIP');
    checkDeployment($deployment->activate($nativeSlug)['active'] === $nativeSlug, 'Activate the native theme');
    checkDeployment($deployment->rollback($nativeSlug)['active'] === 'default', 'Roll back the native theme');

    $deployment->activate($slug);
    $deployment->activate($nativeSlug);
    $receiptPath = $paths->themePath($slug . '/' . ThemeInstaller::RECEIPT);
    $receipt = $files->readJson($receiptPath);
    $receipt['envelope'] = $expired;
    $files->writeJson($receiptPath, $receipt);
    $revoked = $trust;
    $revoked['keys']['test-key']['status'] = 'revoked';
    $files->writeJson($paths->configPath('theme-deployment.json'), $revoked);
    rejectDeployment(fn () => $deployment->rollback($nativeSlug), 'lifetime or scope');
    $files->writeJson($paths->configPath('theme-deployment.json'), $trust);
    checkDeployment($deployment->rollback($nativeSlug)['active'] === $slug, 'Rollback can restore a trusted prior deployment after expiry');
    $deployment->rollback($slug);
    rejectDeployment(fn () => $deployment->activate($slug), 'expired');
    $files->writeJson($signature, $envelope);
    checkDeployment($deployment->stage($archive, $signature) === $slug, 'Restaging the same verified artifact refreshes its receipt');
    checkDeployment($deployment->activate($slug)['active'] === $slug, 'Refreshed deployment can be activated');
    echo "Signed theme deployment checks passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($root);
}

function signDeployment(array $payload, string $keyPair): array
{
    ksort($payload, SORT_STRING);
    $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    return ['payload' => $payload, 'signature_encoding' => 'base64url', 'canonicalization' => 'RFC8785',
        'signed_value' => 'sha256(canonical_payload)',
        'signature' => encodeDeployment(sodium_crypto_sign_detached(hash('sha256', $canonical), sodium_crypto_sign_secretkey($keyPair)))];
}

function encodeDeployment(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function checkDeployment(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejectDeployment(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), $message)) return;
        throw $error;
    }
    throw new RuntimeException('Expected deployment rejection: ' . $message);
}
