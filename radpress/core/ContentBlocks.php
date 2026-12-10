<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use RuntimeException;

final class ContentBlocks
{
    public function __construct(private readonly HtmlContent $html)
    {
    }

    public function body(array $blocks): string
    {
        $bodies = [];
        foreach ($blocks as $block) {
            if ($block['type'] === 'grid') $bodies[] = $this->body($block['cells']);
            elseif (in_array($block['type'], ['html', 'gallery'], true)) $bodies[] = $block['body'];
        }
        return implode("\n", $bodies);
    }

    public function normalize(mixed $value, string $fallbackBody, int $depth = 0): array
    {
        $allowed = ['html', 'posts', 'gallery', 'products', 'widget', 'form', 'plugin', 'grid', 'collection'];
        if (!is_array($value) || count($value) > 30) {
            throw new RuntimeException('Content blocks must be an array of at most 30 items.');
        }
        if (!array_is_list($value)) throw new RuntimeException('Content blocks must be an ordered list.');
        $encoded = json_encode($value);
        if ($encoded === false || strlen($encoded) > 1048576 || strlen($fallbackBody) > 1048576) {
            throw new RuntimeException('Content exceeds the 1 MiB content limit.');
        }
        $blocks = [];
        foreach ($value as $block) {
            if (!is_array($block)) throw new RuntimeException('Each content block must be an object.');
            foreach ($block as $key => $part) if ($key !== 'cells' && !is_scalar($part) && $part !== null) throw new RuntimeException('Invalid content block field.');
            $type = in_array(($block['type'] ?? ''), $allowed, true) ? (string)$block['type'] : 'html';
            if ($type === 'grid' && $depth > 0) throw new RuntimeException('Grid cells cannot contain nested grids.');
            if ($type === 'grid' && (!is_array($block['cells'] ?? null) || count($block['cells']) < 1 || count($block['cells']) > 12)) throw new RuntimeException('A grid needs between 1 and 12 cells.');
            $body = in_array($type, ['html', 'gallery'], true) ? $this->html->sanitize((string)($block['body'] ?? '')) : '';
            if ($type === 'gallery' && trim((string)($block['gallery_images'] ?? '')) !== '') {
                WidgetRenderer::normalizeList([['type'=>'image_gallery', 'title'=>'Gallery', 'gallery_images'=>(string)$block['gallery_images']]], true);
            }
            $container = filter_var($block['container'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $color = trim((string)($block['background_color'] ?? ''));
            $image = trim((string)($block['background_image'] ?? ''));
            if ($container && $color !== '' && !preg_match('/^#[0-9a-f]{6}$/iD', $color)) {
                throw new RuntimeException('Enter a six-digit HEX color for the block background.');
            }
            if ($container && $image !== '' && (strlen($image) > 2048 || !WidgetRenderer::safeUrl($image))) {
                throw new RuntimeException('Enter an HTTPS URL or a local path for the block background image.');
            }
            $blocks[] = [
                'type' => $type,
                'custom_class' => PageBlockRenderer::classNames((string)($block['custom_class'] ?? '')),
                'columns' => max(1, min(4, (int)($block['columns'] ?? 2))),
                'cells' => $type === 'grid' ? $this->normalize($block['cells'], '', $depth + 1) : [],
                'title' => substr(trim((string)($block['title'] ?? '')), 0, 160),
                'body' => $body,
                'category' => substr(trim((string)($block['category'] ?? '')), 0, 100),
                'limit' => max(1, min(24, (int)($block['limit'] ?? 6))),
                'gallery_images' => substr((string)($block['gallery_images'] ?? ''), 0, 8000),
                'widget' => substr(trim((string)($block['widget'] ?? '')), 0, 200),
                'form' => preg_match('/^[a-z][a-z0-9-]{0,63}$/D', (string)($block['form'] ?? '')) ? (string)$block['form'] : '',
                'plugin_block' => is_string($block['plugin_block'] ?? null) && preg_match('/^[a-z][a-z0-9-]{0,63}:[a-z][a-z0-9-]{0,63}$/D', $block['plugin_block']) ? $block['plugin_block'] : '',
                'show_image' => filter_var($block['show_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'show_date' => filter_var($block['show_date'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'show_read_more' => filter_var($block['show_read_more'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ] + ($type === 'collection' ? CollectionView::normalize($block) : [])
                + ($container ? ['container' => true, 'background_color' => strtoupper($color), 'background_image' => $image] : []);
        }
        if ($blocks === []) {
            $blocks[] = ['type' => 'html', 'title' => '', 'body' => $this->html->sanitize($fallbackBody), 'category' => '', 'limit' => 6, 'widget' => ''];
        }
        return $blocks;
    }
}
