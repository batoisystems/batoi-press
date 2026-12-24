<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use DateTimeImmutable;
use RuntimeException;

final class WidgetRenderer
{
    public const LIMIT = 50;
    public const TYPES = ['html' => 'Custom HTML', 'recent_posts' => 'Recent Posts', 'tag_cloud' => 'Tag Cloud', 'image_gallery' => 'Image Gallery', 'activity_calendar' => 'Activity Calendar', 'subscribe' => 'Subscribe', 'collection' => 'Collection', 'countdown' => 'Countdown Timer'];
    public const TARGETS = ['all_sidebars', 'left_sidebar', 'right_sidebar', 'custom'];
    public const OPTIONS = [
        'recent_posts' => ['post_category', 'post_layout', 'post_columns', 'post_limit', 'post_order', 'post_slider', 'post_image', 'post_date'],
        'image_gallery' => ['gallery_layout', 'gallery_limit', 'gallery_order', 'gallery_lightbox', 'gallery_autoplay', 'gallery_interval'],
        'collection' => CollectionView::BLOCK_FIELDS,
        'countdown' => ['countdown_at'],
    ];

    /** Shared editor/machine normalization; strict mode rejects rather than discards unsupported input. */
    public static function normalizeList(array $rows, bool $strict = false): array
    {
        if ($strict && (!array_is_list($rows) || count($rows) > self::LIMIT)) throw new RuntimeException('Supply at most 50 ordered widgets.');
        $widgets = [];
        $titles = [];
        $html = new HtmlContent();
        foreach ($rows as $row) {
            if (!is_array($row)) throw new RuntimeException('Each widget must be an object.');
            $rawType = is_string($row['type'] ?? null) ? $row['type'] : '';
            if ($strict) {
                $bounds = ['type' => 30, 'target' => 30, 'title' => 200, 'body' => 60000, 'gallery_images' => 8000, 'subscribe_url' => 2048] + array_fill_keys(self::OPTIONS[$rawType] ?? [], 200);
                if ($rawType === 'collection') $bounds = array_replace($bounds, ['collection_value' => 2000, 'collection_fields' => 4000]);
                foreach ($row as $field => $value) {
                    if (!isset($bounds[$field]) || !is_string($value) || strlen($value) > $bounds[$field]) throw new RuntimeException('Invalid widget field.');
                }
                if (!isset(self::TYPES[$rawType]) || !in_array($row['target'] ?? 'all_sidebars', self::TARGETS, true)) throw new RuntimeException('Unsupported widget type or target.');
            }
            $type = isset(self::TYPES[$rawType]) ? $rawType : 'html';
            $target = in_array($row['target'] ?? '', self::TARGETS, true) ? (string)$row['target'] : 'all_sidebars';
            $title = trim((string)($row['title'] ?? ''));
            if ($type === 'recent_posts' && $title === '') $title = 'Recent posts';
            if (strlen($title) > 200) throw new RuntimeException('Widget titles may contain up to 200 bytes.');
            $body = $html->sanitize((string)($row['body'] ?? ''));
            $gallery = substr(trim((string)($row['gallery_images'] ?? '')), 0, 8000);
            $subscribe = trim((string)($row['subscribe_url'] ?? ''));
            if ($subscribe !== '' && (!self::safeUrl($subscribe) || !str_starts_with(strtolower($subscribe), 'https://'))) throw new RuntimeException('Newsletter signup URLs must be valid HTTPS URLs.');
            if ($strict || $type === 'image_gallery') {
                $urls = $subscribe === '' ? [] : [$subscribe];
                if ($gallery !== '') {
                    $lines = explode("\n", $gallery);
                    if (count($lines) > 24) throw new RuntimeException('A gallery supports at most 24 images.');
                    foreach ($lines as $line) if (trim($line) !== '') $urls[] = trim(explode('|', $line, 2)[0]);
                }
                foreach ($urls as $url) {
                    $parts = parse_url($url);
                    if (!self::safeUrl($url) || $parts === false || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f\\\\]/', rawurldecode($url)) || str_starts_with(rawurldecode($url), '//')) throw new RuntimeException('Widget links must be safe internal or HTTPS URLs without credentials.');
                }
            }
            $needsBody = in_array($type, ['html', 'image_gallery', 'subscribe'], true);
            if (($type === 'image_gallery' && self::galleryImages($gallery) !== []) || ($type === 'subscribe' && $subscribe !== '')) $needsBody = false;
            if ($title === '' || ($needsBody && $body === '')) {
                if ($strict) throw new RuntimeException('Each widget needs a title and any content required by its type.');
                continue;
            }
            $key = strtolower($title);
            if (isset($titles[$key]) && ($strict || $type === 'recent_posts')) {
                throw new RuntimeException('Choose a different title for each widget.');
            }
            $titles[$key] = true;
            $widget = ['type' => $type, 'title' => $title, 'target' => $target];
            if ($type !== 'recent_posts') $widget += ['body' => $body, 'gallery_images' => $gallery, 'subscribe_url' => $subscribe];
            $widgets[] = $widget + self::normalizeOptions($type, $row);
        }
        if (!array_filter($widgets, static fn (array $widget): bool => $widget['type'] === 'recent_posts')) array_unshift($widgets, ['type' => 'recent_posts', 'title' => 'Recent posts', 'target' => 'all_sidebars']);
        if (count($widgets) > self::LIMIT) throw new RuntimeException('The 50 widget limit includes the built-in Recent Posts widget.');
        return $widgets;
    }

