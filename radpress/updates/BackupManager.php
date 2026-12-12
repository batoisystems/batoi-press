<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\Paths;
use ZipArchive;

final class BackupManager
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function create(): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['ok' => false, 'error' => 'ZipArchive is not available.'];
        }

        $stamp = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $directory = $this->paths->dataPath('backups');
        if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            return ['ok' => false, 'error' => 'Unable to prepare the private backup directory.'];
        }
        $zipPath = $directory . '/batoi-press-backup-' . $stamp . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            return ['ok' => false, 'error' => 'Unable to create backup ZIP.'];
        }

        $roots = $this->backupRoots();
        foreach ($roots as $root) {
            if (!is_dir($root) && !is_file($root)) {
                continue;
            }
            foreach ($this->files($root) as $file) {
                $relative = ltrim(substr($file, strlen($this->paths->root())), '/');
                if (!@$zip->addFile($file, $relative)) {
                    $zip->unchangeAll();
                    @$zip->close();
                    return ['ok' => false, 'error' => 'Unable to add installation files to the backup ZIP.'];
                }
            }
        }

        $addedManifest = $zip->addFromString('backup-manifest.json', json_encode([
            'created_at' => date(DATE_ATOM),
            'type' => 'batoi-press-update-backup',
            'paths' => array_map(fn (string $path): string => ltrim(substr($path, strlen($this->paths->root())), '/'), $roots),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        if (!$addedManifest) $zip->unchangeAll();
        $closed = @$zip->close();
        if (!$addedManifest || !$closed || !is_file($zipPath)) {
            if (is_file($zipPath)) @unlink($zipPath);
            return ['ok' => false, 'error' => 'Unable to finalize the backup ZIP. Check write access and available disk space.'];
        }

        return ['ok' => true, 'path' => $zipPath];
    }

    private function backupRoots(): array
    {
        return [
            $this->paths->publicPath(),
            $this->paths->root() . '/radpress/admin',
            $this->paths->root() . '/radpress/aif',
            $this->paths->root() . '/radpress/api',
            $this->paths->root() . '/radpress/application',
            $this->paths->root() . '/radpress/core',
            $this->paths->root() . '/radpress/helpers',
            $this->paths->root() . '/radpress/mcp',
            $this->paths->root() . '/radpress/security',
            $this->paths->root() . '/radpress/uif',
            $this->paths->root() . '/radpress/updates',
            $this->paths->root() . '/radpress/vendor',
            $this->paths->configPath(),
            $this->paths->contentPath(),
            $this->paths->themePath(),
            $this->paths->get('app'),
            $this->paths->root() . '/radpress/autoload.php',
            $this->paths->root() . '/radpress/composer.json',
            $this->paths->root() . '/radpress/composer.lock',
            $this->paths->root() . '/README.md',
            $this->paths->root() . '/LICENSE',
            $this->paths->dataPath('updates/installed-release.json'),
            $this->paths->dataPath(HealthIdentity::STORAGE),
        ];
    }

    private function files(string $dir): array
    {
        if (is_file($dir)) {
            return [$dir];
        }

        $files = [];
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $files = array_merge($files, $this->files($path));
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }
        return $files;
    }
}
