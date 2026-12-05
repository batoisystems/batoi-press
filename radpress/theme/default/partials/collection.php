<?php
$cell = static function (?string $value, string $type) use ($escape): string {
    if ($value === null || $value === '') return '';
    if ($type === 'url' || $type === 'media') {
        $url = $escape(function_exists('bp_url') ? bp_url($value) : $value);
        if ($type === 'media' && preg_match('/\.(avif|gif|jpe?g|png|svg|webp)$/iD', $value)) return '<img src="' . $url . '" loading="lazy" alt="">';
        return '<a href="' . $url . '">' . $escape($value) . '</a>';
    }
    return nl2br($escape($value), false);
};
$headKey = array_key_first($fields);
$interactive = $items !== [] && ($controls['search'] || $controls['facet_values'] !== [] || $controls['page_size'] > 0);
$facets = array_values(array_unique(array_filter($controls['facet_values'], static fn (string $value): bool => $value !== '')));
natcasesort($facets);
$itemAttributes = static function (int $index) use ($interactive, $controls, $escape): string {
    if (!$interactive) return '';
    return ' data-bp-collection-item data-bp-collection-category="' . $escape($controls['facet_values'][$index] ?? '') . '"';
};
?>
<section class="bp-content-block bp-collection"<?= $interactive ? ' data-bp-public-collection="' . $controls['page_size'] . '"' : '' ?>>
    <?php if ($title !== ''): ?><h2><?= $escape($title) ?></h2><?php endif; ?>
    <?php if ($interactive): ?>
        <div class="bp-collection-controls" data-bp-collection-controls hidden>
            <?php if ($controls['search']): ?><label>Search records <input type="search" data-bp-public-collection-search></label><?php endif; ?>
            <?php if ($facets !== []): ?>
                <label><?= $escape($controls['facet_label']) ?> <select data-bp-public-collection-facet>
                    <option value="">All</option>
                    <?php foreach ($facets as $facet): ?><option value="<?= $escape($facet) ?>"><?= $escape($facet) ?></option><?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <p role="status" data-bp-public-collection-status></p>
        </div>
    <?php endif; ?>
    <?php if ($items === []): ?><p>No records to display.</p>
    <?php elseif ($layout === 'table'): ?>
        <div class="bp-collection-table"><table>
            <thead><tr><?php foreach ($fields as $field): ?><th scope="col"><?= $escape($field['label']) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($items as $index => $item): ?><tr<?= $itemAttributes($index) ?>>
                <?php foreach ($fields as $key => $field): ?><td><?= $cell($item[$key] ?? null, $field['type']) ?></td><?php endforeach; ?>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php else: ?>
        <ul class="bp-collection-<?= $escape($layout) ?>" role="list">
            <?php foreach ($items as $index => $item): ?>
                <li<?= $itemAttributes($index) ?>>
                    <?php if (isset($item[$headKey])): ?><div class="bp-collection-name"><?= $cell($item[$headKey], $fields[$headKey]['type']) ?></div><?php endif; ?>
                    <dl>
                        <?php foreach ($fields as $key => $field): ?>
                            <?php if ($key !== $headKey && isset($item[$key])): ?>
                                <dt><?= $escape($field['label']) ?></dt><dd><?= $cell($item[$key], $field['type']) ?></dd>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </dl>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($interactive && $controls['page_size'] > 0): ?>
        <nav class="bp-collection-controls" aria-label="Record pages" data-bp-public-collection-pages hidden>
            <button type="button" data-bp-public-collection-previous>Previous</button>
            <button type="button" data-bp-public-collection-next>Next</button>
        </nav>
    <?php endif; ?>
</section>