    private static function normalizeOptions(string $type, array $row): array
    {
        $chosen = array_intersect_key($row, array_fill_keys(self::OPTIONS[$type] ?? [], true));
        foreach ($chosen as $value) {
            if (!is_scalar($value)) throw new RuntimeException('Enter valid widget options.');
        }
        $select = static fn(string $key, array $options, string $default): string => in_array($chosen[$key] ?? '', $options, true) ? $chosen[$key] : $default;
        $integer = static fn(string $key, int $default, int $min, int $max): string => (string)max($min, min($max, (int)($chosen[$key] ?? $default)));
        $flag = static fn(string $key): string => filter_var($chosen[$key] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';

        if ($type === 'recent_posts' && $chosen !== []) {
            return [
                'post_category' => substr(trim((string)($chosen['post_category'] ?? '')), 0, 200),
                'post_layout' => $select('post_layout', ['links', 'cards', 'block'], 'links'),
                'post_columns' => $integer('post_columns', 1, 1, 4),
                'post_limit' => $integer('post_limit', 5, 1, 24),
                'post_order' => $select('post_order', ['newest', 'oldest'], 'newest'),
                'post_slider' => $flag('post_slider'),
                'post_image' => $flag('post_image'),
                'post_date' => $flag('post_date'),
            ];
        }
        if ($type === 'image_gallery' && $chosen !== []) {
            return [
                'gallery_layout' => $select('gallery_layout', ['grid', 'slider'], 'grid'),
                'gallery_limit' => $integer('gallery_limit', 24, 1, 24),
                'gallery_order' => $select('gallery_order', ['added', 'reverse'], 'added'),
                'gallery_lightbox' => $flag('gallery_lightbox'),
                'gallery_autoplay' => $flag('gallery_autoplay'),
                'gallery_interval' => $integer('gallery_interval', 5000, 1000, 60000),
            ];
        }
        if ($type === 'collection') {
            try {
                $options = CollectionView::normalize($chosen);
            } catch (\InvalidArgumentException $error) {
                throw new RuntimeException($error->getMessage(), 0, $error);
            }
            return $options;
        }
        if ($type === 'countdown') {
            $date = trim((string)($chosen['countdown_at'] ?? ''));
            $parsed = DateTimeImmutable::createFromFormat(DATE_ATOM, $date);
            if ($parsed === false || $parsed->format(DATE_ATOM) !== $date) {
                throw new RuntimeException('Enter a countdown date and time with a UTC offset, such as 2027-01-01T09:00:00+05:30.');
            }
            return ['countdown_at' => $date];
        }
        return [];
    }

    public static function galleryImages(string $source): array
    {
        $images = [];
        foreach (array_slice(explode("\n", $source), 0, 24) as $line) {
            [$url, $alt] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            if (self::safeUrl($url)) $images[] = ['url'=>$url,'alt'=>$alt];
        }
        return $images;
    }

    public static function safeUrl(string $url, bool $allowHttp = false): bool
    {
        return !preg_match('/[\x00-\x20\x7f\\\\]/', $url) && ((str_starts_with($url,'/') && !str_starts_with($url,'//')) || (filter_var($url,FILTER_VALIDATE_URL) && (str_starts_with(strtolower($url), 'https://') || ($allowHttp && str_starts_with(strtolower($url), 'http://')))));
    }

    public static function render(array $widget, array $posts, array $urls, ?Paths $paths = null, array $site = []): string
    {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $type = $widget['type'] ?? 'html';
        if ($type === 'recent_posts') return self::postList($widget, $posts, $urls, $site);
        if ($type === 'image_gallery' && !empty($widget['gallery_images'])) return self::gallery($widget);
        if ($type === 'collection' && $paths !== null) return (new CollectionView($paths, $site))->render($widget);
        if ($type === 'countdown' && !empty($widget['countdown_at'])) {
            $date = (string)$widget['countdown_at'];
            return '<p><time data-bp-countdown datetime="' . $e($date) . '">' . $e(DateFormat::display($date, $site, 'datetime')) . '</time></p>';
        }
        if ($type === 'subscribe' && !empty($widget['subscribe_url']) && self::safeUrl((string)$widget['subscribe_url'])) {
            return '<a class="bp-button" href="' . $e((string)$widget['subscribe_url']) . '">Subscribe to newsletter <span aria-hidden="true">↗</span></a>';
        }
        if ($type === 'activity_calendar') {
            $month = new DateTimeImmutable('first day of this month midnight');
            $entries = [];
            foreach ($posts as $post) {
                try { $date = new DateTimeImmutable((string)($post['published_at'] ?? '')); } catch (\Exception) { continue; }
                if (empty($post['published_at']) || $date->format('Y-m') !== $month->format('Y-m')) continue;
                $url = (string)($urls[(string)($post['slug'] ?? '')] ?? '');
                if (self::safeUrl($url)) $entries[(int)$date->format('j')][] = ['title'=>(string)($post['title'] ?? 'Untitled'), 'url'=>$url];
            }
            $body = '<table class="bp-widget-calendar"><caption>' . $e($month->format('F Y')) . '</caption><thead><tr>';
            foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $day) $body .= '<th scope="col">' . $day . '</th>';
            $body .= '</tr></thead><tbody><tr>';
            $offset = (int)$month->format('N') - 1;
            $days = (int)$month->format('t');
            $cells = (int)ceil(($offset + $days) / 7) * 7;
            for ($cell=0; $cell<$cells; $cell++) {
                if ($cell > 0 && $cell % 7 === 0) $body .= '</tr><tr>';
                $day = $cell - $offset + 1;
                $body .= '<td>';
                if ($day >= 1 && $day <= $days) {
                    $body .= '<span>' . $day . '</span>';
                    foreach ($entries[$day] ?? [] as $entry) $body .= '<a title="' . $e($entry['title']) . '" href="' . $e($entry['url']) . '">' . $e($entry['title']) . '</a>';
                }
                $body .= '</td>';
            }
            return $body . '</tr></tbody></table>';
        }
        return (new HtmlContent())->sanitize((string)($widget['body'] ?? ''));
    }

