<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Core\Paths;
use ZipArchive;

/** Treat only signed, installed or superseded Press packages as disposable. */
final class UpdateStorage
{
    private const STAGE = '/^update-stage-\d{8}-\d{6}(?:-[a-f0-9]{6})?$/D';
    private const PACKAGE = '/^update-package-\d{8}-\d{6}-[a-f0-9]{8}\.zip$/D';
    private const MAX_MANIFEST = 2097152;
    // Older signed manifests omit fresh-install files. Match the complete set against
    // known distributions. An unfamiliar set stays on disk for manual inspection.
    private const INSTALLER_DIGESTS = [
        'f716faa5b0f12015f5d35358de64b4d696810ec47ed7b7a28bee0e674fe5b4bc', // 1.8
        '096b79bfd49d9f75fbfe3f961321899ad78ea722090eea759e010f3f4e225ceb', // 2.0
        '3c6775310e1a74d4b94689ebf2c27e258a2f60e7139bc3c231c59d86c4f643d4', // 2.3.1
        '0242ed58c142ad013819ad1cd23060958c088203b967671abc963ffef3dd9994', // 3.2
        '75b29eaf4e80c520b12566c7c3bf8406861263120b9bd68ae2a8cf6d8038d3aa', // 4.15
        'ecf39b51571a8c52da8f73430dcbef80b23be3e1c6c30af3c0306617c7a8e039', // 4.17
        '02f04be8963d624520a3c81a22d7217ba42f52d4e0f8c54b5135978d4111e4cc', // 4.21
    ];
    // Fresh-install defaults excluded from the upgrade inventory by the package builder.
    private const DEFAULTS = [
        'release.json','public_html/.htaccess','radpress/.htaccess','radpress/bin/reset-admin-password.php',
        'radpress/config/.htaccess','radpress/config/aif.json','radpress/config/editor.json','radpress/config/paths.json',
        'radpress/config/routes.json','radpress/config/security.json','radpress/config/site.json','radpress/config/users.json',
        'radpress/content/.htaccess','radpress/content/assets/.gitkeep','radpress/content/media/.gitkeep',
        'radpress/content/menus/main.json','radpress/content/pages/about/body.html','radpress/content/pages/about/meta.json',
        'radpress/content/pages/home/body.html','radpress/content/pages/home/meta.json',
        'radpress/content/posts/first-blog-post/body.html','radpress/content/posts/first-blog-post/meta.json',
        'radpress/data/.htaccess','radpress/data/backups/.gitkeep','radpress/data/cache/.gitkeep',
        'radpress/data/export/.gitkeep','radpress/data/log/.gitkeep','radpress/data/sessions/.gitkeep',
        'radpress/data/tmp/.gitkeep','radpress/data/versions/.gitkeep',
    ];

    private readonly string $directory;
    private readonly array $config;

    public function __construct(private readonly Paths $paths)
    {
        $this->directory = $paths->dataPath('tmp');
        $config = $paths->configPath('update.json');
        $this->config = is_file($config) ? (array)json_decode((string)@file_get_contents($config), true) : [];
    }

    public function candidates(bool $review = false): array
    {
        if (!is_dir($this->directory) || is_link($this->directory)) return [];
        $items = [];
        foreach (scandir($this->directory) ?: [] as $name) {
            if (!preg_match(self::STAGE, $name) && !preg_match(self::PACKAGE, $name)) continue;
            $path = $this->directory . '/' . $name;
            $modified = @filemtime($path);
            if (is_link($path) || $modified === false || $modified >= time() - 86400) continue;
            $item = $this->inspect($path, $review);
            if ($item) $items[] = $item;
        }
        return $items;
    }

    /** Called under the update lock, only for the stage that was just applied. */
    public function discardApplied(string $path): bool
    {
        if (dirname($path) !== $this->directory || !preg_match(self::STAGE, basename($path))) return false;
        $item = $this->inspect($path, true);
        return $item && $item['version'] === $this->config['current_version'] && $this->remove([$item])['ok'];
    }

    public function remove(array $items): array
    {
        $count = $bytes = 0;
        foreach ($items as $item) {
            $path = $this->directory . '/' . $item['name'];
            $paths = [];
            clearstatcache();
            if ($this->inspect($path, true, $paths) !== $item) {
                return ['ok'=>false, 'error'=>"Update files changed. Removed $count items. Review the list again."];
            }
            // Remove only the exact paths inspected, never recursively delete an arbitrary directory.
            foreach ($paths as $file) {
                if (is_link($file) || !(is_dir($file) ? @rmdir($file) : @unlink($file))) {
                    return ['ok'=>false, 'error'=>"Cleanup stopped after $count items. Check permissions and review remaining files."];
                }
            }
            $bytes += $item['bytes'];
            ++$count;
        }
        return ['ok'=>true, 'count'=>$count, 'bytes'=>$bytes, 'ids'=>array_column($items, 'id')];
    }

