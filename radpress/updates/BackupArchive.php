<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\Paths;
use RuntimeException;
use ZipArchive;

/** The installation, never the contents of a ZIP, defines the recovery boundary. */
final class BackupArchive
{
    public const KINDS = ['manual', 'pre_update', 'pre_restore'];
    public const NAME = '/^batoi-press-backup-\d{8}-\d{6}(?:-[a-f0-9]{6})?\.zip$/D';
    private const MANIFEST = 'backup-manifest.json';

    public function __construct(private readonly Paths $paths)
    {
    }

    public static function available(): bool
    {
        return class_exists(ZipArchive::class) && method_exists(ZipArchive::class, 'open');
    }

    /** Relative paths with true for directories, false for individual files. */
    public function roots(): array
    {
        $directories = [
            $this->relative($this->paths->publicPath()),
            'radpress/admin', 'radpress/aif', 'radpress/api', 'radpress/application', 'radpress/core',
            'radpress/helpers', 'radpress/mcp', 'radpress/security', 'radpress/uif', 'radpress/updates', 'radpress/vendor',
            $this->relative($this->paths->configPath()), $this->relative($this->paths->contentPath()),
            $this->relative($this->paths->themePath()), $this->relative($this->paths->get('app')),
        ];
        $data = $this->relative($this->paths->dataPath());
        foreach ($directories as $dir) {
            if (str_starts_with($data . '/', $dir . '/') || str_starts_with($dir . '/', $data . '/')) {
                throw new RuntimeException('Backup roots must be separate from private data.');
            }
        }
        return array_fill_keys($directories, true) + array_fill_keys([
            'radpress/autoload.php', 'radpress/composer.json', 'radpress/composer.lock', 'README.md', 'LICENSE',
            $data . '/updates/installed-release.json', $data . '/' . HealthIdentity::STORAGE,
        ], false);
    }

    private function relative(string $absolute): string
    {
        $prefix = rtrim($this->paths->root(), '/') . '/';
        $name = substr($absolute, strlen($prefix));
        if (!str_starts_with($absolute, $prefix) || !$this->safeName($name)) {
            throw new RuntimeException('Backup paths must be inside the installation.');
        }
        return $name;
    }

    private function safeName(string $name): bool
    {
        return $name !== '' && strlen($name) <= 4096 && !str_contains($name, '\\')
            && preg_match('~[\x00-\x1f\x7f:]|(?:^|/)\.{0,2}(?:/|$)|[. ](?:/|$)~', $name) === 0;
    }

    /** Reject linked parents too. A public directory alias must stay on this site, outside private storage. */
    public function checkPath(string $path): void
    {
        $current = rtrim($this->paths->root(), '/');
        foreach (explode('/', $this->relative($path)) as $part) {
            $current .= '/' . $part;
            if (!is_link($current)) continue;
            if ($current === $this->paths->publicPath() && is_dir($current)) {
                $target = realpath($current);
                $root = realpath($this->paths->root());
                $data = realpath($this->paths->dataPath()) ?: $root . '/' . $this->relative($this->paths->dataPath());
                if ($target && $root && dirname($target) === $root && strtolower(basename($target)) !== 'radpress'
                    && !str_starts_with($data . '/', $target . '/')) continue;
            }
            throw new RuntimeException('Linked backup paths are unsupported.');
        }
    }

    /** By default, check structure only. Deep verification also streams every entry and checks its CRC. */
    public function inspect(string $absolutePath, bool $deep = false): array
    {
        try {
            return $this->read($absolutePath, $deep);
        } catch (\Throwable $e) {
            return ['ok'=>false, 'version'=>'', 'kind'=>'unknown', 'created_at'=>'', 'skipped_links'=>0,
                'error'=>$e instanceof RuntimeException ? $e->getMessage() : 'Unable to inspect the backup.'];
        }
    }

    /** Restore uses the same open handle throughout verification and replacement. */
    public function withVerified(string $path, callable $operation): array
    {
        return $this->read($path, true, $operation);
    }