    private static function url(string $path): string
    {
        return function_exists('bp_url') ? \bp_url($path) : $path;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function postList(array $widget, array $posts, array $urls, array $site): string
    {
        $category = (string)($widget['post_category'] ?? '');
        if ($category !== '') $posts = array_values(array_filter($posts, static fn(array $post): bool => (string)($post['category'] ?? '') === $category));
        if (($widget['post_order'] ?? '') === 'oldest') $posts = array_reverse($posts);
        $posts = array_slice($posts, 0, max(1, min(24, (int)($widget['post_limit'] ?? 5))));
        $layout = (string)($widget['post_layout'] ?? 'links');
        $showImage = ($widget['post_image'] ?? '0') === '1';
        $showDate = ($widget['post_date'] ?? '0') === '1';
        $columns = max(1, min(4, (int)($widget['post_columns'] ?? 1)));
        $slider = ($widget['post_slider'] ?? '0') === '1' && count($posts) > $columns;
        $simple = $layout === 'links' && !$slider && !$showImage && $columns === 1;
        $items = [];
        foreach ($posts as $post) {
            $slug = (string)($post['slug'] ?? '');
            $url = self::escape(self::url((string)($urls[$slug] ?? ('/blog/' . rawurlencode($slug)))));
            $title = self::escape((string)($post['title'] ?? 'Untitled'));
            $image = (string)($post['featured_image'] ?? '');
            $image = $showImage && self::safeUrl($image, true)
                ? '<img loading="lazy" decoding="async" sizes="auto, 100vw" src="' . self::escape(self::url($image)) . '" alt="' . self::escape((string)($post['featured_image_alt'] ?? '')) . '">'
                : '';
            $link = '<a href="' . $url . '">' . $title . '</a>';
            $date = '';
            if ($showDate && !empty($post['published_at'])) {
                $published = (string)$post['published_at'];
                $date = ' <time class="bp-widget-post-date" datetime="' . self::escape($published) . '">'
                    . self::escape(DateFormat::display($published, $site)) . '</time>';
            }
            $summary = (string)($post['subtitle'] ?? '');
            $items[] = $simple ? '<li>' . $link . $date . '</li>' : '<article class="bp-widget-post bp-widget-post-' . (in_array($layout, ['cards', 'block'], true) ? $layout : 'links') . '"'
                . ($slider ? ' data-uif-role="slide"' : '') . '>' . $image . '<h3>' . $link . '</h3>' . $date
                . ($layout !== 'links' && $summary !== '' ? '<p>' . self::escape($summary) . '</p>' : '') . '</article>';
        }
        if ($items === []) return '<p>No published posts in this selection.</p>';
        $body = implode('', $items);
        if ($simple) return '<ol>' . $body . '</ol>';
        if ($slider) return self::carousel($body, (string)($widget['title'] ?? 'Recent posts'), $columns);
        return '<div class="bp-widget-grid" style="--bp-widget-columns:' . $columns . '">' . $body . '</div>';
    }

    private static function gallery(array $widget): string
    {
        $images = self::galleryImages((string)$widget['gallery_images']);
        if (($widget['gallery_order'] ?? '') === 'reverse') $images = array_reverse($images);
        $images = array_slice($images, 0, max(1, min(24, (int)($widget['gallery_limit'] ?? 24))));
        $slider = ($widget['gallery_layout'] ?? '') === 'slider' && count($images) > 1;
        $lightbox = ($widget['gallery_lightbox'] ?? '0') === '1';
        $label = (string)($widget['title'] ?? 'Image gallery');
        $body = '';
        foreach ($images as $image) {
            $url = self::escape(self::url($image['url']));
            $alt = self::escape($image['alt']);
            $photo = '<img loading="lazy" decoding="async" src="' . $url . '" alt="' . $alt . '">';
            if ($lightbox) $photo = '<a href="' . $url . '" data-uif-role="item" aria-label="' . ($alt !== '' ? $alt : 'Open image') . '">' . $photo . '</a>';
            $body .= '<figure' . ($slider ? ' class="uif-carousel-slide" data-uif-role="slide"' : '') . '>' . $photo . '</figure>';
        }
        if ($slider) {
            $body = self::carousel($body, $label, 1, ($widget['gallery_autoplay'] ?? '0') === '1', (int)($widget['gallery_interval'] ?? 5000));
        } else {
            $body = '<div class="bp-widget-gallery">' . $body . '</div>';
        }
        if (!$lightbox || $images === []) return $body;
        return '<div data-bp-widget-uif data-uif="lightbox" aria-label="' . self::escape($label) . '">' . $body
            . '<div class="uif-lightbox-dialog" data-uif-role="dialog" aria-label="Image preview" hidden>'
            . '<div class="uif-lightbox-toolbar"><button type="button" class="uif-btn" data-uif-action="previous">Previous image</button>'
            . '<button type="button" class="uif-btn" data-uif-action="close">Close image</button>'
            . '<button type="button" class="uif-btn" data-uif-action="next">Next image</button></div>'
            . '<img class="uif-lightbox-image" data-uif-role="image" alt=""></div></div>';
    }

    private static function carousel(string $slides, string $label, int $columns, bool $autoplay = false, int $interval = 5000): string
    {
        $timing = $autoplay ? ' data-uif-autoplay="true" data-uif-interval="' . max(1000, min(60000, $interval)) . '"' : '';
        return '<div class="uif-carousel bp-widget-carousel" data-bp-widget-uif data-uif="carousel" tabindex="0" aria-label="' . self::escape($label)
            . '" data-uif-items-per-slide="' . $columns . '" data-uif-step="' . $columns . '"' . $timing . '>'
            . '<div class="bp-widget-carousel-track">' . $slides . '</div>'
            . '<div class="uif-carousel-controls"><button type="button" class="uif-btn" data-uif-action="previous">Previous</button>'
            . '<button type="button" class="uif-btn" data-uif-action="next">Next</button>'
            . ($autoplay ? '<button type="button" class="uif-btn" data-uif-action="toggle-autoplay">Pause slides</button>' : '')
            . '</div><p data-uif-role="status" aria-live="polite"></p></div>';
    }
}
