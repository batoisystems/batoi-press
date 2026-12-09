<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\ProductRepository;
use Batoi\Press\Core\Slug;

final class SiteSearch
{
    public const QUERY_LIMIT = 120;
    private const PAGE_SIZE = 12;

    public function __construct(
        private readonly PageRepository $pages,
        private readonly PostRepository $posts,
        private readonly ProductRepository $products,
        private readonly string $homepage
    ) {
    }

    public function find(string $query, int $page): array
    {
        preg_match('/^.{0,' . self::QUERY_LIMIT . '}/us', trim($query), $bounded);
        $query = trim(preg_replace('/\s+/u', ' ', $bounded[0] ?? '') ?? '');
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', $query, $words);
        $terms = array_map(
            static fn(string $word): string => preg_quote($word, '~'),
            array_values(array_unique($words[0]))
        );
        if ($terms === []) return ['query' => $query, 'results' => [], 'count' => 0, 'page' => 1, 'lastPage' => 1];

        $matches = [];
        $phrase = '~' . preg_quote($query, '~') . '~iu';
        foreach (['Page', 'Post', 'Product'] as $type) {
            $records = match ($type) {
                'Page' => $this->pages->allPublished(),
                'Post' => $this->posts->allPublished(),
                'Product' => $this->products->published(),
            };
            foreach ($records as $record) {
                $slug = (string)($record['slug'] ?? '');
                if ($slug === '' || Slug::normalize($slug) !== $slug) continue;
                $title = (string)($record['title'] ?? $slug);
                $summary = self::plainText((string)($record['seo_description'] ?? '') . ' ' . (string)($record['subtitle'] ?? ''));
                $body = self::plainText((string)($record['body'] ?? ''));
                if ($type === 'Page' && is_array($record['blocks'] ?? null)) {
                    $body = trim(self::blockHeadings($record['blocks']) . ' ' . $body);
                }
                $score = $this->rank($title, $summary, $body, $terms, $phrase);
                if ($score === 0) continue;

                $matches[] = [
                    'title' => $title,
                    'type' => $type,
                    'excerpt' => self::excerpt($body, $summary, $terms),
                    'score' => $score,
                    'record' => array_intersect_key($record, array_flip(['slug', 'parent_slug', 'post_type'])),
                ];
            }
        }
        usort($matches, static fn(array $a, array $b): int => ($b['score'] <=> $a['score'])
            ?: strnatcasecmp($a['title'], $b['title'])
            ?: strcmp($a['type'], $b['type'])
            ?: strcmp($a['record']['slug'], $b['record']['slug']));

        $count = count($matches);
        $lastPage = max(1, (int)ceil($count / self::PAGE_SIZE));
        $page = max(1, min($page, $lastPage));
        $results = array_slice($matches, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $postUrls = $this->posts->publicPaths(array_column(array_filter(
            $results, static fn(array $result): bool => $result['type'] === 'Post'
        ), 'record'));
        foreach ($results as &$result) {
            $record = $result['record'];
            $slug = $record['slug'];
            $result['path'] = match ($result['type']) {
                'Page' => $slug === $this->homepage ? '/' : $this->pages->publicPath($record),
                'Post' => $postUrls[$slug],
                'Product' => '/product/' . rawurlencode($slug),
            };
            unset($result['record'], $result['score']);
        }
        unset($result);
        return compact('query', 'results', 'count', 'page', 'lastPage');
    }

    private function rank(string $title, string $summary, string $body, array $terms, string $phrase): int
    {
        $score = preg_match($phrase, $title) === 1 ? 12 : 0;
        foreach ($terms as $term) {
            $pattern = '~' . $term . '~iu';
            $weight = match (true) {
                preg_match($pattern, $title) === 1 => 8,
                preg_match($pattern, $summary) === 1 => 3,
                preg_match($pattern, $body) === 1 => 1,
                default => 0,
            };
            if ($weight === 0) return 0;
            $score += $weight;
        }
        return $score;
    }

    private static function plainText(string $html): string
    {
        $html = preg_replace('~</?(?:p|br|div|section|article|li|tr|td|th|h[1-6])\b[^>]*>~i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private static function blockHeadings(array $blocks): string
    {
        $headings = [];
        $blocks = array_slice($blocks, 0, 30);
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'grid' && is_array($block['cells'] ?? null)) {
                array_push($blocks, ...array_slice($block['cells'], 0, 12));
            }
        }
        foreach ($blocks as $block) {
            if (is_array($block) && is_string($block['title'] ?? null)
                && in_array($block['type'] ?? '', ['html', 'grid', 'gallery', 'posts', 'products'], true)) {
                $headings[] = $block['title'];
            }
        }
        return implode(' ', $headings);
    }

    private static function excerpt(string $body, string $summary, array $terms): string
    {
        $pattern = '~.{0,44}(?:' . implode('|', $terms) . ').{0,115}~iu';
        $text = $summary !== '' && preg_match($pattern, $summary) === 1 ? $summary : $body;
        if (preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            [$part, $offset] = $match[0];
            return ($offset > 0 ? '…' : '') . trim($part) . ($offset + strlen($part) < strlen($text) ? '…' : '');
        }
        $text = $summary !== '' ? $summary : $body;
        preg_match('/^.{0,160}/u', $text, $match);
        $excerpt = $match[0] ?? '';
        return rtrim($excerpt) . (strlen($excerpt) < strlen($text) ? '…' : '');
    }
}
