<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Core\CollectionView;

final class CollectionFields
{
    public static function render(
        array $block,
        array $collections,
        array $layouts,
        string $prefix,
        string $suffix,
        string $condition,
        string $collectionLabel = 'Collection'
    ): string {
        $id = (string)($block['collection'] ?? '');
        $select = function (string $label, string $key, array $options, string $default = '') use ($block, $prefix, $suffix): string {
            $value = (string)($block[$key] ?? $default);
            if ($value !== '' && !isset($options[$value])) $options[$value] = $value . ' (saved)';
            $items = '';
            foreach ($options as $option => $name) $items .= '<option value="' . AdminLayout::e((string)$option) . '"' . ((string)$option === $value ? ' selected' : '') . '>' . AdminLayout::e($name) . '</option>';
            return '<label>' . $label . '<select name="' . $prefix . $key . $suffix . '" data-bp-' . str_replace('_', '-', $key) . '>' . $items . '</select></label>';
        };
        $fields = $collections[$id]['fields'] ?? [];
        return '<fieldset class="bp-field-wide bp-collection-fieldset" data-bp-collection-options ' . $condition . '="collection"><legend>Collection view</legend><div class="bp-form-grid">'
            . $select($collectionLabel, 'collection', ['' => 'Choose a collection'] + array_map(static fn (array $collection): string => $collection['title'], $collections))
            . $select('Layout', 'collection_layout', $layouts, 'cards')
            . $select('Filter field', 'collection_filter', ['' => 'All records'] + $fields)
            . '<label>Filter equals<input name="' . $prefix . 'collection_value' . $suffix . '" maxlength="2000" value="' . AdminLayout::e((string)($block['collection_value'] ?? '')) . '" data-bp-collection-value></label>'
            . $select('Sort field', 'collection_sort', ['' => 'Entry order'] + $fields)
            . $select('Sort direction', 'collection_order', ['asc' => 'Ascending', 'desc' => 'Descending'], 'asc')
            . '<label class="bp-field-wide">Display fields<input name="' . $prefix . 'collection_fields' . $suffix . '" value="' . AdminLayout::e((string)($block['collection_fields'] ?? '')) . '" data-bp-collection-selected-fields placeholder="All public fields"><span class="bp-field-help">Enter comma-separated field keys in display order.</span></label>'
            . '<div class="bp-field-wide" data-bp-collection-field-picker hidden></div>'
            . $select('Visitor search', 'collection_search', ['0' => 'Off', '1' => 'On'], '0')
            . $select('Visitor filter field', 'collection_facet', ['' => 'No visitor filter'] + $fields)
            . $select('Records per page', 'collection_page_size', CollectionView::PAGE_SIZES, '0')
            . '<small class="bp-field-wide bp-field-help">Cards, list, and table include visitor controls. Custom layouts can provide their own.</small>'
            . '</div></fieldset>';
    }
}
