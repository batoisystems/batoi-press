<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\DateFormat;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Core\PostCategoryView;
use Batoi\Press\Core\ThemeManager;
use Batoi\Press\Content\CollectionRepository;
use Batoi\Press\Content\PostRepository;
use DateTimeImmutable;
use Batoi\Press\Core\WidgetRenderer;
use Batoi\Press\Content\WidgetRepository;
use Batoi\Press\Content\MenuConflictException;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\AdminAccess;
use Batoi\Press\Security\Csrf;

final class WidgetController
{
    private const TYPES = WidgetRenderer::TYPES;
    private const TARGETS = [
        'all_sidebars' => 'All post sidebars', 'left_sidebar' => 'Left sidebar',
        'right_sidebar' => 'Right sidebar', 'custom' => 'Custom placement only',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly FileStore $files,
        private readonly Csrf $csrf,
        private readonly AuditLog $audit,
        private readonly array $user
    ) {
    }

    public function edit(): Response
    {
        $document = (new WidgetRepository($this->config->paths()))->load();
        $widgets = $document['widgets'];
        $categories = PostCategoryView::categories((new PostRepository($this->config->paths(), $this->files, new HtmlContent()))->allPublished(false));
        $collections = [];
        foreach ((new CollectionRepository($this->config->paths()))->summaries() as $id => $summary) {
            if ($summary['published']) $collections[$id] = ['title' => $summary['published_title'], 'fields' => $summary['published_fields']];
        }
        $collectionFields = $this->e(json_encode(array_map(static fn(array $collection): array => $collection['fields'], $collections), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $themes = new ThemeManager($this->config->paths());
        $layouts = $themes->collectionLayouts($themes->activeSlug($this->config->site()));
        $rows = '<div class="bp-widget-rows" data-bp-reorder-list data-bp-widget-limit="' . WidgetRenderer::LIMIT . '" data-bp-collection-fields="' . $collectionFields . '">';
        // The last blank row doubles as the no-script editor and the template for Add widget.
        for ($index = 0, $count = count($widgets); $index <= $count; $index++) {
            $widget = $widgets[$index] ?? [];
            $type = (string)($widget['type'] ?? 'html');
            $target = (string)($widget['target'] ?? 'all_sidebars');
            if ($index === $count && $count >= WidgetRenderer::LIMIT) $rows .= '<template>';
            $rows .= '<details class="bp-reorder-row" data-bp-widget-row' . ($widget === [] ? ' data-bp-widget-empty' : '') . ($index === 0 && $count === 1 ? ' open' : '') . '>'
                . '<summary><span data-bp-widget-label>' . $this->e((string)($widget['title'] ?? 'New widget')) . '</span> · <span data-bp-widget-target>' . $this->e(self::TARGETS[$target] ?? '') . '</span></summary>'
                . '<div class="bp-editor-main"><div class="bp-reorder-actions">' . AdminLayout::iconButton('Move widget up', 'up', 'data-bp-move="up"')
                . AdminLayout::iconButton('Move widget down', 'down', 'data-bp-move="down"')
                . '<button type="button" data-bp-remove-widget hidden>' . AdminLayout::icon('delete') . 'Remove</button></div>'
                . '<input type="hidden" name="widget_row_id[]" value="' . $index . '">'
                . '<div class="bp-form-grid"><label>Widget type <select name="widget_type[]">' . $this->options(self::TYPES, $type) . '</select></label>'
                . '<label>Target section <select name="widget_target[]">' . $this->options(self::TARGETS, $target) . '</select></label></div>'
                . '<label>Title <input type="text" name="widget_title[]" maxlength="200" value="' . $this->e((string)($widget['title'] ?? '')) . '"></label>'
                . '<label data-bp-widget-fields="html image_gallery subscribe">Widget content <textarea name="widget_body[]" rows="4">' . $this->e((string)($widget['body'] ?? '')) . '</textarea><span class="bp-field-help">For galleries and newsletter widgets, this HTML is used when there is no image selection or signup link.</span></label>'
                . '<div class="bp-field-wide" data-bp-widget-fields="image_gallery" data-bp-content-editor><label>Gallery images <textarea name="widget_gallery_images[]" rows="3" maxlength="8000" data-bp-gallery-images>' . $this->e((string)($widget['gallery_images'] ?? '')) . '</textarea></label><span class="bp-field-help">One Media URL | alternative text per line, up to 24 images.</span> '
                . '<a class="bp-button bp-button-secondary" data-bp-editor-media data-bp-gallery-media data-bp-picker-url="' . $this->e(\bp_url('/admin/media/picker')) . '" data-bp-upload-url="' . $this->e(\bp_url('/admin/media/upload')) . '" href="' . $this->e(\bp_url('/admin/media?type=images')) . '" target="_blank" rel="noopener">Choose from Media</a><div data-bp-gallery-list></div></div>'
                . '<label data-bp-widget-fields="subscribe">Newsletter subscription page <input type="url" name="widget_subscribe_url[]" value="' . $this->e((string)($widget['subscribe_url'] ?? '')) . '"><span class="bp-field-help">Use an HTTPS signup page from your provider.</span></label>'
                . $this->widgetOptions($widget, $index, $categories, $collections, $layouts)
                . '</div></details>';
            if ($index === $count && $count >= WidgetRenderer::LIMIT) $rows .= '</template>';
        }
        $rows .= '</div><p class="bp-field-help" role="status" data-bp-widget-count></p>';
        $add = '<button type="button" class="bp-button bp-button-secondary" data-bp-add-widget hidden><span class="bp-button-icon">' . AdminLayout::icon('plus') . '</span>Add widget</button>';
        $preview = AdminAccess::canAccess($this->user, '/admin/themes/preview/default') && is_file($this->config->paths()->themePath('default/theme.json'))
            ? AdminLayout::buttonLink('Preview saved widgets', '/admin/themes/preview/default?layout=sidebar-right', 'eye', true, newTab: true) : '';
        $body = AdminLayout::pageHeader('Widgets', 'Select a widget to edit it. Saving publishes your changes.', $preview . $add . AdminLayout::submitButton('Save Widgets', 'save', 'class="bp-button" form="bp-widget-library"'));
        $body .= '<form id="bp-widget-library" method="post" action="/admin/widgets/save" class="bp-form bp-admin-editor">' . $this->csrf->field();
        $body .= '<input type="hidden" name="expected_revision" value="' . $this->e($document['revision']) . '">';
        $body .= '<div class="bp-editor-main bp-field-wide">' . AdminLayout::section('Widget library', $rows, 'Choose Left sidebar or Right sidebar under Post layout in the post editor. Custom placement keeps a widget out of both sidebars.' . ($preview ? ' Preview uses Batoi Versatile.' : '')) . '</div><input type="hidden" name="widget_complete" value="1">';
        $body .= '<div class="bp-form-actions">' . $add . AdminLayout::buttonLink('Cancel', '/admin', 'back', true) . AdminLayout::submitButton('Save Widgets', 'save') . '</div></form>';
        return Response::html(AdminLayout::render('Widgets', $body));
    }

    public function save(Request $request): Response
    {
        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html(AdminLayout::message('Widgets', 'Security token expired.', true), 400);
        }
        $types = isset($request->post['widget_type']) && is_array($request->post['widget_type']) ? $request->post['widget_type'] : [];
        $targets = isset($request->post['widget_target']) && is_array($request->post['widget_target']) ? $request->post['widget_target'] : [];
        $titles = isset($request->post['widget_title']) && is_array($request->post['widget_title']) ? $request->post['widget_title'] : [];
        $bodies = isset($request->post['widget_body']) && is_array($request->post['widget_body']) ? $request->post['widget_body'] : [];
        $galleries = (array)($request->post['widget_gallery_images'] ?? []);
        $subscriptions = (array)($request->post['widget_subscribe_url'] ?? []);
        $ids = (array)($request->post['widget_row_id'] ?? []);
        if ($titles === [] || ($ids !== [] && (($request->post['widget_complete'] ?? '') !== '1' || count($ids) !== count($titles)))) {
            return Response::html(AdminLayout::message('Widgets', 'The server did not receive the complete form. Reload the editor and try again.', true), 422);
        }
        $options = (array)($request->post['widget_settings'] ?? []);
        $rows = [];
        try {
            foreach ([$types, $targets, $titles, $bodies, $galleries, $subscriptions, $ids] as $fields) {
                if (!array_is_list($fields) || count(array_filter($fields, 'is_string')) !== count($fields)
                    || ($ids !== [] && count($fields) !== count($ids))) {
                    throw new \RuntimeException('Invalid or incomplete widget fields. Reload the editor and try again.');
                }
            }
            if (count(array_unique($ids)) !== count($ids)) throw new \RuntimeException('Duplicate widget row.');
            foreach ($titles as $index => $title) {
                $type = $types[$index] ?? 'html';
                if ($ids !== [] && (!preg_match('/^[0-9]+$/D', $ids[$index]) || !isset(self::TYPES[$type], self::TARGETS[$targets[$index]]))) {
                    throw new \RuntimeException('Invalid widget row, type or placement.');
                }
                $extra = (array)($options[$ids[$index] ?? -1] ?? []);
                if (count(array_filter($extra, 'is_string')) !== count($extra)) throw new \RuntimeException('Invalid widget settings.');
                if ($type === 'countdown' && trim((string)$title) !== '') {
                    $raw = (string)($extra['countdown_at'] ?? '');
                    $format = strlen($raw) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
                    $date = DateTimeImmutable::createFromFormat('!' . $format, $raw, DateFormat::timezone($this->config->site()));
                    if ($date !== false && $date->format($format) === $raw) $extra['countdown_at'] = $date->format(DATE_ATOM);
                }
                if ($ids !== [] && $type === 'html' && trim($title) === '' && trim($bodies[$index]) === '' && $index === count($titles) - 1) {
                    continue; // Unused extra row in the non-JavaScript form.
                }
                $row = ['type' => $type, 'target' => $targets[$index] ?? 'all_sidebars', 'title' => $title, 'body' => $bodies[$index] ?? '', 'gallery_images' => $galleries[$index] ?? '', 'subscribe_url' => $subscriptions[$index] ?? ''];
                $rows[] = $row + array_intersect_key($extra, array_flip(WidgetRenderer::OPTIONS[$type] ?? []));
            }
            (new WidgetRepository($this->config->paths()))->save($rows, $request->input('expected_revision'), null, $ids !== []);
        } catch (MenuConflictException $exception) {
            return Response::html(AdminLayout::message('Widgets', 'Widgets changed or the form is outdated. Reload the widget editor before saving.', true), 409);
        } catch (\RuntimeException $exception) {
            return Response::html(AdminLayout::message('Widgets', $exception->getMessage(), true), 422);
        }
        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'widgets.updated', 'sidebar', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return Response::redirect('/admin/widgets');
    }

    private function widgetOptions(array $widget, int $row, array $categories, array $collections, array $layouts): string
    {
        $name = 'widget_settings[' . $row . ']';
        $select = function (string $field, string $label, array $options, string $default = '') use ($widget, $name): string {
            $saved = (string)($widget[$field] ?? $default);
            if (!array_key_exists($saved, $options) && $saved !== '') $options[$saved] = $saved . ' (saved)';
            return '<label>' . $label . ' <select name="' . $name . '[' . $field . ']">' . $this->options($options, $saved) . '</select></label>';
        };
        $number = function (string $field, string $label, int $default, int $min, int $max) use ($widget, $name): string {
            return '<label>' . $label . ' <input type="number" name="' . $name . '[' . $field . ']" min="' . $min . '" max="' . $max . '" value="' . (int)($widget[$field] ?? $default) . '"></label>';
        };
        $yesNo = ['0' => 'No', '1' => 'Yes'];
        $date = '';
        if (!empty($widget['countdown_at'])) {
            $date = (new DateTimeImmutable($widget['countdown_at']))->setTimezone(DateFormat::timezone($this->config->site()))->format('Y-m-d\TH:i:s');
        }
        return '<fieldset class="bp-field-wide bp-collection-fieldset" data-bp-widget-fields="recent_posts"><legend>Post listing</legend><div class="bp-form-grid">'
            . $select('post_category', 'Category', ['' => 'All categories'] + (array_combine($categories, $categories) ?: []))
            . $select('post_layout', 'Layout', ['links' => 'Simple links', 'cards' => 'Cards', 'block' => 'Block'], 'links')
            . $number('post_columns', 'Posts per row', 1, 1, 4)
            . $number('post_limit', 'Maximum posts', 5, 1, 24)
            . $select('post_order', 'Sort order', ['newest' => 'Newest first', 'oldest' => 'Oldest first'], 'newest')
            . $select('post_slider', 'Use a slider', $yesNo, '0')
            . $select('post_image', 'Show featured images', $yesNo, '0')
            . $select('post_date', 'Show publish date', $yesNo, '0')
            . '</div></fieldset>'
            . '<fieldset class="bp-field-wide bp-collection-fieldset" data-bp-widget-fields="image_gallery"><legend>Gallery presentation</legend><div class="bp-form-grid">'
            . $select('gallery_layout', 'Layout', ['grid' => 'Grid', 'slider' => 'Slider'], 'grid')
            . $number('gallery_limit', 'Maximum images', 24, 1, 24)
            . $select('gallery_order', 'Sort order', ['added' => 'As listed', 'reverse' => 'Reverse order'], 'added')
            . $select('gallery_lightbox', 'Open images in a lightbox', $yesNo, '0')
            . $select('gallery_autoplay', 'Autoplay slider', $yesNo, '0')
            . $number('gallery_interval', 'Autoplay interval (ms)', 5000, 1000, 60000)
            . '</div></fieldset>'
            . CollectionFields::render($widget, $collections, $layouts, $name . '[', ']', 'data-bp-widget-fields', 'Published collection')
            . '<label data-bp-widget-fields="countdown">Countdown ends <input type="datetime-local" step="1" name="' . $name . '[countdown_at]" value="' . $this->e($date) . '"><span class="bp-field-help">Site time zone (' . $this->e(DateFormat::timezone($this->config->site())->getName()) . ')</span></label>';
    }

    private function options(array $choices, string $selected): string
    {
        $html = '';
        foreach ($choices as $value => $label) {
            $html .= '<option value="' . $this->e((string)$value) . '"' . ((string)$value === $selected ? ' selected' : '') . '>' . $this->e($label) . '</option>';
        }
        return $html;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
