<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

final class PostCategoryView
{
    public const LAYOUTS = ['grid' => 'Grid', 'block' => 'Block', 'cards' => 'Cards'];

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

    public static function url(string $archive, string $category, int $page = 1): string
    {
        $query = [];
        if ($category !== '') $query['category'] = $category;
        if ($page > 1) $query['page'] = $page;
        return $archive . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }
}
