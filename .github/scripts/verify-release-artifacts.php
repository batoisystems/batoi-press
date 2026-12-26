<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/radpress/autoload.php';

$root = dirname(__DIR__, 2);
$version = readCurrentVersion($root);
$zipPath = optionValue($argv, '--zip') ?? $root . '/dist/batoi-press-' . $version . '.zip';
$manifestPath = optionValue($argv, '--manifest') ?? $root . '/dist/' . (str_contains($version, '-') ? 'candidate.json' : 'latest.json');

if (!class_exists(ZipArchive::class)) {
    fail('ZipArchive is not available.');
}

if (!is_file($zipPath)) {
    fail("Release package not found: {$zipPath}");
}

if (!is_file($manifestPath)) {
    fail("Release manifest not found: {$manifestPath}");
}

$zip = new ZipArchive();
if ($zip->open($zipPath) !== true) {
    fail("Unable to open release package: {$zipPath}");
}

$entries = [];
for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = (string)$zip->getNameIndex($index);
    $expectedMode = str_ends_with($name, '/') ? 0040755 : 0100644;
    if (!$zip->getExternalAttributesIndex($index, $system, $attributes)
        || $system !== ZipArchive::OPSYS_UNIX || ($attributes >> 16) !== $expectedMode) {
        fail("Release package has unexpected permissions: {$name}");
    }
    $entries[$name] = true;
}
$zip->close();

$required = requiredEntries();
if (version_compare($version, '4.21.0-dev', '>=')) {
    array_push($required, 'radpress/admin/CspPanel.php', 'radpress/security/CspAnalyzer.php',
        'radpress/security/CspManager.php', 'radpress/security/CspMigration.php',
        'radpress/security/CspPolicy.php', 'radpress/security/CspReports.php',
        'radpress/security/CspSources.php', 'radpress/security/csp-maintenance.php');
}
if (version_compare($version, '4.20.0-dev', '>=')) {
    array_push($required, 'radpress/admin/BackupController.php', 'radpress/api/BackupApi.php',
        'radpress/updates/BackupArchive.php', 'radpress/updates/BackupManager.php',
        'radpress/updates/BackupService.php', 'radpress/updates/RollbackManager.php',
        'radpress/updates/UpdateStorage.php');
}
foreach ($required as $entry) {
    if (!isset($entries[$entry])) {
        fail("Release package is missing required file: {$entry}");
    }
}

if (preg_match('/^5\./', $version)) {
    require_once __DIR__ . '/package-size.php';
    if (!pressPackageMetrics($zipPath)['pass']) fail('Release exceeds the 1.5 MiB ZIP / 6 MiB extracted budget.');
}

$packageManifestJson = readZipEntry($zipPath, 'release.json');
$packageManifest = json_decode($packageManifestJson, true);
if (!is_array($packageManifest)) {
    fail('Release package root release.json is not valid JSON.');
}

if ((string)($packageManifest['version'] ?? '') !== $version) {
    fail('Release package root release.json version does not match current_version.');
}
$updateConfig = json_decode((string)file_get_contents($root . '/radpress/config/update.json'), true);
$publicKeys = is_array($updateConfig) ? (array)($updateConfig['release_public_keys'] ?? []) : [];
$packageSignatureError = \Batoi\Press\Update\ReleaseSignature::verify($packageManifest, $publicKeys, true, 'package-manifest');
if ($packageSignatureError !== null) {
    fail($packageSignatureError);
}

$packageFiles = $packageManifest['files'] ?? null;
if (!is_array($packageFiles) || $packageFiles === []) {
    fail('Release package root release.json does not list installable files.');
}

$installTargets = [];
foreach ($packageFiles as $file) {
    if (!is_array($file)) {
        fail('Release package root release.json contains an invalid file entry.');
    }

    $path = (string)($file['source'] ?? $file['path'] ?? '');
    $checksum = strtolower((string)($file['sha256'] ?? ''));
    if ($path === '' || !isset($entries[$path])) {
        fail("Release package manifest references a missing file: {$path}");
    }
    if ($path === 'public_html/.htaccess') {
        fail('Upgrade manifest must preserve existing hosting rules, including with older updaters.');
    }
    if (!isAllowedManifestTarget($path)) {
        fail("Release package manifest references a non-installable path: {$path}");
    }
    if ($checksum === '' || !hash_equals($checksum, hash('sha256', readZipEntry($zipPath, $path)))) {
        fail("Release package manifest checksum does not match: {$path}");
    }
    $installTargets[$file['target'] ?? $path] = $path;
}

