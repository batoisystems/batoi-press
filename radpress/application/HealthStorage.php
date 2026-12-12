<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\{Cache, Paths};

final class HealthStorage
{
    private const MAX_ENTRIES = 5000;

    public static function measure(Paths $paths, int $now): array
    {
        $assets = $paths->contentPath('assets');
        $roots = [
            'media' => [$paths->contentPath('media'), $assets . '/images', $assets . '/multimedia', $assets . '/documents'],
            'cache' => [$paths->dataPath('cache')],
        ];
        $cacheRoot = realpath($roots['cache'][0]);
        $overlap = false;
        if ($cacheRoot !== false) {
            foreach ($roots['media'] as $path) {
                $mediaRoot = realpath($path);
                if ($mediaRoot !== false && (str_starts_with($mediaRoot . '/', $cacheRoot . '/') || str_starts_with($cacheRoot . '/', $mediaRoot . '/'))) {
                    $overlap = true;
                    break;
                }
            }
        }
        $result = [];
        $seen = [];
        foreach ($roots as $label => $areas) {
            $result[$label] = self::area($areas, $overlap, $now, $seen);
        }
        return ['storage' => $result, 'cache' => (new Cache($paths))->availability() + [
            'state' => $result['cache']['state'], 'reason' => $result['cache']['reason'],
            'file_count' => $result['cache']['file_count'],
        ]];
    }

    private static function area(array $areas, bool $overlap, int $now, array &$seen): array
    {
        $result = ['state' => 'unavailable', 'reason' => 'unreadable_area', 'bytes' => null, 'file_count' => null,
            'scope' => 'managed_regular_files', 'observed_at' => HealthAssessment::utc($now)];
        if ($overlap) return array_replace($result, ['reason' => 'overlapping_areas']);
        $limit = self::MAX_ENTRIES;
        $measured = false;
        $reason = null;
        $totals = ['bytes' => 0, 'file_count' => 0];
        foreach ($areas as $path) {
            if (is_link(dirname($path)) || is_link(dirname(dirname($path))) || is_link($path)) {
                $reason ??= 'unreadable_area';
                continue;
            }
            if (!file_exists($path)) continue; // Upload directories are created lazily.
            if (!is_dir($path) || !is_readable($path)) {
                $reason ??= 'unreadable_area';
                continue;
            }
            try {
                $reason = self::walk($path, 0, $limit, $totals, $seen) ?? $reason;
                $measured = true;
            } catch (\UnexpectedValueException) {
                $reason ??= 'unreadable_area';
            }
            if ($limit < 0) break;
        }
        return $measured ? array_replace($result, $totals, ['state' => $reason === null ? 'complete' : 'partial', 'reason' => $reason]) : $result;
    }

    private static function walk(string $path, int $depth, int &$limit, array &$totals, array &$seen): ?string
    {
        if ($depth > 16) return 'measurement_budget';
        if (!is_readable($path)) return 'unreadable_area';
        $reason = null;
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $file) {
            if (--$limit < 0) return 'measurement_budget';
            if ($file->isLink()) continue;
            if ($file->isDir()) {
                $reason = self::walk($file->getPathname(), $depth + 1, $limit, $totals, $seen) ?? $reason;
                if ($limit < 0) return 'measurement_budget';
            } elseif ($file->isFile()) {
                $stat = @stat($file->getPathname());
                if ($stat === false || !$file->isReadable()) {
                    $reason = 'unreadable_area';
                    continue;
                }
                $inode = $stat['dev'] . ':' . $stat['ino'];
                if (isset($seen[$inode])) continue;
                $seen[$inode] = true;
                ++$totals['file_count'];
                $totals['bytes'] += $stat['size'];
            }
        }
        return $reason;
    }
}
