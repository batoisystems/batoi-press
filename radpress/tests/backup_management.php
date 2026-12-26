<?php
declare(strict_types=1);

use Batoi\Press\Core\{FileStore, Paths};
use Batoi\Press\Update\{BackupManager, BackupService, ReleaseSignature, UpdateRunner, UpdateStorage};

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';

function retentionCheck(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

if (!\Batoi\Press\Update\BackupArchive::available() || !function_exists('sodium_crypto_sign_keypair')) {
    echo "Signed upgrade retention checks require PHP ZIP and Sodium.\n";
    exit;
}

$root = sys_get_temp_dir() . '/press-backup-management-' . bin2hex(random_bytes(8));
retentionCheck(mkdir($root, 0700), 'Cannot prepare isolated upgrade fixture.');
try {
    $store = new FileStore();
    $config = ['public_root'=>'public_html', 'config'=>'radpress/config', 'content'=>'radpress/content',
        'theme'=>'radpress/theme', 'app'=>'radpress/app', 'data'=>'radpress/data'];
    $paths = new Paths($root, $config);
    foreach (['app', 'content', 'theme', 'data/tmp', 'data/cache', 'data/log', 'data/sessions'] as $dir) {
        mkdir($root . '/radpress/' . $dir, 0700, true);
    }
    $store->writeJson($paths->configPath('paths.json'), $config);
    $store->writeJson($paths->configPath('site.json'), ['theme'=>'default', 'base_url'=>'https://example.org', 'name'=>'Retention test']);
    $store->writeJson($paths->configPath('security.json'), ['session_name'=>'fixture']);
    $store->writeJson($paths->themePath('default/theme.json'), ['slug'=>'default', 'name'=>'Test site']);
    foreach (['public_html/index.php', 'public_html/admin.php', 'radpress/autoload.php'] as $file) {
        $store->write($root . '/' . $file, '<?php // fixture');
    }
    $store->write($paths->contentPath('pages/home/body.html'), 'Retain this content');
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $keys = ['fixture'=>base64_encode(sodium_crypto_sign_publickey($pair))];
    $settings = static fn (string $version): array => ['current_version'=>$version, 'require_signed_packages'=>true, 'release_public_keys'=>$keys];
    $store->writeJson($paths->configPath('update.json'), $settings('4.19.0'));
    $runner = new UpdateRunner($paths);
    $service = new BackupService($paths);
    $maker = new BackupManager($paths);

    $package = static function (string $version, bool $signed = true) use ($paths, $settings, $secret): string {
        $path = $paths->dataPath('tmp/update-package-20260101-000000-' . bin2hex(random_bytes(4)) . '.zip');
        $files = ['README.md'=>'Press ' . $version, 'radpress/config/update.json'=>json_encode($settings($version), JSON_THROW_ON_ERROR)];
        $manifest = ['name'=>'Batoi Press', 'version'=>$version, 'files'=>[]];
        $zip = new ZipArchive();
        retentionCheck($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot prepare test archive.');
        foreach ($files as $file => $body) {
            $manifest['files'][] = ['path'=>$file, 'sha256'=>hash('sha256', $body)];
            $zip->addFromString($file, $body);
        }
        if ($signed) $manifest = ReleaseSignature::sign($manifest, $secret, 'fixture', 'package-manifest');
        $zip->addFromString('release.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        retentionCheck($zip->close(), 'Cannot finalize test archive.');
        return $path;
    };
    $stage = static function (string $zip) use ($runner): string {
        $result = $runner->stage($zip, hash_file('sha256', $zip));
        retentionCheck($result['ok'], 'Staging failed. ' . ($result['error'] ?? ''));
        return $result['stage_dir'];
    };
    $upgrade = static function (string $zip) use ($stage, $runner, $paths): string {
        $dir = $stage($zip);
        $result = $runner->apply($dir, ['DOCUMENT_ROOT'=>$paths->publicPath(), 'HTTP_HOST'=>'example.org']);
        retentionCheck($result['ok'] && $result['health_check']['ok'], 'Signed update failed. ' . ($result['error'] ?? ''));
        retentionCheck(!is_dir($dir) && is_file($result['backup']), 'Successful upgrade must remove the applied stage and retain its rollback archive.');
        return $result['backup'];
    };
    $aged = static function (string $kind, int $days) use ($maker): string {
        $result = $maker->create($kind === 'legacy' ? 'pre_update' : $kind);
        retentionCheck($result['ok'], 'Cannot prepare historical rollback archive.');
        $file = $result['path'];
        $zip = new ZipArchive();
        retentionCheck($zip->open($file) === true, 'Invalid archive.');
        $meta = json_decode($zip->getFromName('backup-manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        $meta['created_at'] = gmdate(DATE_ATOM, time() - $days * 86400);
        if ($kind === 'legacy') unset($meta['kind']);
        $zip->addFromString('backup-manifest.json', json_encode($meta, JSON_THROW_ON_ERROR));
        retentionCheck($zip->close(), 'Unable to age test archive.');
        if ($kind !== 'legacy') return $file;
        $legacy = dirname($file) . '/batoi-press-backup-20210101-000000.zip';
        retentionCheck(rename($file, $legacy), 'Cannot prepare legacy name.');
        return $legacy;
    };

    $eligible = $aged('pre_update', 45);
    $pinned = $aged('pre_update', 44);
    $manual = $aged('manual', 60);
    $safety = $aged('pre_restore', 60);
    $legacy = $aged('legacy', 90);
    $young = $aged('pre_update', 10);
    $foreign = $paths->dataPath('backups/custom.zip');
    $store->write($foreign, 'Other backup');
    $snapshot = $service->inventory();
    retentionCheck($snapshot['policy'] === ['enabled'=>false, 'keep'=>2, 'days'=>30], 'Unexpected default retention.');
    $byName = array_column($snapshot['backups'], null, 'name');
    retentionCheck(!$byName['custom.zip']['managed'] && $byName[basename($legacy)]['kind'] === 'legacy', 'Unknown and old archives should be distinguished.');
    retentionCheck(!$service->preview('delete', [$byName['custom.zip']['id']])['ok'], 'A foreign ZIP must remain unmanaged.');
    $pinnedId = $byName[basename($pinned)]['id'];
    retentionCheck($service->protect($pinnedId, true)['ok'], 'Unable to protect a recognized archive.');
    retentionCheck(!$service->preview('delete', [$pinnedId])['ok'], 'A protected backup cannot be selected for deletion.');
    foreach ([[0, 30], [51, 30], [2, 0], [2, 3651]] as [$keep, $days]) {
        retentionCheck(!$service->setPolicy(true, $keep, $days)['ok'], 'Out-of-range retention accepted.');
    }
    $firstZip = $package('4.20.0');
    $firstBackup = $upgrade($firstZip);
    retentionCheck(is_file($eligible) && $service->inventory()['eligible_count'] === 1, 'Disabled retention must leave eligible files untouched.');

    $review = $service->preview('cleanup');
    retentionCheck($review['ok'] && $review['count'] === 1 && $review['bytes'] === filesize($eligible), 'Review must count only eligible archives.');
    $busy = $runner->withUpdateLock(static fn (): array => $service->execute('cleanup', [], $review['token']));
    retentionCheck(!$busy['ok'] && is_file($eligible), 'Cleanup must respect the installation update lock.');
    retentionCheck($service->setPolicy(true, 2, 30)['ok'] && is_file($eligible), 'Saving a policy must not delete files.');
    retentionCheck(!$service->execute('cleanup', [], $review['token'])['ok'] && is_file($eligible), 'Stale policy confirmation was accepted.');
    $currentZip = $package('4.20.1');
    $secondBackup = $upgrade($currentZip);
    retentionCheck(!file_exists($eligible), 'Successful opt-in upgrade did not prune the old automatic backup.');
    foreach ([$pinned, $manual, $safety, $legacy, $young, $foreign, $firstBackup, $secondBackup] as $keep) {
        retentionCheck(is_file($keep), 'A protected or excluded recovery point was lost.');
    }
    $remaining = $service->inventory();
    retentionCheck(count(array_filter($remaining['backups'], static fn (array $row) => $row['retained'])) === 2
        && $remaining['eligible_count'] === 0, 'Keep the latest two and all younger rollback copies.');
    retentionCheck(str_contains($store->read($paths->dataPath('log/audit.jsonl')), 'backup.retention'), 'Automatic cleanup was not audited.');

    $pendingZip = $package('4.21.0');
    $pending = $stage($pendingZip);
    $oldStage = $stage($firstZip);
    $freshStage = $stage($currentZip);
    $changedStage = $stage($firstZip);
    $store->write($changedStage . '/README.md', 'Modified file');
    $foreignStage = $stage($firstZip);
    $store->write($foreignStage . '/customer-file.txt', 'Keep this');
    $customized = $stage($firstZip);
    $store->write($customized . '/radpress/config/site.json', '{"name":"Local settings"}');
    $extraDefault = $package('4.19.0');
    $zip = new ZipArchive();
    retentionCheck($zip->open($extraDefault) === true, 'Default file fixture missing.');
    $zip->addFromString('public_html/.htaccess', 'Custom rules');
    $zip->close();
    $untrusted = $package('4.19.0', false);
    $mixed = $package('4.19.0');
    $zip = new ZipArchive();
    retentionCheck($zip->open($mixed) === true, 'Mixed archive fixture missing.');
    $zip->addFromString('customer-file.txt', 'Keep this');
    $zip->close();
    $altered = $package('4.19.0');
    retentionCheck($zip->open($altered) === true, 'Modified archive fixture missing.');
    $zip->addFromString('README.md', 'Modified file');
    $zip->close();
    $oversized = $package('4.19.0');
    retentionCheck($zip->open($oversized) === true, 'Large manifest fixture missing.');
    $zip->addFromString('release.json', $zip->getFromName('release.json') . str_repeat(' ', 2097152));
    $zip->close();
    $notPress = $paths->dataPath('tmp/custom-upload.zip');
    copy($firstZip, $notPress);
    $oldTime = time() - 2 * 86400;
    $protected = [$pendingZip, $pending, $changedStage, $foreignStage, $untrusted, $mixed, $altered, $oversized,
        $notPress, $customized, $extraDefault];
    foreach (array_merge($protected, [$firstZip, $oldStage]) as $item) touch($item, $oldTime);
    clearstatcache();
    $storage = new UpdateStorage($paths);
    $names = array_column($storage->candidates(true), 'name');
    $expected = [basename($firstZip), basename($oldStage)];
    sort($names);
    sort($expected);
    retentionCheck($names === $expected, 'Review must exclude newer, recent, altered, unsigned and mixed packages.');
    $review = $service->preview('temporary');
    retentionCheck($review['ok'] && $review['count'] === 2 && file_exists($firstZip) && is_dir($oldStage), 'Preview must be read-only.');
    retentionCheck(!$service->preview('temporary', [$pinnedId])['ok']
        && !$service->execute('temporary', [], '')['ok'] && is_file($firstZip), 'Temporary cleanup requires the reviewed plan.');
    touch($firstZip);
    clearstatcache();
    retentionCheck(!$service->execute('temporary', [], $review['token'])['ok'] && is_dir($oldStage), 'A recent package invalidates the review.');
    touch($firstZip, $oldTime);
    clearstatcache();
    $review = $service->preview('temporary');
    $removed = $service->execute('temporary', [], $review['token']);
    retentionCheck($removed['ok'] && $removed['count'] === 2 && $removed['bytes'] === $review['bytes']
        && !file_exists($firstZip) && !is_dir($oldStage), 'Only approved obsolete update files should be removed.');
    foreach (array_merge($protected, [$currentZip, $freshStage]) as $keep) retentionCheck(file_exists($keep), 'Unapproved file removed.');
    retentionCheck($store->read($paths->contentPath('pages/home/body.html')) === 'Retain this content', 'Website content changed.');

    // A valid ZIP can contain unusable configuration. Verify recovery of the pre-restore state.
    $original = $store->read($paths->configPath('security.json'));
    $store->write($paths->configPath('security.json'), 'invalid JSON');
    $broken = $service->create();
    $store->write($paths->configPath('security.json'), $original);
    $store->write($paths->contentPath('pages/home/body.html'), 'Current home');
    $review = $service->preview('restore', [$broken['id']]);
    $failed = $service->execute('restore', [$broken['id']], $review['token']);
    retentionCheck(!$failed['ok'] && str_contains($failed['error'], 'safety backup was restored')
        && $store->read($paths->configPath('security.json')) === $original
        && $store->read($paths->contentPath('pages/home/body.html')) === 'Current home'
        && !file_exists($paths->dataPath('maintenance.json')), 'Failed health checks must recover the safety copy.');
    echo "Signed upgrades, retention, lock, protection and obsolete update cleanup checks passed.\n";
} finally {
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($tree as $item) {
        if ($item->isLink() || !$item->isDir()) unlink($item->getPathname());
        else rmdir($item->getPathname());
    }
    rmdir($root);
}