foreach ($required as $entry) {
    if ($entry !== 'release.json' && ($installTargets[$entry] ?? null) !== $entry) {
        fail("Required release file missing from the upgrade manifest: {$entry}");
    }
}

foreach (array_keys($entries) as $entry) {
    if (isExcludedEntry($entry)) {
        fail("Release package contains generated runtime state: {$entry}");
    }
}

$manifest = json_decode((string)file_get_contents($manifestPath), true);
if (!is_array($manifest)) {
    fail("Release manifest is not valid JSON: {$manifestPath}");
}

if ((string)($manifest['version'] ?? '') !== $version) {
    fail('Release manifest version does not match current_version.');
}
if (($manifest['channel'] ?? '') !== (str_contains($version, '-') ? 'candidate' : 'stable')) {
    fail('Release channel does not match version stability.');
}

$checksum = hash_file('sha256', $zipPath);
if ($checksum === false || !hash_equals($checksum, (string)($manifest['checksum_sha256'] ?? ''))) {
    fail('Release manifest checksum does not match the release package.');
}

$downloadUrl = (string)($manifest['download_url'] ?? '');
if (!str_ends_with($downloadUrl, '/releases/batoi-press-' . $version . '.zip')) {
    fail('Release manifest download_url does not point to the current package name.');
}

$trust = $manifest['trust'] ?? null;
if (!is_array($trust) || !array_key_exists('signature_required', $trust)) {
    fail('Release manifest is missing package trust metadata.');
}
$indexSignatureError = \Batoi\Press\Update\ReleaseSignature::verify($manifest, $publicKeys, true, 'release-index');
if ($indexSignatureError !== null) {
    fail($indexSignatureError);
}
$signaturePath = $manifestPath . '.sig';
if (!is_file($signaturePath) || trim((string)file_get_contents($signaturePath)) !== (string)($trust['signature'] ?? '')) {
    fail('Detached release-index signature is missing or inconsistent.');
}
$publicKeyPath = dirname($manifestPath) . '/release-public-keys.json';
$publicKeyDocument = is_file($publicKeyPath) ? json_decode((string)file_get_contents($publicKeyPath), true) : null;
if (!is_array($publicKeyDocument) || ($publicKeyDocument['keys'] ?? null) !== $publicKeys) {
    fail('Published release public keys are missing or inconsistent.');
}

echo "Release artifacts verified\n";
echo "Package: {$zipPath}\n";
echo "Manifest: {$manifestPath}\n";
echo "Version: {$version}\n";
echo "SHA-256: {$checksum}\n";

function readCurrentVersion(string $root): string
{
    $path = $root . '/radpress/config/update.json';
    $decoded = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
    $version = is_array($decoded) ? (string)($decoded['current_version'] ?? '') : '';
    $version = preg_replace('/[^0-9A-Za-z._-]/', '-', $version) ?: '';

    if ($version === '') {
        fail("Missing current_version in {$path}");
    }

    return $version;
}

function optionValue(array $argv, string $name): ?string
{
    foreach ($argv as $index => $arg) {
        if ($arg === $name && isset($argv[$index + 1])) {
            return (string)$argv[$index + 1];
        }
        if (str_starts_with($arg, $name . '=')) {
            return substr($arg, strlen($name) + 1);
        }
    }

    return null;
}

