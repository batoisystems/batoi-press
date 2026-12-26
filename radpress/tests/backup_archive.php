<?php
declare(strict_types=1);

use Batoi\Press\Core\{FileStore, Paths};
use Batoi\Press\Update\{BackupArchive, BackupManager, RollbackManager};

require dirname(__DIR__) . '/autoload.php';

function archiveCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-archive-' . bin2hex(random_bytes(8));
$paths = new Paths($root, ['public_root'=>'public_html', 'app'=>'radpress/app', 'config'=>'radpress/config',
    'content'=>'radpress/content', 'theme'=>'radpress/theme', 'data'=>'radpress/data']);
$archive = new BackupArchive($paths);
$manager = new BackupManager($paths);
$recovery = new RollbackManager($paths);
if (!BackupArchive::available()) {
    archiveCheck(!$manager->create()['ok'] && !$archive->inspect('missing')['ok'] && !$recovery->restore('missing')['ok'],
        'No ZIP support must disable archive operations.');
    echo "Archive operations unavailable without ZIP support as expected.\n";
    return;
}

$files = new FileStore();
mkdir($root, 0700);
try {
    $files->writeJson($paths->configPath('update.json'), ['current_version'=>'4.19.0']);
    $files->writeJson($paths->configPath('site.json'), ['name'=>'Original']);
    $files->write($paths->publicPath('index.php'), '<?php // Original');
    $files->write($paths->contentPath('media/empty'), '');
    $files->write($paths->contentPath('pages/body.html'), 'before');
    $files->write($paths->dataPath('log/test.log'), 'excluded');
    $files->write($paths->dataPath('security/site.key'), 'excluded');
    $files->write($paths->dataPath('backups/unrelated.zip'), 'other backup');
    $link = $paths->contentPath('media/link');
    symlink($paths->dataPath('security/site.key'), $link);

    $manual = $manager->create();
    archiveCheck($manual['ok'] && $manual['skipped_links'] === 1 && $manual['kind'] === 'manual'
        && $manual['version'] === '4.19.0' && (fileperms($manual['path']) & 0777) === 0600, 'Private manual backup.');
    $zip = new ZipArchive();
    archiveCheck($zip->open($manual['path'], ZipArchive::RDONLY) === true, 'Open backup.');
    for ($i = 0; $i < $zip->numFiles; ++$i) {
        $name = $zip->getNameIndex($i);
        archiveCheck(!str_starts_with($name, 'radpress/data/') && $name !== 'radpress/content/media/link', 'Private and linked files excluded.');
    }
    $manifest = json_decode($zip->getFromName('backup-manifest.json'), true);
    $zip->close();
    foreach (['pre_update','pre_restore'] as $kind) {
        $created = $manager->create($kind);
        archiveCheck($created['ok'] && $archive->inspect($created['path'], true)['kind'] === $kind, 'Correct backup origin.');
    }
    archiveCheck(!$manager->create('other')['ok'], 'Unrecognized origins rejected.');

    $target = $paths->contentPath('pages/body.html');
    $files->write($target, 'changed');
    $files->write($paths->publicPath('index.php'), '<?php // Changed');
    chmod($paths->publicPath('index.php'), 0600);
    unlink($paths->contentPath('media/empty'));
    $restore = $recovery->restore($manual['path']);
    archiveCheck($restore['ok'] && $restore['restored_files'] === 3 && $files->read($target) === 'before'
        && filesize($paths->contentPath('media/empty')) === 0 && (fileperms($paths->publicPath('index.php')) & 0777) === 0600,
        'Restore changed and missing files without widening restricted permissions.');

    // Earlier releases used both timestamp-only names and timestamps with a random suffix.
    unset($manifest['kind'], $manifest['skipped_links']);
    $make = static function (string $path, array $entries, array $meta) use ($zip): void {
        archiveCheck($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Open archive fixture.');
        $zip->addFromString('backup-manifest.json', json_encode($meta, JSON_THROW_ON_ERROR));
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $zip->close();
    };
    $legacy = $paths->dataPath('backups/batoi-press-backup-20261015-180504.zip');
    $entries = ['radpress/config/update.json'=>'{"current_version":"4.17.3"}',
        'public_html/index.php'=>'old public entry', 'radpress/content/pages/body.html'=>'older body'];
    $make($legacy, $entries, $manifest);
    $verified = $archive->inspect($legacy, true);
    archiveCheck($verified['kind'] === 'legacy' && $verified['skipped_links'] === 0 && $recovery->restore($legacy)['ok']
        && $files->read($target) === 'older body', 'Earlier Press ZIPs remain usable.');
    $files->write($paths->publicPath('index.php'), 'keep current');
    $files->write($target, 'keep content');
    $safe = static function (string $path) use ($paths, $files, $recovery): void {
        archiveCheck(!$recovery->restore($path)['ok'] && $files->read($paths->publicPath('index.php')) === 'keep current'
            && !glob($paths->dataPath('backups/.restore-*')), 'Rejected rollback must not leave partial changes or staging.');
    };
    $safe($paths->dataPath('backups/unrelated.zip'));
    $outside = $root . '/' . basename($legacy);
    copy($legacy, $outside);
    $safe($outside);
    $bad = $paths->dataPath('backups/batoi-press-backup-20261015-180504-abcdef.zip');
    symlink($legacy, $bad);
    $safe($bad);
    unlink($bad);
    link($legacy, $bad);
    $safe($bad);
    unlink($bad);
    symlink($paths->dataPath('security/site.key'), $paths->publicPath('other'));
    archiveCheck(!$manager->create()['ok'], 'Runtime links prevent capture.');
    unlink($paths->publicPath('other'));

    $saved = $root . '/saved-pages';
    rename(dirname($target), $saved);
    symlink($saved, dirname($target));
    $safe($legacy);
    unlink(dirname($target));
    rename($saved, dirname($target));
    link($target, $root . '/hard-link');
    $safe($legacy);
    unlink($root . '/hard-link');
    archiveCheck($files->read($target) === 'keep content', 'Never overwrite a link target.');

    foreach (['../sample.txt','radpress/content/../outside','/public_html/x','radpress/core\\x',
        'radpress/data/log/test.log','radpress/data/backups/copied.zip','radpress/content/pages/BODY.HTML',
        'radpress/content/pages/body.html/nested','radpress/content/pages'] as $entry) {
        $make($bad, $entries + [$entry=>'unused'], $manifest);
        archiveCheck(!$archive->inspect($bad)['ok'], 'Untrusted entry is not managed.');
        $safe($bad);
    }
    $make($bad, $entries, ['paths'=>['radpress/data']] + $manifest);
    $safe($bad);
    $make($bad, $entries, ['created_at'=>'2026-02-31T10:00:00Z'] + $manifest);
    $safe($bad);
    // An overlong destination filename forces a later rename failure. Earlier replacements must be reversed.
    $make($bad, $entries + ['radpress/content/' . str_repeat('x', 300)=>'unused'], $manifest);
    $safe($bad);
    archiveCheck($files->read($target) === 'keep content', 'Earlier installed files reversed on a write failure.');
    $make($bad, $entries, $manifest);
    $zip->open($bad);
    $zip->setExternalAttributesName('radpress/content/pages/body.html', ZipArchive::OPSYS_UNIX, 0120777 << 16);
    $zip->close();
    $safe($bad);
    $make($bad, $entries, $manifest);
    $bytes = str_replace('older body', 'other body', $files->read($bad), $count);
    archiveCheck($count === 1, 'Fixture must change exactly one stored entry.');
    $files->write($bad, $bytes);
    archiveCheck(!$archive->inspect($bad, true)['ok'], 'A damaged entry must fail streamed verification.');
    $safe($bad);
    archiveCheck($files->read($target) === 'keep content', 'Damaged entries cannot be restored.');

    // Use a sparse media file to exercise streaming beyond the health report's inspection budget.
    $large = $paths->contentPath('media/large.bin');
    $handle = fopen($large, 'xb');
    archiveCheck($handle && ftruncate($handle, 65 * 1048576) && fclose($handle), 'Large media fixture.');
    $largeBackup = $manager->create();
    archiveCheck($largeBackup['ok'] && $largeBackup['expanded_bytes'] > 65 * 1048576, 'Large backup verified in chunks.');
    $files->write($large, 'short');
    archiveCheck($recovery->restore($largeBackup['path'])['ok'] && filesize($large) === 65 * 1048576, 'Large media restored in chunks.');

    echo "Backup ZIP verification, streaming, safe recovery and legacy checks passed.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if (!$entry->isLink() && $entry->isDir()) rmdir($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($root);
}
