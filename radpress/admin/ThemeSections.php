<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Content\CollectionRepository;
use Batoi\Press\Core\Config;

/** Real Estate 1.2.0 predates section metadata. Its signed layouts read these collections directly. */
final class ThemeSections
{
    private const TEMPLATES = [
        'real-estate' => [
            'estate-home' => ['estate-home', 'estate-slides', 'estate-focus', 'estate-testimonials', 'estate-counters', 'estate-blog'],
            'estate-about' => ['estate-banners', 'estate-about', 'estate-values', 'estate-team'],
            'estate-services' => ['estate-banners', 'estate-services'],
            'estate-media' => ['estate-banners', 'estate-gallery'],
            'estate-contact' => ['estate-banners', 'estate-contact', 'estate-cards'],
        ],
    ];

    public static function isRealEstate(string $slug): bool
    {
        // The standalone and Exchange packages use different directory names.
        return in_array($slug, ['real-estate', 'real-estate-1-2-0'], true);
    }

    public static function forPage(Config $config, array $user, array $page): string
    {
        $theme = $config->site()['theme'] ?? 'default';
        $template = $page['template'] ?? '';
        $ids = self::TEMPLATES[self::isRealEstate($theme) ? 'real-estate' : $theme][$template] ?? [];
        if (!$ids) return '';
        $manager = in_array($user['role'] ?? '', ['owner', 'admin'], true);
        if (!$manager && ($user['role'] ?? '') !== 'editor') return '';
        $repository = new CollectionRepository($config->paths());
        $items = '';
        foreach ($ids as $id) {
            $collection = $repository->get($id);
            if (!$collection || (!$manager && !$collection['editors'])) continue;
            $records = $collection['records'];
            $url = '/admin/collections?id=' . rawurlencode($id);
            $title = preg_replace('/^Real Estate · (?:[^·]+ · )?/u', '', $collection['title']);
            $items .= '<li>' . AdminLayout::buttonLink($title, $url, 'database', true)
                . ' <small>' . count($collection['published']['rows'] ?? []) . ' published</small>';
            if (count($records) === 1) {
                $items .= ' ' . AdminLayout::buttonLink('Edit ' . $title, $url . '&action=record&record=' . rawurlencode((string)array_key_first($records)), 'edit', true);
            }
            $items .= '</li>';
        }
        if ($template === 'estate-home') $items .= '<li>' . AdminLayout::buttonLink('Journal posts', '/admin/posts', 'edit', true) . '</li>';
        if ($items === '') return '';
        return AdminLayout::section('Theme sections', '<ul>' . $items . '</ul>',
            'Edit these sections in Collections. An administrator publishes the changes. Page blocks below add content to the template.');
    }
}
