<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Content\CollectionRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\WidgetRepository;
use Batoi\Press\Core\CollectionView;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Core\ThemeManager;
use RuntimeException;

final class ContentBlockEditor
{
    private ?array $blockCategories = null;
    private ?array $blockCollections = null;
    private ?array $collectionLayouts = null;
    private array $widgetTitles = [];

    public function __construct(
        private readonly Config $config,
        private readonly PostRepository $posts,
        private readonly array $user
    ) {
    }

    public function render(?array $page, string $fallbackBody, bool $sourceOnly, string $kind = 'Page'): string
    {
        $blocks = is_array($page['blocks'] ?? null) && $page['blocks'] !== []
            ? array_values($page['blocks'])
            : [['type' => 'html', 'title' => '', 'body' => $fallbackBody, 'category' => '', 'limit' => 6, 'widget' => '']];
        $this->widgetTitles = array_column((new WidgetRepository($this->config->paths()))->load()['widgets'], 'title');
        $rows = '';
        foreach ($blocks as $index => $block) {
            if (is_array($block)) $rows .= $this->blockRow($block, $index, $sourceOnly || count($blocks) > 1);
        }
        $template = $this->blockRow(['type' => 'html', 'title' => '', 'body' => '', 'category' => '', 'limit' => 6, 'widget' => ''], 999, true);
        $presentation = in_array((string)($this->user['role'] ?? ''), ['owner', 'admin'], true)
            ? '<p class="bp-field-help"><a href="/admin/theme-templates" target="_blank" rel="noopener">Edit block presentation in Theme Templates</a>. Changes apply to all matching blocks in the active theme; save your edits before switching.</p>' : '';
        $collectionFields = array_column($this->blockCollections(), 'fields', 'id');
        $metadata = $this->e(json_encode($collectionFields, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        return '<div class="bp-field-wide bp-page-blocks" data-bp-page-blocks data-bp-collection-fields="' . $metadata . '"><div class="bp-block-toolbar"><div><strong>' . $kind . ' content blocks</strong><p>Arrange content and reusable blocks.</p></div><label>Add block <select data-bp-add-block-type><option value="html">HTML content</option><option value="posts">Blog posts</option><option value="gallery">Image gallery</option><option value="products">Products</option><option value="collection">Collection</option><option value="widget">Widget</option><option value="form">Form</option><option value="plugin">Plugin block</option><option value="grid">Grid</option></select></label><button type="button" class="bp-button bp-button-secondary" data-bp-add-block>Add block</button></div><div class="bp-widget-rows" data-bp-reorder-list data-bp-block-list>' . $rows . '</div><template data-bp-block-template>' . $template . '</template>' . $presentation . '</div>';
    }

    private function blockRow(array $block, int $index, bool $sourceOnly): string
    {
        $type = (string)($block['type'] ?? 'html');
        $options = '';
        foreach (['html' => 'HTML content', 'posts' => 'Blog posts', 'gallery' => 'Image gallery', 'products' => 'Products', 'collection' => 'Collection', 'widget' => 'Widget', 'form' => 'Form', 'plugin'=>'Plugin block', 'grid'=>'Grid'] as $value => $label) {
            $options .= '<option value="' . $value . '"' . ($type === $value ? ' selected' : '') . '>' . $label . '</option>';
        }
        $editor = ContentEditor::render($this->config, (string)($block['body'] ?? ''), 'HTML and gallery markup is sanitized when saved.', 'bp-page-block-' . $index, true, 'block_body[]', !$sourceOnly && ($this->config->editor()['body_editor'] ?? 'rich_html') === 'rich_html');
        $categoryOptions = $this->blockCategoryOptions($block);
        $postOptions = '';
        foreach (['show_image' => 'Featured image', 'show_date' => 'Publication date', 'show_read_more' => 'Read more link'] as $field => $label) {
            $postOptions .= '<label data-bp-block-field="posts">' . $label . ' <select name="block_' . $field . '[]"><option value="0">Hide</option><option value="1"' . (!empty($block[$field]) ? ' selected' : '') . '>Show</option></select></label>';
        }
        return '<section class="bp-reorder-row bp-block-row" data-bp-block-row><div class="bp-reorder-actions">' . AdminLayout::iconButton('Move block up', 'up', 'data-bp-move="up"')
            . AdminLayout::iconButton('Move block down', 'down', 'data-bp-move="down"')
            . AdminLayout::iconButton('Remove block', 'delete', 'data-bp-remove-block') . '</div>'
            . '<label>Block type <select name="block_type[]" data-bp-block-type>' . $options . '</select></label>'
            . '<label>Heading <input type="text" name="block_title[]" maxlength="160" value="' . $this->e((string)($block['title'] ?? '')) . '"></label>'
            . '<div class="bp-field-wide" data-bp-block-field="html gallery">' . $editor . '</div>'
            . '<label data-bp-block-field="posts products">Category filter <select name="block_category[]" data-bp-block-category>' . $categoryOptions . '</select></label>'
            . '<label data-bp-block-field="posts products gallery">Items <input type="number" name="block_limit[]" min="1" max="24" value="' . max(1, min(24, (int)($block['limit'] ?? 6))) . '"></label>'
            . '<input type="hidden" name="block_row_id[]" value="' . $index . '">'
            . '<label class="bp-check-option"><input type="checkbox" name="block_container_rows[]" value="' . $index . '"' . (!empty($block['container']) ? ' checked' : '') . '> Create new container</label>'
            . '<fieldset class="bp-field-wide" data-bp-container-options><legend>Container background</legend><div class="bp-form-grid">'
            . '<label>Solid color (HEX) <input name="block_background_color[]" maxlength="7" placeholder="#FFFFFF" value="' . $this->e((string)($block['background_color'] ?? '')) . '"></label>'
            . '<label>Background image URL <input name="block_background_image[]" maxlength="2048" value="' . $this->e((string)($block['background_image'] ?? '')) . '"><span class="bp-field-help">Use an image URL from Media. The color shows while the image loads.</span></label></div></fieldset>'
            . '<label>Custom class <input name="block_custom_class[]" maxlength="500" value="' . $this->e((string)($block['custom_class'] ?? '')) . '"><span class="bp-field-help">Space-separated CSS classes. Styles can be defined in the active theme.</span></label>'
            . '<div class="bp-field-wide" data-bp-block-field="gallery" data-bp-content-editor><label>Gallery images <textarea name="block_gallery_images[]" rows="4" data-bp-gallery-images>' . $this->e((string)($block['gallery_images'] ?? '')) . '</textarea></label><span class="bp-field-help">One image URL | alt text per line, in display order. An empty selection preserves gallery HTML above.</span><a class="bp-button bp-button-secondary" data-bp-editor-media data-bp-gallery-media data-bp-picker-url="' . $this->e(\bp_url('/admin/media/picker')) . '" data-bp-upload-url="' . $this->e(\bp_url('/admin/media/upload')) . '" href="' . $this->e(\bp_url('/admin/media?type=images')) . '" target="_blank" rel="noopener">Choose from Media</a><div data-bp-gallery-list></div></div>'
            . '<div class="bp-field-wide" data-bp-block-field="grid"><label>Columns <input name="block_columns[]" type="number" min="1" max="4" value="' . max(1, min(4, (int)($block['columns'] ?? 2))) . '"></label><label>Cells <input type="number" min="1" max="12" value="' . max(1, count((array)($block['cells'] ?? []))) . '" data-bp-grid-count></label><div data-bp-grid-editor></div><details><summary>Grid cell source / no-JavaScript editing</summary><label>Cells JSON <textarea name="block_cells[]" rows="6" data-bp-grid-source>' . $this->e(json_encode($block['cells'] ?? [['type'=>'html', 'body'=>'']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '</textarea></label><p>Ordered array of 1–12 blocks: html, posts, gallery, products, widget, form or plugin. Each cell uses the same fields as a content block; nested grids are not supported.</p></details></div>'
            . $postOptions
            . '<label data-bp-block-field="widget">Widget title <select name="block_widget[]">' . $this->widgetOptions((string)($block['widget'] ?? '')) . '</select></label>'
            . '<label data-bp-block-field="form">Form ID <input name="block_form[]" maxlength="64" value="' . $this->e((string)($block['form'] ?? '')) . '"><span class="bp-field-help">Use the stable ID from Forms. Visitors open the secure form on its own page.</span></label>'
            . '<label data-bp-block-field="plugin">Plugin block <input name="block_plugin[]" maxlength="129" value="' . $this->e((string)($block['plugin_block'] ?? '')) . '" placeholder="plugin-id:block-name"><span class="bp-field-help">Use a block registered by an enabled trusted package.</span></label>'
            . $this->collectionBlockFields($block)
            . '</section>';
    }

    private function blockCollections(): array
    {
        if ($this->blockCollections !== null) return $this->blockCollections;
        $this->blockCollections = [];
        $repository = new CollectionRepository($this->config->paths());
        $manages = in_array((string)($this->user['role'] ?? ''), ['owner', 'admin'], true);
        try { $summaries = $repository->summaries(); }
        catch (RuntimeException) { return $this->blockCollections; }
        foreach ($summaries as $id => $summary) {
            $canEdit = $manages || $summary['editors'];
            if (!$canEdit && !$summary['published']) continue;
            $this->blockCollections[$id] = ['id' => $id, 'title' => $canEdit ? $summary['title'] : $summary['published_title'],
                'fields' => $canEdit ? $summary['public_fields'] : $summary['published_fields']];
        }
        return $this->blockCollections;
    }

    private function collectionBlockFields(array $block): string
    {
        $collections = $this->blockCollections();
        if ($this->collectionLayouts === null) {
            $manager = new ThemeManager($this->config->paths());
            $this->collectionLayouts = $manager->collectionLayouts($manager->activeSlug($this->config->site()));
        }
        return CollectionFields::render($block, $collections, $this->collectionLayouts, 'block_', '[]', 'data-bp-block-field');
    }

    private function blockCategoryOptions(array $block): string
    {
        $selected = (string)($block['category'] ?? '');
        $options = '<option value="">All categories</option>';
        $known = [];
        if ($this->blockCategories === null) {
            $this->blockCategories = [];
            $products = new \Batoi\Press\Content\ProductRepository($this->config->paths(), new \Batoi\Press\Core\FileStore(), new HtmlContent());
            foreach (['posts'=>$this->posts->metadata(), 'products'=>$products->metadata()] as $type => $items) {
                $categories = [];
                foreach ($items as $item) {
                    $category = trim((string)($item['category'] ?? ''));
                    if ($category !== '' && ($item['status'] ?? '') !== 'trashed') $categories[$category] = true;
                }
                ksort($categories, SORT_NATURAL | SORT_FLAG_CASE);
                $this->blockCategories[$type] = array_keys($categories);
            }
        }
        foreach ($this->blockCategories as $type => $categories) {
            foreach ($categories as $category) {
                $known[$category] = true;
                $options .= '<option data-bp-category-type="' . $type . '" value="' . $this->e($category) . '"' . ($selected === $category && ($block['type'] ?? '') === $type ? ' selected' : '') . '>' . $this->e($category) . '</option>';
            }
        }
        if ($selected !== '' && !isset($known[$selected])) $options .= '<option value="' . $this->e($selected) . '" selected>' . $this->e($selected) . ' (saved category)</option>';
        return $options;
    }

    public static function submittedBlocks(array $input): array
    {
        $types = (array)($input['block_type'] ?? []);
        if (count($types) > 30) {
            throw new RuntimeException('This editor supports at most 30 content blocks.');
        }
        $titles = (array)($input['block_title'] ?? []);
        $bodies = (array)($input['block_body'] ?? []);
        $categories = (array)($input['block_category'] ?? []);
        $limits = (array)($input['block_limit'] ?? []);
        $widgets = (array)($input['block_widget'] ?? []);
        $containerRows = (array)($input['block_container_rows'] ?? []);
        $rowIds = (array)($input['block_row_id'] ?? []);
        $blocks = [];
        foreach (array_slice($types, 0, 30) as $index => $type) {
            $blocks[] = ['type' => (string)$type, 'title' => (string)($titles[$index] ?? ''), 'body' => (string)($bodies[$index] ?? ''), 'category' => (string)($categories[$index] ?? ''), 'limit' => (int)($limits[$index] ?? 6), 'widget' => (string)($widgets[$index] ?? ''), 'form' => (string)(((array)($input['block_form'] ?? []))[$index] ?? ''), 'plugin_block'=>(string)(((array)($input['block_plugin'] ?? []))[$index] ?? '')];
            foreach (['custom_class', 'columns', 'gallery_images', 'background_color', 'background_image'] as $field) $blocks[array_key_last($blocks)][$field] = ((array)($input['block_' . $field] ?? []))[$index] ?? '';
            $blocks[array_key_last($blocks)]['container'] = isset($rowIds[$index]) && in_array($rowIds[$index], $containerRows, true);
            if ($type === 'collection') {
                foreach (CollectionView::BLOCK_FIELDS as $field) $blocks[array_key_last($blocks)][$field] = ((array)($input['block_' . $field] ?? []))[$index] ?? '';
            }
            if ($type === 'grid') {
                try { $cells = json_decode((string)(((array)($input['block_cells'] ?? []))[$index] ?? '[]'), true, 16, JSON_THROW_ON_ERROR); }
                catch (\JsonException) { throw new RuntimeException('Grid cell source must be valid JSON.'); }
                $blocks[array_key_last($blocks)]['cells'] = $cells;
            }
            foreach (['show_image', 'show_date', 'show_read_more'] as $field) {
                $blocks[array_key_last($blocks)][$field] = ((array)($input['block_' . $field] ?? []))[$index] ?? '0';
            }
        }
        return $blocks;
    }


    private function widgetOptions(string $selected): string
    {
        $options = '<option value="">Choose a widget</option>';
        $found = false;
        foreach ($this->widgetTitles as $title) {
            $matches = strcasecmp($title, $selected) === 0;
            $found = $found || $matches;
            $options .= '<option value="' . $this->e($title) . '"' . ($matches ? ' selected' : '') . '>' . $this->e($title) . '</option>';
        }
        if ($selected !== '' && !$found) {
            $options .= '<option value="' . $this->e($selected) . '" selected>' . $this->e($selected) . ' (unavailable)</option>';
        }
        return $options;
    }

    private function e(string $value): string
    {
        return AdminLayout::e($value);
    }
}
