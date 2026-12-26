<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\Paths;
use RuntimeException;
use ZipArchive;

final class RollbackManager
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function restore(string $backupZip): array
    {
        $archive = new BackupArchive($this->paths);
        try {
            return $archive->withVerified($backupZip, function (ZipArchive $zip, array $hashes) use ($archive, $backupZip): array {
                // A runtime rollback must not rewind paid inventory or resurrect another installation's identity.
                $preserveProducts = is_file($this->paths->dataPath('commerce/state.json'))
                    || (glob($this->paths->dataPath('commerce/orders/ord_*.json')) ?: []) !== [];
                $identity = $this->paths->dataPath(HealthIdentity::STORAGE);
                $files = [];
                foreach ($hashes as $index => $hash) {
                    $name = $zip->getNameIndex($index);
                    if ($name === 'backup-manifest.json') continue;
                    $target = $this->paths->root() . '/' . $name;
                    if ($preserveProducts && str_starts_with(strtolower($target), strtolower($this->paths->contentPath('products/')))) continue;
                    if ($target === $identity && (file_exists($identity) || is_link($identity))) continue;
                    $archive->checkPath($target);
                    if (file_exists($target)) {
                        if (!is_file($target) || (@lstat($target)['nlink'] ?? 0) !== 1) {
                            throw new RuntimeException('A restore target is linked or is not a regular file.');
                        }
                        if (@hash_file('sha256', $target) === $hash) continue;
                    }
                    $files[$index] = $target;
                }
                if ($files) $this->replace($archive, $zip, $files, $hashes);
                return ['ok'=>true, 'path'=>$backupZip, 'preserved_commerce_products'=>$preserveProducts, 'restored_files'=>count($files)];
            });
        } catch (\Throwable $error) {
            return ['ok'=>false, 'error'=>$error instanceof RuntimeException ? $error->getMessage() : 'Unable to restore the backup.'];
        }
    }

    /** Stage only changed files in private storage. Keep prior bytes there until every replacement succeeds. */
    private function replace(BackupArchive $archive, ZipArchive $zip, array $files, array $hashes): void
    {
        $work = $this->paths->dataPath('backups/.restore-' . bin2hex(random_bytes(12)));
        if (!@mkdir($work, 0700)) throw new RuntimeException('Cannot prepare private restore storage.');
        $applied = $created = [];
        $done = false;
        try {
            $device = stat($work)['dev'];
            foreach ($files as $index => $target) {
                $parent = dirname($target);
                while (!file_exists($parent)) $parent = dirname($parent);
                if (!is_dir($parent) || !is_writable($parent) || (@stat($parent)['dev'] ?? null) !== $device) {
                    throw new RuntimeException('Restore requires writable destinations on the same filesystem as backup storage.');
                }
                $temporary = $work . '/' . $index;
                $handle = @fopen($temporary, 'xb');
                if (!$handle) throw new RuntimeException('Unable to stage a restore file.');
                try {
                    $archive->stream($zip, $index, $handle);
                    if (!fflush($handle)) throw new RuntimeException('Unable to finish writing a restore file.');
                } finally {
                    fclose($handle);
                }
                $private = str_starts_with($target, $this->paths->configPath() . '/') || str_starts_with($target, $this->paths->dataPath() . '/');
                $mode = $private ? 0600 : 0644;
                if (file_exists($target)) $mode &= (int)fileperms($target);
                if (!@chmod($temporary, $mode) || @hash_file('sha256', $temporary) !== $hashes[$index]) {
                    throw new RuntimeException('The staged file could not be verified.');
                }
            }
            foreach ($files as $index => $target) {
                $archive->checkPath($target);
                $missing = [];
                for ($dir = dirname($target); !is_dir($dir); $dir = dirname($dir)) $missing[] = $dir;
                foreach (array_reverse($missing) as $dir) {
                    if (!@mkdir($dir, 0755)) throw new RuntimeException('Unable to create a restore directory.');
                    $created[] = $dir;
                }
                $previous = null;
                if (file_exists($target)) {
                    $previous = $work . '/before-' . $index;
                    if (!is_file($target) || (@lstat($target)['nlink'] ?? 0) !== 1 || !@rename($target, $previous)) {
                        throw new RuntimeException('Unable to preserve an existing restore target.');
                    }
                }
                $applied[$target] = $previous;
                if (!@rename($work . '/' . $index, $target)) throw new RuntimeException('Unable to install a restore file.');
                $this->invalidate($target);
            }
            $done = true;
        } catch (\Throwable $error) {
            $reverted = true;
            foreach (array_reverse($applied, true) as $target => $previous) {
                if ($previous !== null ? !@rename($previous, $target) : (is_file($target) && !@unlink($target))) $reverted = false;
                $this->invalidate($target);
            }
            foreach (array_reverse($created) as $dir) @rmdir($dir);
            if (!$reverted) throw new RuntimeException('Restore interrupted. Recover from the safety backup before reopening the site.');
            throw $error;
        } finally {
            foreach ($files as $index => $target) {
                if (is_file($work . '/' . $index)) @unlink($work . '/' . $index);
                if ($done && isset($applied[$target])) @unlink($applied[$target]);
            }
            @rmdir($work);
        }
    }

    private function invalidate(string $target): void
    {
        if (str_ends_with($target, '.php') && function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
    }
}
