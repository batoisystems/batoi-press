<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

final class PostCategoryView
{
    public const LAYOUTS = ['grid' => 'Grid', 'block' => 'Block', 'cards' => 'Cards'];
    public const ARCHIVE_LAYOUTS = self::LAYOUTS + ['table' => 'Table'];

    public static function archiveOverride(array $site, string $archive, string $category): ?string
    {
        $layouts = (array)($site['post_archive_layouts'] ?? []);
        foreach (array_unique([self::url($archive, $category), $archive]) as $scope) {
            $layout = $layouts[$scope] ?? null;
            if (is_string($layout) && isset(self::ARCHIVE_LAYOUTS[$layout])) return $layout;
        }
        return null;
    }

    public static function options(array $saved): array
    {
        $layout = (string)($saved['layout'] ?? 'grid');
        return [
            'layout' => isset(self::LAYOUTS[$layout]) ? $layout : 'grid',
            'show_image' => filter_var($saved['show_image'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'show_author' => filter_var($saved['show_author'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'show_date' => filter_var($saved['show_date'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function categories(array $posts): array
    {
        $categories = array_unique(array_filter(array_column($posts, 'category'), static fn(mixed $value): bool => is_string($value) && $value !== ''));
        natcasesort($categories);
        return array_values($categories);
    }

    public static function filter(string $archive, array $categories, string $selected): string
    {
        if ($categories === []) return '';

        $html = '<search aria-label="Filter posts by category" data-bp-post-category-filter>'
            . '<form class="bp-category-filter" method="get" action="' . \bp_attr(\bp_url($archive)) . '">'
            . '<label>Category <select name="category"><option value="">All categories</option>';
        foreach ($categories as $category) {
            $html .= '<option value="' . \bp_attr($category) . '"' . ($category === $selected ? ' selected' : '') . '>'
                . \bp_esc($category) . '</option>';
        }

        return $html . '</select></label><button type="submit" class="bp-button bp-button-secondary">Apply</button></form></search>';
    }

    public static function url(string $archive, string $category, int $page = 1): string
    {
        $query = [];
        if ($category !== '') $query['category'] = $category;
        if ($page > 1) $query['page'] = $page;
        return $archive . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
