<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\Paths;
use ZipArchive;

final class RollbackManager
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function restore(string $backupZip): array
    {
        if (!class_exists(ZipArchive::class) || !is_file($backupZip)) {
            return ['ok' => false, 'error' => 'Backup ZIP is not available.'];
        }

        $zip = new ZipArchive();
        if ($zip->open($backupZip) !== true) {
            return ['ok' => false, 'error' => 'Unable to open backup ZIP.'];
        }

        // Runtime rollback must not rewind inventory after a real order/payment.
        $preserveProducts = is_file($this->paths->dataPath('commerce/state.json')) || (glob($this->paths->dataPath('commerce/orders/ord_*.json')) ?: []) !== [];
        $productPrefix = ltrim(substr($this->paths->contentPath('products'), strlen($this->paths->root())), '/') . '/';

        $identityPath = $this->paths->dataPath(HealthIdentity::STORAGE);
        $identityEntry = ltrim(substr($identityPath, strlen($this->paths->root())), '/');
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if ($preserveProducts && str_starts_with($name, $productPrefix)) continue;
            if ($name === 'backup-manifest.json' || str_contains($name, '..') || str_starts_with($name, '/')) {
                continue;
            }
            if ($name === $identityEntry && (file_exists($identityPath) || is_link($identityPath))) continue;
            $target = $this->paths->root() . '/' . $name;
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $contents = $zip->getFromIndex($i);
            if ($contents !== false) {
                file_put_contents($target, $contents, LOCK_EX);
                if ($name === $identityEntry) @chmod($target, 0600);
                if (str_ends_with($target, '.php') && function_exists('opcache_invalidate')) {
                    opcache_invalidate($target, true);
                }
            }
        }
        $zip->close();

        return ['ok' => true, 'path' => $backupZip, 'preserved_commerce_products' => $preserveProducts];
    }
}