    private function read(string $path, bool $deep, ?callable $operation = null): array
    {
        if (!self::available()) throw new RuntimeException('ZipArchive is not available.');
        if (dirname($path) !== $this->paths->dataPath('backups') || !preg_match(self::NAME, basename($path))) {
            throw new RuntimeException('Choose a local Press backup.');
        }
        $this->checkPath($path);
        if (!is_file($path) || (@lstat($path)['nlink'] ?? 0) !== 1) throw new RuntimeException('Unavailable or linked backup.');
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::RDONLY | ($deep ? ZipArchive::CHECKCONS : 0)) !== true) {
            throw new RuntimeException('Unable to open backup ZIP.');
        }
        try {
            $hashes = $operation ? [] : null;
            $info = $this->validate($zip, $deep, $hashes);
            return $operation ? $operation($zip, $hashes) : $info;
        } finally {
            $zip->close();
        }
    }

    private function validate(ZipArchive $zip, bool $deep, ?array &$hashes): array
    {
        if ($zip->numFiles < 2 || $zip->numFiles > 100000) throw new RuntimeException('Invalid backup entry count.');
        $manifest = $this->json($zip, self::MANIFEST, 16384);
        $at = $manifest['created_at'] ?? '';
        $kind = $manifest['kind'] ?? 'legacy';
        $skipped = $manifest['skipped_links'] ?? 0;
        $paths = $manifest['paths'] ?? null;
        if (($manifest['type'] ?? '') !== 'batoi-press-update-backup' || !is_array($paths) || !array_is_list($paths) || !$paths
            || !is_string($at) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $at)
            || strtotime($at) === false || date_parse($at)['warning_count'] || !is_int($skipped) || $skipped < 0
            || ($kind !== 'legacy' && !in_array($kind, self::KINDS, true))) {
            throw new RuntimeException('Unrecognized Press backup manifest.');
        }
        $allowed = $this->roots();
        $roots = [];
        foreach ($paths as $path) {
            if (!is_string($path) || !isset($allowed[$path])) throw new RuntimeException('Unrecognized backup roots.');
            $roots[$path] = $allowed[$path];
        }

        $seen = [];
        $directories = [];
        $bytes = 0;
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            $name = $stat['name'] ?? '';
            $key = strtolower($name);
            if (!$this->safeName($name) || isset($seen[$key]) || isset($directories[$key]) || ($stat['encryption_method'] ?? 0) !== 0
                || !$zip->getExternalAttributesIndex($i, $system, $attributes)
                || !in_array(($attributes >> 16) & 0170000, [0, 0100000], true)
                || ($name !== self::MANIFEST && !$this->included($name, $roots))) {
                throw new RuntimeException('The backup contains an unsafe or unsupported entry.');
            }
            for ($parent = dirname($key); $parent !== '.' && !isset($directories[$parent]); $parent = dirname($parent)) {
                if (isset($seen[$parent])) throw new RuntimeException('Conflicting backup file and directory entries.');
                $directories[$parent] = true;
            }
            $seen[$key] = true;
            $bytes += $stat['size'];
            if ($stat['size'] < 0 || $bytes > 32 * 1024 * 1024 * 1024) throw new RuntimeException('Backup exceeds the expanded size limit.');
            if ($deep) {
                $digest = $this->stream($zip, $i, null, $hashes !== null);
                if ($hashes !== null) $hashes[] = $digest;
            }
        }
        $config = $this->relative($this->paths->configPath());
        $version = '';
        if ($zip->locateName($config . '/update.json') !== false) {
            $update = $this->json($zip, $config . '/update.json', 1048576);
            $version = $update['current_version'] ?? '';
            if (!is_string($version) || ($version !== '' && !preg_match('/^\d+\.\d+\.\d+(?:[-+][a-zA-Z0-9.+-]+)?$/D', $version))) {
                throw new RuntimeException('Invalid Press version in backup.');
            }
        } else {
            $this->json($zip, $config . '/site.json', 1048576);
        }
        return ['ok'=>true, 'version'=>$version, 'kind'=>$kind, 'created_at'=>$at, 'skipped_links'=>$skipped,
            'entries'=>$zip->numFiles-1, 'expanded_bytes'=>$bytes];
    }

    private function included(string $name, array $roots): bool
    {
        if (isset($roots[$name]) && !$roots[$name]) return true;
        foreach ($roots as $path => $directory) {
            if ($directory && str_starts_with($name, $path . '/')) return true;
        }
        return false;
    }

    private function json(ZipArchive $zip, string $name, int $limit): array
    {
        $stat = $zip->statName($name);
        $raw = $stat && $stat['size'] <= $limit ? @$zip->getFromName($name, $limit) : false;
        $value = is_string($raw) ? json_decode($raw, true, 32) : null;
        if (!is_array($value) || strlen($raw) !== $stat['size'] || crc32($raw) !== $stat['crc']) {
            throw new RuntimeException('The Press backup manifest or configuration is missing or damaged.');
        }
        return $value;
    }

    /** @param resource|null $output */
    public function stream(ZipArchive $zip, int $index, $output = null, bool $digest = false): ?string
    {
        $stat = $zip->statIndex($index);
        $input = @$zip->getStreamIndex($index);
        if (!$stat || !$input) throw new RuntimeException('Cannot read a backup entry.');
        try {
            $crc = hash_init('crc32b');
            $hash = $digest ? hash_init('sha256') : null;
            $bytes = 0;
            while (!feof($input)) {
                $chunk = @fread($input, 131072);
                if ($chunk === false || ($chunk === '' && !feof($input)) || ($bytes += strlen($chunk)) > $stat['size']) {
                    throw new RuntimeException('Unable to read a complete backup entry.');
                }
                hash_update($crc, $chunk);
                if ($hash) hash_update($hash, $chunk);
                if ($output !== null && @fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Cannot write a restore file. Check available space.');
                }
            }
            if ($bytes !== $stat['size'] || hash_final($crc) !== sprintf('%08x', $stat['crc'])) {
                throw new RuntimeException('Backup verification found a damaged entry.');
            }
            return $hash ? hash_final($hash) : null;
        } finally {
            fclose($input);
        }
    }
}
