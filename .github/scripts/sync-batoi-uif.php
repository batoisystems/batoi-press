<?php
declare(strict_types=1);

const UIF_REPOSITORY = 'batoisystems/batoi-uif';
const UIF_ASSETS = [
    'uif.css' => 'uif.css',
    'uif.iife.js' => 'uif.iife.js',
    'uif.esm.js' => 'uif.esm.js',
    'uif.life.js' => 'uif.iife.js',
    'uif-core.css' => 'uif.css',
    'uif-core.js' => 'uif.iife.js',
];

function runGh(array $arguments): string
{
    $process = proc_open(['gh', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) throw new RuntimeException('GitHub CLI is required to query the official UIF release.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0) throw new RuntimeException('The official Batoi UIF release could not be resolved or downloaded.');
    return (string)$output;
}

function readUifJson(string $path): array
{
    if (!is_file($path)) throw new RuntimeException("Missing UIF metadata: {$path}");
    return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function checkBundledUif(array $manifest, string $target): void
{
    $version = $manifest['version'] ?? '';
    if (!preg_match('/^\d+\.\d+\.\d+$/D', $version)
        || ($manifest['source'] ?? '') !== 'batoi-uif@' . $version
        || ($manifest['upstream_release'] ?? '') !== 'https://github.com/' . UIF_REPOSITORY . '/releases/tag/v' . $version) {
        throw new RuntimeException('Invalid bundled UIF release metadata.');
    }
    foreach (UIF_ASSETS as $name => $canonical) {
        $checksum = $manifest['sha256'][$canonical] ?? '';
        $file = $target . '/' . $name;
        if (!preg_match('/^[a-f0-9]{64}$/D', $checksum) || !is_file($file) || hash_file('sha256', $file) !== $checksum) {
            throw new RuntimeException("Bundled UIF checksum mismatch: {$name}");
        }
    }
}

function syncUif(string $version, array $manifest, string $metadata, string $target): void
{
    $stage = sys_get_temp_dir() . '/press-uif-' . bin2hex(random_bytes(8));
    if (!mkdir($stage, 0700)) throw new RuntimeException('Could not create a private UIF download directory.');
    $canonical = array_unique(UIF_ASSETS);
    try {
        $arguments = ['release', 'download', 'v' . $version, '--repo', UIF_REPOSITORY, '--dir', $stage, '--pattern', 'integrity.json'];
        foreach ($canonical as $file) array_push($arguments, '--pattern', $file);
        runGh($arguments);
        $integrity = readUifJson($stage . '/integrity.json');
        if (($integrity['version'] ?? null) !== $version) throw new RuntimeException('UIF integrity metadata is for another release.');

        $checksums = [];
        foreach ($canonical as $file) {
            $expected = $integrity['files'][$file] ?? [];
            $download = $stage . '/' . $file;
            if (!is_file($download) || filesize($download) !== ($expected['bytes'] ?? null)
                || hash_file('sha256', $download) !== ($expected['sha256'] ?? null)) {
                throw new RuntimeException("Official UIF asset failed verification: {$file}");
            }
            $checksums[$file] = $expected['sha256'];
        }
        foreach (UIF_ASSETS as $name => $file) {
            if (!copy($stage . '/' . $file, $target . '/' . $name)) throw new RuntimeException("Could not copy {$name}.");
        }
        $manifest['version'] = $version;
        $manifest['source'] = 'batoi-uif@' . $version;
        $manifest['upstream_release'] = 'https://github.com/' . UIF_REPOSITORY . '/releases/tag/v' . $version;
        $manifest['sha256'] = $checksums;
        checkBundledUif($manifest, $target);
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        if (file_put_contents($metadata, $encoded, LOCK_EX) !== strlen($encoded)) throw new RuntimeException('Could not save the UIF bundle manifest.');
    } finally {
        foreach (['integrity.json', ...$canonical] as $file) {
            if (is_file($stage . '/' . $file)) unlink($stage . '/' . $file);
        }
        rmdir($stage);
    }
}

try {
    $mode = $argv[1] ?? '--check';
    if (count($argv) > 2 || !in_array($mode, ['--check', '--check-latest', '--sync'], true)) {
        throw new InvalidArgumentException('Usage: php .github/scripts/sync-batoi-uif.php [--check | --check-latest | --sync]');
    }
    $root = dirname(__DIR__, 2);
    $metadata = $root . '/radpress/uif/manifest.json';
    $target = $root . '/public_html/assets/uif';
    $manifest = readUifJson($metadata);
    $version = $manifest['version'];
    if ($mode !== '--check') {
        $release = json_decode(runGh(['release', 'view', '--repo', UIF_REPOSITORY, '--json', 'tagName,isDraft,isPrerelease']), true, 512, JSON_THROW_ON_ERROR);
        if (($release['isDraft'] ?? true) || ($release['isPrerelease'] ?? true)
            || !preg_match('/^v(\d+\.\d+\.\d+)$/D', $release['tagName'] ?? '', $tag)) {
            throw new RuntimeException('GitHub did not return a stable Batoi UIF release.');
        }
        if ($mode === '--sync') {
            if (version_compare($version, $tag[1], '>')) throw new RuntimeException("Refusing to downgrade Batoi UIF from {$version} to {$tag[1]}.");
            syncUif($tag[1], $manifest, $metadata, $target);
            $manifest = readUifJson($metadata);
        } elseif ($version !== $tag[1]) {
            throw new RuntimeException("Bundled UIF {$version} differs from the latest stable release {$tag[1]}. Run the UIF sync command and review the update.");
        }
    }
    checkBundledUif($manifest, $target);
    echo 'Verified Batoi UIF ' . $manifest['version'] . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
