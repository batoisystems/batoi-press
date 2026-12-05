<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Content\{CollectionRepository, CollectionSchema};
use InvalidArgumentException;

final class CollectionView
{
    public const LAYOUTS = ['cards' => 'Cards', 'list' => 'List', 'table' => 'Table'];
    public const PAGE_SIZES = [0 => 'Show all', 10 => '10', 25 => '25', 50 => '50', 100 => '100'];
    public const BLOCK_FIELDS = ['collection', 'collection_layout', 'collection_fields', 'collection_filter', 'collection_value', 'collection_sort', 'collection_order',
        'collection_search', 'collection_facet', 'collection_page_size'];
    private array $snapshots = [];

    public function __construct(private readonly Paths $paths, private readonly array $site) {}

    public static function normalize(array $block): array
    {
        $id = trim((string)($block['collection'] ?? ''));
        $layout = trim((string)($block['collection_layout'] ?? 'cards')) ?: 'cards';
        $filter = trim((string)($block['collection_filter'] ?? ''));
        $sort = trim((string)($block['collection_sort'] ?? ''));
        $order = (string)($block['collection_order'] ?? 'asc') ?: 'asc';
        $facet = trim((string)($block['collection_facet'] ?? ''));
        $search = (string)($block['collection_search'] ?? '') ?: '0';
        $pageSize = (string)($block['collection_page_size'] ?? '') ?: '0';
        if (!CollectionSchema::key($id) || !CollectionSchema::key($layout) || ($filter !== '' && !CollectionSchema::key($filter))
            || ($sort !== '' && !CollectionSchema::key($sort)) || !in_array($order, ['asc', 'desc'], true)
            || ($facet !== '' && !CollectionSchema::key($facet)) || !in_array($search, ['0', '1'], true) || !isset(self::PAGE_SIZES[$pageSize])) {
            throw new InvalidArgumentException('Choose a collection and valid view settings.');
        }
        $selected = preg_split('/\s*,\s*/', trim((string)($block['collection_fields'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($selected) > CollectionSchema::MAX_FIELDS) throw new InvalidArgumentException('Too many collection fields selected.');
        foreach ($selected as $field) if (!CollectionSchema::key($field)) throw new InvalidArgumentException('Choose valid collection field keys.');
        return array_combine(self::BLOCK_FIELDS, [$id, $layout, implode(',', array_unique($selected)), $filter,
            CollectionSchema::text((string)($block['collection_value'] ?? ''), CollectionSchema::MAX_VALUE), $sort, $order, $search, $facet, $pageSize]);
    }

    public function render(array $block, ?array $preview = null): string
    {
        $id = (string)($block['collection'] ?? '');
        if ($preview === null) {
            if (!array_key_exists($id, $this->snapshots)) $this->snapshots[$id] = (new CollectionRepository($this->paths))->get($id)['published'] ?? null;
            $snapshot = $this->snapshots[$id];
        } else $snapshot = $preview;
        if ($snapshot === null) return '';
        $fields = $snapshot['fields'];
        $rows = $snapshot['rows'];
        $filter = (string)($block['collection_filter'] ?? '');
        if ($filter !== '') {
            if (!isset($fields[$filter])) return '';
            try { $wanted = CollectionSchema::value($fields[$filter], $block['collection_value'] ?? ''); }
            catch (InvalidArgumentException) { return ''; }
            $rows = array_values(array_filter($rows, static fn (array $row): bool => ($row[$filter] ?? null) === $wanted));
        }
        $sort = (string)($block['collection_sort'] ?? '');
        if (isset($fields[$sort])) {
            $direction = ($block['collection_order'] ?? 'asc') === 'desc' ? -1 : 1;
            usort($rows, static fn (array $a, array $b): int =>
                self::compareValues($a[$sort] ?? null, $b[$sort] ?? null, $fields[$sort]['type'], $direction));
        }
        $facet = (string)($block['collection_facet'] ?? '');
        $facetLabel = $fields[$facet]['label'] ?? '';
        $facetValues = $facetLabel === '' ? [] : array_map(static fn (array $row): string => $row[$facet] ?? '', $rows);
        $selected = (string)($block['collection_fields'] ?? '');
        if ($selected !== '') {
            $ordered = [];
            foreach (explode(',', $selected) as $key) if (isset($fields[$key])) $ordered[$key] = $fields[$key];
            $fields = $ordered;
        }
        if ($fields === []) return '';
        $items = array_map(static fn (array $row): array => array_intersect_key($row, $fields), $rows);
        $labels = array_map(static fn (array $field): array => array_intersect_key($field, ['label' => true, 'type' => true]), $fields);
        return ThemePartial::renderCollection($this->paths, $this->site, (string)($block['collection_layout'] ?? 'cards'), [
            'title' => (string)($block['title'] ?? ''), 'fields' => $labels, 'items' => $items,
            'controls' => ['search' => !empty($block['collection_search']), 'facet_label' => $facetLabel,
                'facet_values' => $facetValues, 'page_size' => (int)($block['collection_page_size'] ?? 0)],
        ]);
    }

    public static function compareValues(?string $left, ?string $right, string $type, int $direction): int
    {
        if ($left === null || $right === null) return ($left === null) <=> ($right === null);
        return $direction * ($type === 'number' ? self::compareNumbers($left, $right) : strnatcasecmp($left, $right));
    }

    public static function fieldIssues(array $block, array $fields): array
    {
        $issues = [];
        $filter = (string)($block['collection_filter'] ?? '');
        if ($filter !== '') {
            try {
                if (!isset($fields[$filter])) throw new InvalidArgumentException();
                CollectionSchema::value($fields[$filter], $block['collection_value'] ?? '');
            } catch (InvalidArgumentException) {
                $issues[] = 'The view will be hidden because its filter on ' . $filter . ' is unavailable or invalid.';
            }
        }
        $sort = (string)($block['collection_sort'] ?? '');
        if ($sort !== '' && !isset($fields[$sort])) $issues[] = 'The sort field ' . $sort . ' will be unavailable.';
        $facet = (string)($block['collection_facet'] ?? '');
        if ($facet !== '' && !isset($fields[$facet])) $issues[] = 'The visitor filter on ' . $facet . ' will be unavailable.';
        $selected = array_filter(explode(',', (string)($block['collection_fields'] ?? '')));
        $missing = array_diff($selected, array_keys($fields));
        if ($missing !== []) $issues[] = 'Display fields will be unavailable (' . implode(', ', $missing) . ').';
        if ($fields === [] || ($selected !== [] && count($missing) === count($selected))) $issues[] = 'The view will have no display fields.';
        return $issues;
    }

    private static function compareNumbers(string $left, string $right): int
    {
        $aNegative = $left[0] === '-';
        $bNegative = $right[0] === '-';
        if ($aNegative !== $bNegative) return $bNegative <=> $aNegative;
        $magnitude = static function (string $value): string {
            $parts = explode('.', ltrim($value, '-'), 2);
            return str_pad($parts[0], 12, '0', STR_PAD_LEFT) . str_pad($parts[1] ?? '', 8, '0');
        };
        return ($aNegative ? -1 : 1) * strcmp($magnitude($left), $magnitude($right));
    }
}
