<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use RuntimeException;
use ZipArchive;

/** Shared extraction and validation for inspected Press themes. */
final class ThemeInstaller
{
    public const DEPLOYMENT_PREFIX = 'press-deploy-';
    public const RECEIPT = '.press-deployment.json';

    public function __construct(private readonly Paths $paths, private readonly FileStore $files = new FileStore()) {}

    private const UPLOAD_EXTENSIONS = ['php', 'json', 'css', 'js', 'mjs', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'map', 'txt', 'md'];
    private const MAX_THEME_FILES = 500;
    private const MAX_THEME_FILE_BYTES = 5242880;
    private const MAX_THEME_EXTRACTED_BYTES = 52428800;

    public function install(string $uploadPath, string $originalName, ?array $deployment = null, string $activeSlug = ''): string
    {
        return (new ThemeManager($this->paths, $this->files))->change(
            fn() => $this->publish($uploadPath, $originalName, $deployment, $activeSlug)
        );
    }

    private function publish(string $uploadPath, string $originalName, ?array $deployment, string $activeSlug): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Theme uploads require the PHP Zip extension.');
        }

        $zip = new ZipArchive();
        if ($zip->open($uploadPath) !== true) {
            throw new RuntimeException('Unable to open theme ZIP.');
        }
        if ($zip->locateName('manifest.sig') !== false || $zip->locateName('manifest.json') !== false) {
            $zip->close();
            throw new RuntimeException('Use a verified Theme Delivery connection for signed packages.');
        }
        $zipOpen = true;

        $tmp = $this->paths->dataPath('tmp/theme-upload-' . bin2hex(random_bytes(4)));
        if (!mkdir($tmp, $deployment === null ? 0775 : 0700, true)) {
            $zip->close();
            throw new RuntimeException('Unable to prepare theme upload workspace.');
        }

        $staging = null;
        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_THEME_FILES) {
                throw new RuntimeException('Theme ZIP contains too many files.');
            }
            $seen = [];
            $totalBytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if ($this->isMacMetadata($name)) {
                    continue;
                }
                $normalized = $this->validateZipEntry($name);
                if (isset($seen[$normalized])) {
                    throw new RuntimeException('Theme ZIP contains a duplicate path: ' . $normalized);
                }
                $seen[$normalized] = true;
                $stat = $zip->statIndex($i);
                $entryBytes = (int)($stat['size'] ?? 0);
                if ($entryBytes > self::MAX_THEME_FILE_BYTES) {
                    throw new RuntimeException('Theme ZIP entry is too large: ' . $normalized);
                }
                $totalBytes += $entryBytes;
                if ($totalBytes > self::MAX_THEME_EXTRACTED_BYTES) {
                    throw new RuntimeException('Theme ZIP extracted size is too large.');
                }
                $opsys = 0;
                $attributes = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attributes);
                if (($attributes & 0xF0000000) === 0xA0000000) {
                    throw new RuntimeException('Theme ZIP cannot contain symbolic links.');
                }
                if (isset($stat['encryption_method']) && (int)$stat['encryption_method'] !== 0) {
                    throw new RuntimeException('Theme ZIP cannot contain encrypted entries.');
                }
                if (str_ends_with($name, '/')) {
                    continue;
                }
                $target = $tmp . '/' . $normalized;
                $dir = dirname($target);
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                $contents = $zip->getFromIndex($i);
                if ($contents === false) {
                    throw new RuntimeException('Unable to read ZIP entry: ' . $name);
                }
                $this->files->write($target, $contents);
            }
            $zip->close();
            $zipOpen = false;

            $source = $this->locateThemeRoot($tmp);
            $slug = $this->themeSlugFromUpload($source, $originalName);
            $target = $this->paths->themePath($slug);
            if (isset(DeliveryPackage::EXCHANGE_THEMES[$slug]) && file_exists($target)) {
                throw new RuntimeException('Use Theme delivery to change a managed Exchange version.');
            }
            if (str_starts_with($slug, self::DEPLOYMENT_PREFIX) !== ($deployment !== null)) {
                throw new RuntimeException('Signed deployments require a versioned theme slug beginning with ' . self::DEPLOYMENT_PREFIX . '.');
            }
            if (is_link($target)) throw new RuntimeException('Cannot install into a linked theme.');
            $site = (new \Batoi\Press\Content\WebsiteDocumentStore($this->paths, $this->files))->read('site');
            $manager = new ThemeManager($this->paths, $this->files);
            $validation = $manager->validate($slug, $source);
            if (!$validation['ok']) throw new RuntimeException('Theme cannot be installed. ' . implode(' ', array_slice($validation['errors'], 0, 3)));
            $configured = $manager->sanitizeSlug((string)($site['theme'] ?? 'default'));
            $manager->requirePolicy($slug, $source, inactive: $slug !== $configured && $slug !== $activeSlug);
            $manifest = $this->files->readJson($source . '/theme.json');
            if (isset($manifest['starter'])) {
                ThemeStarterPackage::read($source, $slug, $this->files);
                if ($deployment === null && (file_exists($target) || is_link($target))) {
                    if (self::inventory($target) === self::inventory($source)) return $slug;
                    throw new RuntimeException('A different copy of this theme is installed. The starter cannot replace it. Use a theme-only package to update the design.');
                }
            }
            if ($deployment !== null) {
                if (($manifest['slug'] ?? null) !== $slug || !preg_match('/^press-deploy-[a-z0-9][a-z0-9-]{0,78}$/D', $slug)) {
                    throw new RuntimeException('Set a unique lowercase versioned slug in theme.json before signing.');
                }
                $receipt = $deployment + ['files' => self::inventory($source)];
                $receiptPath = $target . '/' . self::RECEIPT;
                if (is_dir($target) && !is_link($target) && is_file($receiptPath) && !is_link($receiptPath)) {
                    $existing = $this->files->readJson($receiptPath);
                    if (($existing['archive_sha256'] ?? null) === $receipt['archive_sha256']
                        && ($existing['files'] ?? null) === $receipt['files'] && self::inventory($target) === $receipt['files']) {
                        if ($existing !== $receipt) $this->files->writeJson($receiptPath, $receipt);
                        return $slug;
                    }
                }
                if (file_exists($target) || is_link($target)) throw new RuntimeException('This deployment slug already exists. Sign a package with a new versioned slug.');
                if ($slug === $activeSlug || $slug === $configured) throw new RuntimeException('Select an installed theme before staging the missing active theme slug.');
                $this->files->writeJson($source . '/' . self::RECEIPT, $receipt);
            }
            $staging = $this->paths->themePath('.install-' . $slug . '-' . bin2hex(random_bytes(3)));
            $this->copyDirectory($source, $staging);
            if (self::inventory($staging) !== ($receipt['files'] ?? self::inventory($source))) {
                throw new RuntimeException('Theme staging copy did not match the verified theme.');
            }
            if (is_dir($target)) {
                $token = bin2hex(random_bytes(8));
                $backup = $this->paths->dataPath('versions/theme-packages/' . $slug . '/' . date('Ymd-His') . '-' . $token);
                $this->copyDirectory($target, $backup);
                $rollback = $this->paths->themePath('.rollback-' . $slug . '-' . $token);
                $journal = $this->paths->dataPath('locks/theme-publication.json');
                $this->files->writeJson($journal, compact('slug', 'token'));
                if (!rename($target, $rollback)) {
                    unlink($journal);
                    throw new RuntimeException('Unable to prepare the existing theme for upgrade.');
                }
                if (!rename($staging, $target)) {
                    if (rename($rollback, $target)) unlink($journal);
                    throw new RuntimeException('Unable to publish the validated theme upgrade.');
                }
            } elseif (!rename($staging, $target)) {
                throw new RuntimeException('Unable to publish the validated theme.');
            }
            $manager->refreshPackage($slug);
            if (isset($journal)) {
                unlink($journal);
                $this->removeDirectory($rollback);
            }
        } finally {
            if (($zipOpen ?? false) && isset($zip) && $zip instanceof ZipArchive) {
                $zip->close();
            }
            if ($staging !== null) $this->removeDirectory($staging);
            $this->removeDirectory($tmp);
        }

        return $slug;
    }

    private function isMacMetadata(string $name): bool
    {
        $normalized = str_replace('\\', '/', $name);
        return str_starts_with($normalized, '__MACOSX/') || basename($normalized) === '.DS_Store' || str_starts_with(basename($normalized), '._');
    }

    private function validateZipEntry(string $name): string
    {
        $normalized = str_replace('\\', '/', $name);
        if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('/^[a-z]:/i', $normalized) === 1 || preg_match('/[\x00-\x1f\x7f]/', $normalized) === 1) {
            throw new RuntimeException('Theme ZIP contains an unsafe path.');
        }
        foreach (explode('/', rtrim($normalized, '/')) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('Theme ZIP contains an unsafe path.');
            }
        }
        if (str_ends_with($normalized, '/')) {
            return $normalized;
        }
        if (basename($normalized) === self::RECEIPT) throw new RuntimeException('Theme ZIP contains reserved deployment metadata.');
        $extension = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
        if (!in_array($extension, self::UPLOAD_EXTENSIONS, true)) {
            throw new RuntimeException('Theme ZIP contains an unsupported file type: ' . $extension);
        }
        $relative = preg_replace('#^[^/]+/(?=partials/blocks/)#', '', $normalized);
        if ($extension === 'php' && preg_match('#(?:^|/)(?:layouts|partials)/[^/]+\.php$#', $normalized) !== 1
            && !in_array($relative, ThemePartial::FILES, true)) {
            throw new RuntimeException('Theme PHP files are restricted to layouts and partials.');
        }
        return $normalized;
    }

    public static function inventory(string $directory): array
    {
        if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('Theme directory is unavailable or linked.');
        $inventory = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            $relative = substr($entry->getPathname(), strlen($directory) + 1);
            if ($entry->isLink()) throw new RuntimeException('Theme inventory cannot contain symbolic links.');
            if ($relative === self::RECEIPT || $entry->isDir()) continue;
            $digest = $entry->isFile() ? hash_file('sha256', $entry->getPathname()) : false;
            if ($digest === false) throw new RuntimeException('Unable to verify theme inventory.');
            $inventory[$relative] = $digest;
        }
        ksort($inventory, SORT_STRING);
        return $inventory;
    }

    private function locateThemeRoot(string $tmp): string
    {
        if (is_file($tmp . '/theme.json')) {
            return $tmp;
        }

        $children = array_values(array_filter(glob($tmp . '/*') ?: [], 'is_dir'));
        $matches = array_values(array_filter($children, static fn (string $dir): bool => is_file($dir . '/theme.json')));
        if (count($matches) !== 1) {
            throw new RuntimeException('Theme ZIP must contain one theme root with theme.json.');
        }
        return $matches[0];
    }

    private function themeSlugFromUpload(string $source, string $originalName): string
    {
        $manifest = $this->files->readJson($source . '/theme.json');
        $base = (string)($manifest['slug'] ?? $manifest['name'] ?? pathinfo($originalName, PATHINFO_FILENAME));
        $slug = (new ThemeManager($this->paths, $this->files))->sanitizeSlug($base);
        if ($slug === '' || $slug === 'default') {
            $slug = 'theme-' . date('Ymd-His');
        }
        return $slug;
    }

    public function copyDirectory(string $source, string $target): void
    {
        if (is_link($source) || is_link($target)) throw new RuntimeException('Linked theme directories cannot be copied.');
        if (!is_dir($target)) {
            mkdir($target, 0775, true);
        }
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $target . '/' . $entry;
            if (is_link($from) || is_link($to)) throw new RuntimeException('Linked theme files cannot be copied.');
            if (is_dir($from)) {
                $this->copyDirectory($from, $to);
                continue;
            }
            $this->files->write($to, $this->files->read($from));
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

}