    private function inspect(string $path, bool $review, array &$paths = []): ?array
    {
        try {
            $name = basename($path);
            if (dirname($path) !== $this->directory || is_link($path) || is_link($this->directory)) return null;
            $version = $this->config['current_version'] ?? '';
            if (!is_string($version) || $version === '') return null;
            if (is_dir($path) && preg_match(self::STAGE, $name)) {
                $file = $path . '/release.json';
                if (is_link($file) || !is_file($file) || filesize($file) > self::MAX_MANIFEST) return null;
                $raw = file_get_contents($file);
            } elseif (preg_match(self::PACKAGE, $name) && is_file($path) && BackupArchive::available()) {
                $zip = new ZipArchive();
                if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) return null;
                $stat = $zip->statName('release.json');
                $raw = $stat && $stat['size'] <= self::MAX_MANIFEST ? $zip->getFromName('release.json') : false;
            } else return null;
            $manifest = json_decode((string)$raw, true);
            if (($manifest['name'] ?? '') !== 'Batoi Press' || !is_string($manifest['version'] ?? null)
                || !preg_match('/^\d+\.\d+\.\d+$/D', $manifest['version']) || version_compare($manifest['version'], $version, '>')
                || empty($manifest['files']) || !is_array($manifest['files'])
                || ReleaseSignature::verify($manifest, (array)($this->config['release_public_keys'] ?? []), true, 'package-manifest') !== null) return null;
            $expected = [];
            foreach ($manifest['files'] as $entry) $expected[$entry['source'] ?? $entry['path']] = $entry['sha256'];
            $defaults = array_fill_keys(self::DEFAULTS, true);
            $directories = ['radpress/data/locks'=>true];
            foreach ($expected + $defaults as $relative => $_) {
                $dir = dirname($relative);
                while ($dir !== '.' && $dir !== '/' && !isset($directories[$dir])) {
                    $directories[$dir] = true;
                    $dir = dirname($dir);
                }
            }
            if (isset($zip)) {
                if (!$this->matchesPackage($zip, $expected, $defaults, $directories, $review)) return null;
                $zip->close();
            }
            $entries = is_dir($path) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path,
                \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) : [];
            foreach ($entries as $entry) {
                if ($entry->isLink() || ($entry->isDir() && !isset($directories[substr($entry->getPathname(), strlen($path) + 1)]))) return null;
                $paths[] = $entry->getPathname();
            }
            $paths[] = $path;
            $bytes = 0;
            $fingerprints = [];
            $extras = [];
            foreach ($paths as $file) {
                if (is_dir($file)) continue;
                if (!is_file($file) || lstat($file)['nlink'] !== 1) return null;
                $relative = substr($file, strlen($path) + 1);
                if ($path !== $file && !isset($expected[$relative]) && !isset($defaults[$relative])) return null;
                $bytes += filesize($file);
                $default = $path !== $file && $relative !== 'release.json' && !isset($expected[$relative]);
                if ($default && filesize($file) > self::MAX_MANIFEST) return null;
                if ($review || $default) {
                    $hash = hash_file('sha256', $file);
                    if (!$hash || (isset($expected[$relative]) && $expected[$relative] !== $hash)) return null;
                    if ($default) $extras[$relative] = $hash;
                    $fingerprints[$relative] = $hash;
                }
                unset($expected[$relative]);
            }
            if (is_dir($path) && ($expected || !$this->knownDefaults($extras))) return null;
            ksort($fingerprints);
            return ['name'=>$name, 'version'=>$manifest['version'], 'bytes'=>$bytes,
                'id'=>hash('sha256', $name . $raw . json_encode($fingerprints, JSON_THROW_ON_ERROR))];
        } catch (\Throwable) {
            // Unreadable, unsigned or unfamiliar files require separate review.
            return null;
        }
    }

    private function knownDefaults(array $hashes): bool
    {
        if (!$hashes) return true;
        ksort($hashes, SORT_STRING);
        $digest = hash('sha256', json_encode($hashes, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return in_array($digest, self::INSTALLER_DIGESTS, true);
    }

    /** A signed manifest alone does not account for extra or changed ZIP members. */
    private function matchesPackage(ZipArchive $zip, array $expected, array $defaults, array $directories, bool $review): bool
    {
        if ($zip->numFiles > count($expected) + count($defaults) + count($directories)) return false;
        $seen = [];
        $extras = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if (!$stat || ($total += $stat['size']) > 536870912 || ($stat['encryption_method'] ?? 0) !== 0) return false;
            $name = $stat['name'];
            if (isset($seen[$name])) return false;
            $seen[$name] = true;
            if ($zip->getExternalAttributesIndex($i, $os, $attributes) && ($attributes >> 16 & 0170000) === 0120000) return false;
            if (str_ends_with($name, '/')) {
                if ($stat['size'] || !isset($directories[substr($name, 0, -1)])) return false;
                continue;
            }
            if (!isset($expected[$name]) && !isset($defaults[$name])) return false;
            $default = $name !== 'release.json' && !isset($expected[$name]);
            if ($default && $stat['size'] > self::MAX_MANIFEST) return false;
            if ($default || ($review && isset($expected[$name]))) {
                $stream = $zip->getStream($name);
                if (!$stream) return false;
                $hash = hash_init('sha256');
                $size = hash_update_stream($hash, $stream);
                fclose($stream);
                $digest = hash_final($hash);
                if ($size !== $stat['size'] || (!$default && $digest !== $expected[$name])) return false;
                if ($default) $extras[$name] = $digest;
            }
            unset($expected[$name]);
        }
        return !$expected && $this->knownDefaults($extras);
    }
}