function requiredEntries(): array
{
    return [
        'release.json',
        'README.md',
        'LICENSE',
        'public_html/index.php',
        'public_html/admin.php',
        'public_html/assets/css/collections.css',
        'public_html/assets/css/style.css',
        'public_html/assets/js/app.js',
        'public_html/assets/js/admin-lists.js',
        'public_html/assets/js/admin-navigation.js',
        'public_html/assets/uif/uif.css',
        'public_html/assets/uif/uif.iife.js',
        'public_html/assets/uif/uif.life.js',
        'public_html/assets/uif/uif.esm.js',
        'public_html/assets/uif/uif-core.css',
        'public_html/assets/uif/uif-core.js',
        'public_html/assets/img/press-color.svg',
        'public_html/assets/img/batoi-press/press-color.svg',
        'public_html/assets/img/batoi-press/press-color-tile-180.png',
        'public_html/assets/img/batoi-press/press-color-tile-512.png',
        'public_html/assets/img/batoi-press/press-mono.svg',
        'radpress/autoload.php',
        'radpress/admin/AdminLayout.php',
        'radpress/admin/AdminList.php',
        'radpress/admin/CollectionController.php',
        'radpress/config/update.json',
        'radpress/updates/deploy-theme.php',
        'radpress/theme/default/partials/collection.php',
        'radpress/vendor/openspout/openspout/src/Reader/XLSX/Reader.php',
        'radpress/vendor/openspout/openspout/src/Writer/XLSX/Writer.php',
        'radpress/theme/default/assets/css/theme.css',
        'radpress/theme/default/assets/js/theme.js',
        'radpress/theme/default/layouts/landing.php',
        'radpress/theme/default/layouts/shop.php',
        'radpress/theme/default/layouts/product.php',
        'radpress/theme/default/layouts/cart.php',
        'radpress/theme/default/layouts/checkout.php',
        'radpress/theme/default/layouts/account.php',
        'radpress/theme/default/layouts/contact.php',
    ];
}

function readZipEntry(string $zipPath, string $entry): string
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        fail("Unable to open release package: {$zipPath}");
    }

    $contents = $zip->getFromName($entry);
    $zip->close();

    if ($contents === false) {
        fail("Unable to read release package entry: {$entry}");
    }

    return $contents;
}

function isAllowedManifestTarget(string $relative): bool
{
    $relative = trim($relative, '/');
    foreach (allowedManifestTargetPrefixes() as $prefix) {
        if ($relative === rtrim($prefix, '/') || str_starts_with($relative, $prefix)) {
            return true;
        }
    }

    return false;
}

function allowedManifestTargetPrefixes(): array
{
    return [
        'README.md',
        'LICENSE',
        'public_html/',
        'radpress/admin/',
        'radpress/aif/',
        'radpress/api/',
        'radpress/app/',
        'radpress/application/',
        'radpress/core/',
        'radpress/docs/',
        'radpress/helpers/',
        'radpress/mcp/',
        'radpress/security/',
        'radpress/theme/',
        'radpress/uif/',
        'radpress/updates/',
        'radpress/vendor/',
        'radpress/autoload.php',
        'radpress/composer.json',
        'radpress/composer.lock',
        'radpress/config/aif.json',
        'radpress/config/update.json',
        'radpress/config/paths.json',
    ];
}

function isExcludedEntry(string $entry): bool
{
    if ($entry === 'radpress/config/theme-deployment.json' || preg_match('#^radpress/theme/(?:press-deploy-|\.install-|\.rollback-)#', $entry) === 1) return true;
    if (str_starts_with($entry, 'radpress/app/plugins/') || str_starts_with($entry, 'radpress/content/forms/') || str_starts_with($entry, 'radpress/content/collections/') || $entry === 'radpress/content/layout/page-regions.json') return true;
    if (str_ends_with($entry, '.json.lock') || in_array(basename($entry), ['setup.lock','disabled.lock'], true) || str_contains(basename($entry), '.tmp-')) return true;
    if ($entry === 'radpress/tests' || str_starts_with($entry, 'radpress/tests/')) return true;
    if (str_starts_with($entry, 'radpress/content/menus/') && str_ends_with($entry, '.json.lock')) return true;
    if (in_array($entry, ['radpress/docs/release-management.md', 'radpress/docs/stable-readiness.md'], true)) {
        return true;
    }

    if (basename($entry) === 'installed.lock') {
        return true;
    }

    foreach (excludedPrefixes() as $prefix) {
        if ($entry === $prefix) return false;
        if ($entry === rtrim($prefix, '/') || str_starts_with($entry, $prefix)) {
            return !in_array(basename($entry), ['.gitkeep', '.htaccess'], true);
        }
    }

    return false;
}

function excludedPrefixes(): array
{
    return [
        'dist/',
        'radpress/data/backups/',
        'radpress/data/cache/',
        'radpress/data/export/',
        'radpress/data/log/',
        'radpress/data/sessions/',
        'radpress/data/security/',
        'radpress/data/locks/',
        'radpress/data/integrations/',
        'radpress/data/forms/',
        'radpress/data/commerce/',
        'radpress/data/editor-recovery/',
        'radpress/data/theme-deployments/',
        'radpress/data/plugins/',
        'radpress/data/tmp/',
        'radpress/data/versions/',
    ];
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
