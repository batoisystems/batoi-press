<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Content\CollectionSchema;
use InvalidArgumentException;
use RuntimeException;

/** Starter schema 1 contains data only. Files always come from the inspected theme. */
final class ThemeStarterPackage
{
    public static function read(string $directory, string $slug, FileStore $files): array
    {
        if (is_link($directory) || is_link($directory . '/theme.json') || is_link($directory . '/starter.json')
            || !is_file($directory . '/starter.json') || filesize($directory . '/starter.json') > 1048576) {
            throw new RuntimeException('The sample content file is missing, linked or too large.');
        }
        $manifest = $files->readJson($directory . '/theme.json');
        $data = $files->readJson($directory . '/starter.json');
        if (($manifest['starter'] ?? '') !== 'starter.json' || ($manifest['slug'] ?? '') !== $slug
            || ($data['schema'] ?? null) !== 1 || ($data['theme'] ?? '') !== $slug
            || ($data['version'] ?? '') !== ($manifest['version'] ?? null)
            || array_diff(array_keys($data), ['schema','theme','version','homepage','collections','pages','posts','media','menu'])) {
            throw new RuntimeException('The sample data must match this theme, version and supported schema.');
        }
        foreach (['collections'=>50, 'media'=>200, 'pages'=>50, 'posts'=>100] as $key => $limit) {
            if (empty($data[$key]) || !is_array($data[$key]) || count($data[$key]) > $limit) {
                throw new RuntimeException("Missing or invalid sample $key.");
            }
        }
        $urls = [];
        foreach ($data['media'] as $name => $hash) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_-]{1,100}\.(png|webp|jpe?g)$/D', $name, $match)) {
                throw new RuntimeException('Invalid sample image name.');
            }
            $path = $directory . '/assets/img/' . $name;
            $type = match ($match[1]) { 'png'=>IMAGETYPE_PNG, 'webp'=>IMAGETYPE_WEBP, default=>IMAGETYPE_JPEG };
            if (is_link($directory . '/assets') || is_link(dirname($path)) || is_link($path) || !is_file($path)
                || !is_string($hash) || hash_file('sha256', $path) !== $hash || (@getimagesize($path)[2] ?? null) !== $type) {
                throw new RuntimeException("The sample image $name is missing or damaged.");
            }
            $urls['/assets/images/' . $slug . '/' . $name] = true;
        }

        $routes = ['/'=>true];
        foreach (['pages','posts'] as $kind) {
            $keys = ['slug','title','seo_title','seo_description'];
            $keys = array_merge($keys, $kind === 'pages' ? ['template'] : ['post_type','category','published_at','featured_image','featured_image_alt','body']);
            $seen = [];
            foreach ($data[$kind] as $entry) {
                self::strings($entry, $keys);
                $id = $entry['slug'];
                if (strlen($id) > 100 || $id === '' || Slug::normalize($id) !== $id || isset($seen[$id]) || trim($entry['title']) === '') {
                    throw new RuntimeException("Invalid or duplicate slug in sample $kind.");
                }
                $seen[$id] = true;
                if ($kind === 'pages') {
                    if (!isset($manifest['page_templates'][$entry['template']])) throw new RuntimeException("Missing page template for $id.");
                    $routes['/' . $id] = true;
                } else {
                    if (!isset($urls[$entry['featured_image']]) || !preg_match('/^[a-z][a-z0-9-]{0,59}$/D', $entry['post_type'])) {
                        throw new RuntimeException("Invalid post type or image for $id.");
                    }
                    $routes['/' . $entry['post_type']] = true;
                }
            }
            if ($kind === 'pages' && (!is_string($data['homepage'] ?? null) || !isset($seen[$data['homepage']]))) {
                throw new RuntimeException('Choose a homepage included in the sample pages.');
            }
        }
        $location = $data['menu']['location'] ?? null;
        $items = $data['menu']['items'] ?? null;
        if (!is_string($location) || !CollectionSchema::key($location) || !isset($manifest['menu_locations'][$location])
            || array_diff(array_keys($data['menu']), ['location','items'])
            || !is_array($items) || !$items || !array_is_list($items)) {
            throw new RuntimeException('The sample navigation requires a declared menu location and links.');
        }
        foreach ($items as $item) {
            self::strings($item, ['label','url']);
            if (!isset($routes[$item['url']])) throw new RuntimeException('The sample menu links to an unknown page.');
        }

        foreach ($data['collections'] as $id => $collection) {
            if (!is_string($id) || !CollectionSchema::key($id) || !is_string($collection['title'] ?? null)
                || array_diff(array_keys($collection), ['title','fields','rows'])
                || !is_array($collection['fields'] ?? null) || !is_array($collection['rows'] ?? null)
                || !$collection['rows'] || count($collection['rows']) > 500) {
                throw new RuntimeException('Invalid sample collection or record count.');
            }
            try {
                $fields = CollectionSchema::fields($collection['fields']);
                $records = [];
                foreach ($collection['rows'] as $row) {
                    if (!is_array($row) || array_diff_key($row, $fields)) throw new RuntimeException("Unexpected fields in $id.");
                    $values = CollectionSchema::row($fields, $row);
                    foreach ($values as $key => $value) {
                        if ($fields[$key]['type'] === 'media' && $value !== null && !isset($urls[$value])) {
                            throw new RuntimeException("Missing sample media for $id.");
                        }
                    }
                    $records[] = ['values'=>$values, 'archived'=>false];
                }
                CollectionSchema::unique($fields, $records);
            } catch (InvalidArgumentException $error) {
                throw new RuntimeException("Invalid sample collection $id. " . $error->getMessage(), 0, $error);
            }
        }
        return $data;
    }

    private static function strings(mixed $entry, array $keys): void
    {
        if (!is_array($entry) || count($entry) !== count($keys)) throw new RuntimeException('Unexpected sample content fields.');
        foreach ($keys as $key) {
            if (!is_string($entry[$key] ?? null)) throw new RuntimeException("Invalid sample field $key.");
        }
    }
}
