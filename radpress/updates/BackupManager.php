<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Core\Paths;
use RuntimeException;
use ZipArchive;

final class BackupManager
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function create(string $kind = 'manual'): array
    {
        if (!BackupArchive::available()) return ['ok'=>false, 'error'=>'ZipArchive is not available.'];
        if (!in_array($kind, BackupArchive::KINDS, true)) return ['ok'=>false, 'error'=>'Unknown backup type.'];

        $archive = new BackupArchive($this->paths);
        $directory = $this->paths->dataPath('backups');
        $mask = umask(0077);
        $zip = new ZipArchive();
        $open = $owned = $complete = false;
        try {
            $roots = $archive->roots();
            $archive->checkPath($directory);
            if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to prepare the private backup directory.');
            }
            $stamp = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
            $path = $directory . '/batoi-press-backup-' . $stamp . '.zip';
            if (is_link($path) || @$zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Unable to create backup ZIP.');
            }
            $owned = $open = true;
            $skipped = 0;
            foreach ($roots as $relative => $isDirectory) {
                $source = $this->paths->root() . '/' . $relative;
                $archive->checkPath($source);
                if (!file_exists($source)) continue;
                if ($isDirectory !== is_dir($source)) throw new RuntimeException('Unexpected type for a backup root.');
                foreach ($this->files($source, $skipped) as $file) {
                    $entry = substr($file, strlen($this->paths->root()) + 1);
                    if (!@$zip->addFile($file, $entry)) {
                        throw new RuntimeException('Unable to add installation files to the backup ZIP.');
                    }
                }
            }

            if (!$zip->addFromString('backup-manifest.json', json_encode([
                'created_at' => date(DATE_ATOM),
                'type' => 'batoi-press-update-backup',
                'kind' => $kind,
                'paths' => array_keys($roots),
                'skipped_links' => $skipped,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Unable to create the backup manifest.');
            }
            $open = false;
            if (!@$zip->close() || !is_file($path) || is_link($path) || !@chmod($path, 0600)) {
                throw new RuntimeException('Unable to finalize the backup ZIP. Check write access and available disk space.');
            }
            $info = $archive->inspect($path, true);
            if (!$info['ok']) return $info;
            $complete = true;
            return ['path'=>$path] + $info;
        } catch (\Throwable $error) {
            return ['ok'=>false, 'error'=>$error instanceof RuntimeException ? $error->getMessage() : 'Unable to create the backup ZIP.'];
        } finally {
            if ($open) {
                $zip->unchangeAll();
                @$zip->close();
            }
            if ($owned && !$complete && is_file($path) && !is_link($path)) @unlink($path);
            umask($mask);
        }
    }

    private function files(string $path, int &$skipped): \Generator
    {
        if (($path !== $this->paths->publicPath() && is_link($path)) || (is_file($path) && (@lstat($path)['nlink'] ?? 0) !== 1)) {
            // A media library can reference external files. Never traverse or copy links.
            if (str_starts_with($path, $this->paths->contentPath('media/'))) {
                ++$skipped;
                return;
            }
            throw new RuntimeException('Linked installation files cannot be backed up.');
        }
        if (is_file($path)) {
            yield $path;
            return;
        }
        $items = is_dir($path) ? @scandir($path) : false;
        if (!$items) throw new RuntimeException('Unable to read all installation files for backup.');
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            yield from $this->files($path . '/' . $item, $skipped);
        }
    }
}
