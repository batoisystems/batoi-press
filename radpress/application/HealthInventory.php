<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\{Paths, Slug};
use FilesystemIterator;
use RuntimeException;

/** A bounded metadata inventory doubles as a privacy guard for the cached report. */
final class HealthInventory
{
    public const MAX_ENTRIES = 2500;
    private const MAX_METADATA_BYTES = 16777216;

    public static function read(Paths $paths, int $now): array
    {
        clearstatcache(true);
        $records = ['page' => [], 'post' => []];
        $stamps = [];
        $bytes = $entries = 0;
        $nextChange = $now + 86400;
        $renderable = true;
        $renderBytes = 0;
        if (is_link($paths->contentPath())) throw new RuntimeException('Linked content inventory.');
        foreach (['page', 'post', 'product'] as $type) {
            $base = $paths->contentPath($type . 's');
            if (!file_exists($base)) continue;
            if (!is_dir($base) || is_link($base) || !is_readable($base)) throw new RuntimeException('Content inventory unavailable.');
            self::assertNoPendingWrite($paths, $type);
            foreach (new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS) as $entry) {
                if (++$entries > self::MAX_ENTRIES) throw new RuntimeException('Content inventory budget exceeded.');
                if ($entry->isLink()) throw new RuntimeException('Linked content inventory.');
                if (!$entry->isDir()) continue;
                $slug = $entry->getFilename();
                if (str_starts_with($slug, '.')) continue;
                if (Slug::normalize($slug) !== $slug || strlen($slug) > 240) {
                    throw new RuntimeException('Invalid content directory.');
                }
                $meta = $entry->getPathname() . '/meta.json';
                $body = $entry->getPathname() . '/body.html';
                if (is_link($meta) || is_link($body)) throw new RuntimeException('Linked content inventory.');
                if (!is_file($meta) || !is_file($body)) continue;
                $size = @filesize($meta);
                $bodySize = @filesize($body);
                if ($size === false || $bodySize === false || $size > 65536 || ($bytes += $size) > self::MAX_METADATA_BYTES) {
                    throw new RuntimeException('Content inventory budget exceeded.');
                }
                $json = @file_get_contents($meta, false, null, 0, 65537);
                $record = $json === false ? null : json_decode($json, true);
                if (!is_array($record) || ($record['slug'] ?? '') !== $slug || strlen($json) !== $size) {
                    throw new RuntimeException('Content metadata unavailable.');
                }
                $stamps[$type . '/' . $slug] = hash('sha256', $json) . ':' . implode(':', array_intersect_key(
                    @stat($body) ?: [], array_flip(['ino', 'size', 'mtime', 'ctime'])
                ));
                if ($type !== 'product') {
                    // Keep only routing, publication and assessment inputs in the in-memory catalog.
                    $records[$type][$slug] = array_intersect_key($record, array_flip([
                        'id', 'slug', 'parent_slug', 'post_type', 'status', 'publish_at', 'published_at',
                        'unpublish_at', 'comments_closed', 'seo_description', 'visibility', 'restricted',
                    ])) + ['password' => !empty($record['password']), '_body_bytes' => $bodySize, '_has_blocks' => !empty($record['blocks'])];
                    $stamps[$type . '/' . $slug] .= ':' . (int)PublicationState::isPublic($record, $now);
                }
                if ($type !== 'page' && ($type === 'product' ? ($record['status'] ?? '') === 'published' : PublicationState::isPublic($record, $now))) $renderBytes += $bodySize;
                foreach ([$record['publish_at'] ?? $record['published_at'] ?? '', $record['unpublish_at'] ?? ''] as $date) {
                    $at = strtotime((string)$date, $now);
                    if ($at !== false && $at > $now) $nextChange = min($nextChange, $at);
                }
            }
            self::assertNoPendingWrite($paths, $type);
        }
        if ($renderBytes > 4194304) $renderable = false;
        ksort($stamps);
        foreach ($records as &$group) ksort($group);
        unset($group);
        return ['records' => $records, 'fingerprint' => hash('sha256', json_encode($stamps, JSON_THROW_ON_ERROR)),
            'next_change' => $nextChange, 'renderable' => $renderable];
    }

    private static function assertNoPendingWrite(Paths $paths, string $type): void
    {
        $path = $paths->dataPath('integrations/content-transactions/' . $type . '.json');
        if (!is_file($path)) return;
        $prefix = @file_get_contents($path, false, null, 0, 128);
        if ($prefix === false || !preg_match('/^\{\s*"state"\s*:\s*"(?:committed|rolled_back)"/', $prefix)) {
            throw new RuntimeException('Content transaction in progress.');
        }
    }
}
