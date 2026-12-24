<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Application\Recaptcha;
use Batoi\Press\Content\MenuConflictException;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Content\WebsiteDocumentStore;
use Batoi\Press\Core\Appearance;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Core\BrandAssetManager;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\DateFormat;
use Batoi\Press\Core\LocalFontManager;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\PostCategoryView;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\Csrf;
use Batoi\Press\Security\SecretStore;
use RuntimeException;

final class SettingsController
{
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
        return Response::html($this->layout('Settings', $this->form($this->config->site(), $this->config->editor(), '', $this->config->integrations())));
    }

    public function archiveLayouts(Request $request, PostRepository $posts): Response
    {
        $path = '/admin/posts/archive-layouts';
        $archive = $request->input('archive', '/blog');
        $site = $this->config->site();
        $layouts = (array)($site['post_archive_layouts'] ?? []);
        $groups = $public = [];
        $postsByType = [];
        foreach ($posts->metadata() as $post) {
            $type = $post['post_type'] ?? 'blog';
            if (is_string($type) && ($post['status'] ?? '') !== 'trashed') $postsByType[$type][] = $post;
        }
        foreach ($posts->types() as $type) {
            $prefix = '/' . $type;
            $items = $postsByType[$type] ?? [];
            $groups[$prefix] = [$prefix => 'All posts'];
            $public[$prefix] = true;
            foreach (PostCategoryView::categories($items) as $category) {
                $groups[$prefix][PostCategoryView::url($prefix, $category)] = $category;
            }
            foreach (PostCategoryView::categories(array_filter($items, [PublicationState::class, 'isPublic'])) as $category) {
                $public[PostCategoryView::url($prefix, $category)] = true;
            }
        }
        $prefix = explode('?', $archive, 2)[0];
        if (!isset($groups[$prefix][$archive])) {
            return Response::html(AdminLayout::message('Archive layouts', 'Select an available archive or category.', true), 404);
        }

        if ($request->method === 'POST') {
            if (!$this->csrf->validate($request->input('csrf_token'))) {
                return Response::html(AdminLayout::message('Archive layouts', 'Security token expired.', true), 400);
            }
            $revision = $request->input('expected_revision');
            if (!hash_equals(ContentRevision::for($site), $revision)) {
                return Response::html(AdminLayout::message('Archive layouts', 'Site settings changed. Reload before saving.', true), 409);
            }
            $layout = $request->input('layout', 'invalid');
            if ($layout === '') unset($layouts[$archive]);
            elseif (isset(PostCategoryView::ARCHIVE_LAYOUTS[$layout])) $layouts[$archive] = $layout;
            else return Response::html(AdminLayout::message('Archive layouts', 'Select a supported layout.', true), 422);

            $site['post_archive_layouts'] = $layouts;
            try {
                (new WebsiteDocumentStore($this->config->paths(), $this->files))->commit('site', $site, $revision);
            } catch (MenuConflictException) {
                return Response::html(AdminLayout::message('Archive layouts', 'Site settings changed. Reload before saving.', true), 409);
            } catch (RuntimeException) {
                return Response::html(AdminLayout::message('Archive layouts', 'Could not save the archive layout.', true), 500);
            }
            $this->audit->record((string)($this->user['username'] ?? 'admin'), 'settings.archive_layout.updated', $archive, (string)($request->server['REMOTE_ADDR'] ?? ''));
            return Response::redirect($path . '?archive=' . rawurlencode($archive) . '&saved=1');
        }

        $body = AdminLayout::pageHeader('Archive layouts', 'Choose how visitors see each post archive and category.',
            AdminLayout::buttonLink('Back to Posts', '/admin/posts', 'back', true));
        if ($request->input('saved') === '1') $body .= '<p class="bp-notice" role="status">Archive layout saved.</p>';
        $options = '';
        foreach ($groups as $group => $scopes) {
            $options .= '<optgroup label="' . $this->e($group) . '">';
            foreach ($scopes as $scope => $label) {
                $options .= '<option value="' . $this->e($scope) . '"' . ($scope === $archive ? ' selected' : '') . '>'
                    . $this->e($group . ' · ' . $label) . '</option>';
            }
            $options .= '</optgroup>';
        }
        $body .= AdminLayout::section('Archive or category', '<form class="bp-filter-form bp-filter-form-compact" method="get" action="' . $path . '">'
            . '<div class="bp-filter-field"><label for="bp-archive-scope">Public listing</label><select id="bp-archive-scope" name="archive">' . $options . '</select></div>'
            . AdminLayout::submitButton('Choose listing', 'check', 'class="bp-button bp-button-secondary"') . '</form>');

        $parentLayout = PostCategoryView::archiveOverride($site, $prefix, '');
        $inherit = 'Theme default';
        if ($archive !== $prefix) {
            $inherit = $parentLayout === null ? 'Category default' : 'Use archive layout (' . PostCategoryView::ARCHIVE_LAYOUTS[$parentLayout] . ')';
        }
        $selected = $layouts[$archive] ?? '';
        $options = '<option value="">' . $this->e($inherit) . '</option>';
        foreach (PostCategoryView::ARCHIVE_LAYOUTS as $layout => $label) {
            $options .= '<option value="' . $layout . '"' . ($selected === $layout ? ' selected' : '') . '>' . $label . '</option>';
        }
        $actions = isset($public[$archive]) ? AdminLayout::buttonLink('View public listing', $archive, 'eye', true, newTab: true) : '';
        $body .= AdminLayout::section('Layout for ' . $prefix . ' · ' . $groups[$prefix][$archive], '<form class="bp-form" method="post" action="' . $path . '">'
            . $this->csrf->field() . '<input type="hidden" name="archive" value="' . $this->e($archive) . '">'
            . '<input type="hidden" name="expected_revision" value="' . $this->e(ContentRevision::for($site)) . '">'
            . '<div class="bp-form-grid"><label>Layout <select name="layout" aria-describedby="bp-archive-layout-help">' . $options . '</select></label></div>'
            . '<p class="bp-field-help" id="bp-archive-layout-help">An explicit layout uses Press’s archive template inside your active theme. Categories inherit the archive layout until you choose their own.</p>'
            . '<div class="bp-form-actions">' . $actions . AdminLayout::submitButton('Save layout', 'save') . '</div></form>');
        return Response::html($this->layout('Archive layouts', $body));
    }

    private function form(array $site, array $editor, string $error = '', ?array $integrations = null): string
    {
        $integrations ??= $this->config->integrations();
        $body = AdminLayout::pageHeader(
            'Settings',
            'Update site identity, appearance, publishing and integrations.'
        );
        if ($error !== '') {
            $body .= '<p class="bp-error">' . $this->e($error) . '</p>';
        }
        $body .= '<form method="post" action="/admin/settings/save" enctype="multipart/form-data" class="bp-form bp-settings-form">';
        $body .= $this->csrf->field();
        $body .= '<input type="hidden" name="expected_revision" value="' . $this->e(\Batoi\Press\Application\ContentRevision::for($this->config->site())) . '">';
        $body .= '<div class="bp-settings-tools"><label hidden>Jump to section<select data-bp-settings-jump><option value="">Choose a section</option></select></label>'
            . AdminLayout::submitButton('Save Settings', 'save') . '</div>';
        $body .= '<details class="bp-admin-section bp-list-guidance"><summary>Change guidance</summary>' . $this->changeGuidance() . '</details>';
        $body .= $this->section('Identity', 'Public site name and supporting text.', '<div class="bp-form-grid">' . $this->input('Site Name', 'name', (string)($site['name'] ?? '')) . $this->input('Tagline', 'tagline', (string)($site['tagline'] ?? '')) . '</div>');
        $body .= $this->section('Branding', 'Control the public header identity and browser favicon.', $this->brandingField($site));
        $body .= $this->section('Appearance', 'Set public color mode, brand colors, typography, and footer text.', $this->appearanceFields($site));
        $body .= $this->section('URLs', 'Canonical public URL used for links, feeds, and update metadata.', $this->input('Base URL', 'base_url', (string)($site['base_url'] ?? '')));
        $cacheEnabled = ($site['public_page_cache'] ?? false) === true;
        $body .= $this->section('Performance', 'Use only with themes that show the same public content to every visitor.',
            '<label for="bp-page-cache">Public page cache</label><select id="bp-page-cache" name="public_page_cache" aria-describedby="bp-cache-help">'
            . '<option value="0"' . (!$cacheEnabled ? ' selected' : '') . '>Off</option><option value="1"' . ($cacheEnabled ? ' selected' : '') . '>On</option></select>'
            . '<p class="bp-field-help" id="bp-cache-help">Reuse eligible public pages for up to one minute. Signed-in visits and query strings bypass the cache. Cookies and forms bypass it by default.</p>');
        $searchEnabled = ($site['search_enabled'] ?? false) === true;
        $body .= $this->section('Website search', 'Let visitors search published pages, posts, and products.',
            '<label for="bp-search-enabled">Public search</label><select id="bp-search-enabled" name="search_enabled" aria-describedby="bp-search-setting-help">'
            . '<option value="0"' . (!$searchEnabled ? ' selected' : '') . '>Off</option><option value="1"' . ($searchEnabled ? ' selected' : '') . '>On</option></select>'
            . '<p class="bp-field-help" id="bp-search-setting-help">Versatile adds a Search link automatically. For other themes, add a link to /search under Menus.</p>'
            . ($searchEnabled ? '<p>' . AdminLayout::buttonLink('Open website search', \bp_url('/search'), 'search', true, newTab: true) . '</p>' : ''));
        $body .= $this->section('Localization', 'Choose the timezone and display formats used for site dates and times.', '<div class="bp-form-grid">' . $this->input('Locale', 'locale', (string)($site['locale'] ?? 'en')) . $this->timezoneSelect((string)($site['timezone'] ?? 'UTC')) . '</div>' . $this->dateFormatFields($site));
        $body .= $this->section('Posts', 'Control the public blog listing without changing individual posts.', '<div class="bp-form-grid"><label>Posts per page <input type="number" name="posts_per_page" min="1" max="48" value="' . $this->e((string)max(1, min(48, (int)($site['posts_per_page'] ?? 12)))) . '" required><span class="bp-field-help">The blog adds Previous and Next navigation when more posts are available.</span></label></div>');
        $body .= '<div id="post-category-views">' . $this->section('Post category pages', 'Set the default layout and metadata for public category results.', $this->categoryViewFields($site)) . '</div>';
        $body .= $this->section('Archive widgets', 'Choose a configured widget independently for each post archive.', $this->archiveWidgetFields($site));
        $commentsEnabled = ($site['comments_enabled'] ?? false) === true;
        $body .= $this->section('Post comments', 'Visitors can comment on public posts. Each comment needs approval before it appears.',
            '<label for="bp-comments-enabled">Public comments</label><select id="bp-comments-enabled" name="comments_enabled" aria-describedby="bp-comments-setting-help">'
            . '<option value="0"' . (!$commentsEnabled ? ' selected' : '') . '>Off</option><option value="1"' . ($commentsEnabled ? ' selected' : '') . '>On</option></select>'
            . '<p class="bp-field-help" id="bp-comments-setting-help">Turning comments off hides the discussion and stops submissions. Saved comments stay in the moderation queue.</p>'
            . '<p>' . AdminLayout::buttonLink('Moderate comments', '/admin/comments', 'file', true) . '</p>');
        $body .= $this->section('Maintenance mode', 'Temporarily replace public pages. Signed-in owners and administrators can preview the normal site.', $this->maintenanceFields($site));
        $body .= $this->section('Editor', 'Configure the body editor used by pages and posts.', '<div class="bp-form-grid">' . $this->editorSelect((string)($editor['body_editor'] ?? 'rich_html')) . $this->input('Editor Height', 'editor_html_height', (string)($editor['html_height'] ?? '24rem')) . '<label class="bp-field-wide">HTML Toolbar <input type="text" name="editor_html_toolbar" value="' . $this->e((string)($editor['html_toolbar'] ?? 'undo redo bold italic underline strike heading quote code ul ol task link image table hr preview source')) . '" required><span class="bp-field-help">Space-separated Batoi UIF editor commands.</span></label></div>');
        $body .= $this->section('Mail and integrations', 'Configure contact delivery, human verification, and analytics.', $this->integrationFields($integrations));
        $body .= $this->section('Import site content', 'Import pages, posts, and base64-encoded media from a Batoi Press XML document.', '<p class="bp-field-help">The import is additive: existing slugs are skipped and no current content is deleted.</p><p>' . AdminLayout::buttonLink('Open XML Import', '/admin/import', 'upload', true) . '</p>');
        $body .= $this->section('Theme', 'Current frontend theme and shared public shell templates.', '<dl class="bp-meta-list"><div><dt>Active theme</dt><dd>' . $this->e((string)($site['theme'] ?? 'default')) . '</dd></div></dl><p>' . AdminLayout::buttonLink('Manage Themes', '/admin/themes', 'code', true) . AdminLayout::buttonLink('Edit Templates', '/admin/theme-templates', 'code', true) . '</p>');
        $body .= '<div class="bp-form-actions">' . AdminLayout::buttonLink('Cancel', '/admin', 'back', true) . AdminLayout::submitButton('Save Settings', 'save') . '</div></form>';
        return $body;
    }

    public function save(Request $request): Response
    {
        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html($this->layout('Settings', '<p class="bp-error">Security token expired.</p>'), 400);
        }

        $original = $this->config->site();
        if (!hash_equals(\Batoi\Press\Application\ContentRevision::for($original), trim($request->input('expected_revision'), '" '))) {
            return Response::html($this->layout('Settings', '<p class="bp-error">Settings changed or the form is outdated. Reload before saving.</p>'), 409);
        }
        $site = $original;
        foreach (['name', 'tagline', 'base_url', 'locale', 'timezone'] as $key) {
            $site[$key] = $request->input($key);
        }
        $site['maintenance_enabled'] = $request->input('maintenance_enabled') === '1';
        $site['maintenance_page'] = \Batoi\Press\Core\Slug::normalize($request->input('maintenance_page'));
        $availablePages = new \Batoi\Press\Content\PageRepository($this->config->paths(), $this->files, new \Batoi\Press\Core\HtmlContent());
        $selectedPage = $site['maintenance_page'] !== '' ? $availablePages->findBySlug($site['maintenance_page']) : null;
        if ($site['maintenance_enabled'] && $site['maintenance_page'] !== '' && ($selectedPage === null || ($selectedPage['status'] ?? '') === 'trashed')) {
            return Response::html($this->layout('Settings', $this->form($site, $this->config->editor(), 'Select an available maintenance page.')), 422);
        }
        $widgetTitles = array_column((new \Batoi\Press\Content\WidgetRepository($this->config->paths()))->load()['widgets'], 'title');
        $postTypes = (new \Batoi\Press\Content\PostRepository($this->config->paths(), $this->files, new \Batoi\Press\Core\HtmlContent()))->types();
        if (isset($request->post['public_page_cache'])) $site['public_page_cache'] = $request->input('public_page_cache') === '1';
        $site['search_enabled'] = $request->input('search_enabled', ($original['search_enabled'] ?? false) === true ? '1' : '0') === '1';
        if ($site['search_enabled'] && ($original['search_enabled'] ?? false) !== true
            && ($availablePages->findByPath('/search') !== null || in_array('search', $postTypes, true)
                || file_exists($this->config->paths()->publicPath('search')))) {
            return Response::html($this->layout('Settings', $this->form($site, $this->config->editor(),
                'The /search address is already in use. Move the existing page, post archive, or public file before enabling website search.')), 422);
        }
        $site['archive_widgets'] = [];
        foreach ($postTypes as $postType) {
            $title = $request->input('archive_widget_' . $postType);
            if ($title !== '' && in_array($title, $widgetTitles, true)) $site['archive_widgets'][$postType] = $title;
        }
        if (array_key_exists('post_category_layout', $request->post)) {
            $site['post_category_view'] = \Batoi\Press\Core\PostCategoryView::options([
                'layout' => $request->input('post_category_layout'),
                'show_image' => $request->input('post_category_show_image'),
                'show_author' => $request->input('post_category_show_author'),
                'show_date' => $request->input('post_category_show_date'),
            ]);
        }
        $site['posts_per_page'] = max(1, min(48, (int)$request->input('posts_per_page', '12')));
        $site['comments_enabled'] = $request->input('comments_enabled', ($original['comments_enabled'] ?? false) === true ? '1' : '0') === '1';
        $site['appearance_mode'] = in_array($request->input('appearance_mode'), ['light', 'dark', 'system'], true) ? $request->input('appearance_mode') : 'system';
        $site['show_theme_toggle'] = $request->input('show_theme_toggle') === '1';
        $site['posts_load_more'] = $request->input('posts_load_more') === '1';
        foreach (['light', 'dark'] as $mode) {
            foreach (\Batoi\Press\Core\Appearance::palette($site, $mode) as $key => $fallback) {
                $value = $request->input('palette_' . $mode . '_' . $key, $fallback);
                $site['palette_' . $mode][$key] = preg_match('/^#[0-9a-f]{6}$/iD', $value) ? strtoupper($value) : $fallback;
            }
        }
        foreach (['brand_primary_color' => '#0E68B0', 'brand_accent_color' => '#00B696'] as $field => $fallback) {
            $candidate = strtoupper(trim($request->input($field)));
            $site[$field] = preg_match('/^#[0-9A-F]{6}$/', $candidate) === 1 ? $candidate : $fallback;
        }
        $site['font_family'] = substr(trim($request->input('font_family')), 0, 120);
        $fontUrl = trim($request->input('font_stylesheet_url'));
        $site['font_stylesheet_url'] = $fontUrl === '' || (filter_var($fontUrl, FILTER_VALIDATE_URL) && str_starts_with(strtolower($fontUrl), 'https://')) ? $fontUrl : '';
        $site['footer_text'] = substr(trim($request->input('footer_text')), 0, 500);
        $site['footer_bottom_text'] = substr(trim($request->input('footer_bottom_text')), 0, 500);
        foreach (Appearance::TYPE_SIZES as $tag) {
            $size = Appearance::fontSize($request->input('font_size_' . $tag, (string)($original['font_sizes'][$tag] ?? '')));
            if ($size === null) unset($site['font_sizes'][$tag]);
            else $site['font_sizes'][$tag] = $size;
        }
        $html = new HtmlContent($this->config->paths(), $site);
        foreach (['footer_text', 'footer_bottom_text'] as $field) {
            if (array_key_exists($field . '_html', $request->post)) {
                $site[$field . '_html'] = $html->sanitize(substr($request->input($field . '_html'), 0, 16000));
            }
        }
        $site['footer_icon_links'] = substr(trim($request->input('footer_icon_links')), 0, 4000);
        foreach (['footer_top_columns', 'footer_bottom_columns'] as $field) $site[$field] = max(1, min(4, (int)$request->input($field, '2')));
        $site['theme'] = $site['theme'] ?? 'default';
        $site['brand_display'] = in_array($request->input('brand_display'), ['text', 'logo', 'logo_with_text'], true)
            ? $request->input('brand_display')
            : 'text';
        $site['brand_logo_alt'] = trim($request->input('brand_logo_alt')) !== '' ? trim($request->input('brand_logo_alt')) : $site['name'];
        $bodyEditor = in_array($request->input('editor_body_editor'), ['rich_html', 'source_html'], true) ? $request->input('editor_body_editor') : 'rich_html';
        $editor = [
            'body_editor' => $bodyEditor,
            'html_toolbar' => trim($request->input('editor_html_toolbar')) !== '' ? trim($request->input('editor_html_toolbar')) : 'undo redo bold italic underline strike heading quote code ul ol task link image table hr preview source',
            'html_height' => trim($request->input('editor_html_height')) !== '' ? trim($request->input('editor_html_height')) : '24rem',
        ];
        $integrations = $this->config->integrations();
        $integrations['mail_provider'] = in_array($request->input('mail_provider'), ['disabled', 'php_mail', 'mailgun'], true) ? $request->input('mail_provider') : 'disabled';
        $integrations['mail_from'] = trim($request->input('mail_from'));
        $integrations['mail_to'] = trim($request->input('mail_to'));
        $integrations['mail_copy_to_sender'] = $request->input('mail_copy_to_sender') === '1';
        $integrations['mailgun_domain'] = trim($request->input('mailgun_domain'));
        $integrations['mailgun_region'] = $request->input('mailgun_region') === 'eu' ? 'eu' : 'us';
        $previousCaptchaVersion = Recaptcha::version($integrations);
        $previousCaptchaSiteKey = trim((string)($integrations['recaptcha_site_key'] ?? ''));
        $integrations['recaptcha_version'] = $request->input('recaptcha_version', $previousCaptchaVersion) === 'v2'
            ? 'v2' : Recaptcha::DEFAULT_VERSION;
        $integrations['recaptcha_site_key'] = trim($request->input('recaptcha_site_key'));
        $integrations['recaptcha_custom_theme'] = $request->input('recaptcha_custom_theme') === '1';
        $integrations['google_maps_embed'] = $request->input('google_maps_embed') === '1';
        $measurementId = strtoupper(trim($request->input('analytics_measurement_id')));
        $integrations['analytics_measurement_id'] = preg_match('/^G-[A-Z0-9]{4,20}$/', $measurementId) === 1 ? $measurementId : '';

        $branding = new BrandAssetManager($this->config->paths());
        $newFiles = [];
        $fonts = new LocalFontManager($this->config->paths());
        $newFont = null;
        $siteCommitted = false;
        try {
            $site = array_replace($site, $this->submittedFormats($request, $original));
            if (!$this->isSupportedTimezone((string)$site['timezone'])) {
                throw new RuntimeException('Select a timezone supported by this server.');
            }
            foreach (['mail_from', 'mail_to'] as $mailField) {
                if ($integrations[$mailField] !== '' && filter_var($integrations[$mailField], FILTER_VALIDATE_EMAIL) === false) {
                    throw new RuntimeException(ucwords(str_replace('_', ' ', $mailField)) . ' must be a valid email address.');
                }
            }
            $secretStore = new SecretStore($this->config->paths());
            if (trim($request->input('mailgun_api_key')) !== '') {
                $integrations['mailgun_api_key'] = $secretStore->encrypt(trim($request->input('mailgun_api_key')));
            } elseif ($request->input('remove_mailgun_api_key') === '1') {
                unset($integrations['mailgun_api_key']);
            }
            $newCaptchaSecret = trim($request->input('recaptcha_secret_key'));
            if ($integrations['recaptcha_site_key'] !== '' && $integrations['recaptcha_version'] !== $previousCaptchaVersion
                && ($integrations['recaptcha_site_key'] === $previousCaptchaSiteKey
                    || ($newCaptchaSecret === '' && !empty($integrations['recaptcha_secret_key'])))) {
                throw new RuntimeException('Enter the matching site and secret keys when switching reCAPTCHA versions.');
            }
            if ($newCaptchaSecret !== '') {
                $integrations['recaptcha_secret_key'] = $secretStore->encrypt($newCaptchaSecret);
            } elseif ($request->input('remove_recaptcha_secret_key') === '1') {
                unset($integrations['recaptcha_secret_key']);
            }
            if ($integrations['mail_provider'] === 'mailgun' && ($integrations['mailgun_domain'] === '' || empty($integrations['mailgun_api_key']))) {
                throw new RuntimeException('Mailgun requires a domain and API key.');
            }
            if (($integrations['recaptcha_site_key'] === '') !== empty($integrations['recaptcha_secret_key'])) {
                throw new RuntimeException('reCAPTCHA requires both a site key and a secret key.');
            }

            $logo = $branding->saveUpload((array)($_FILES['brand_logo'] ?? []), 'logo');
            if ($logo !== null) {
                $newFiles[] = $logo;
                $site['brand_logo'] = $logo;
            } elseif ($request->input('remove_brand_logo') === '1') {
                unset($site['brand_logo']);
                $site['brand_display'] = 'text';
            }

            $favicon = $branding->saveUpload((array)($_FILES['favicon'] ?? []), 'favicon');
            if ($favicon !== null) {
                $newFiles[] = $favicon;
                $site['favicon'] = $favicon;
            } elseif ($request->input('remove_favicon') === '1') {
                unset($site['favicon']);
                if (isset($site['theme_favicons'][$site['theme']])) {
                    $site['theme_favicons'][$site['theme']] = '';
                }
            }

            $darkLogo = $branding->saveUpload((array)($_FILES['brand_logo_dark'] ?? []), 'logo-dark');
            if ($darkLogo !== null) {
                $newFiles[] = $darkLogo;
                $site['brand_logo_dark'] = $darkLogo;
            } elseif ($request->input('remove_brand_logo_dark') === '1') {
                unset($site['brand_logo_dark']);
            }

            if ($site['brand_display'] !== 'text' && $branding->resolveUrl((string)($site['brand_logo'] ?? '')) === null) {
                throw new RuntimeException('Upload a valid brand logo before selecting a logo display mode.');
            }

            $newFont = $fonts->saveUpload((array)($_FILES['local_font'] ?? []));
            if ($newFont !== null) $site['local_font'] = $newFont;
            elseif ($request->input('remove_local_font') === '1') unset($site['local_font']);

            $this->files->writeJson($this->config->paths()->configPath('editor.json'), $editor);
            (new \Batoi\Press\Content\WebsiteDocumentStore($this->config->paths(), $this->files))->commit('site', $site, $request->input('expected_revision'));
            $siteCommitted = true;
            $this->files->writeJson($this->config->paths()->configPath('integrations.json'), $integrations);
        } catch (\Batoi\Press\Content\MenuConflictException $exception) {
            if ($newFont !== null) $fonts->discardUpload($newFont);
            foreach ($newFiles as $newFile) $branding->removeOwned($newFile);
            return Response::html($this->layout('Settings', '<p class="bp-error">Site settings changed during this request. Reload before saving. Editor preferences may already have been saved.</p>'), 409);
        } catch (RuntimeException $exception) {
            if (!$siteCommitted && $newFont !== null) {
                $fonts->discardUpload($newFont);
                if (isset($original['local_font'])) $site['local_font'] = $original['local_font'];
                else unset($site['local_font']);
            }
            foreach ($siteCommitted ? [] : $newFiles as $newFile) {
                $branding->removeOwned($newFile);
            }
            $message = ($siteCommitted ? 'Site settings were saved, but integration settings could not be completed. Reload and verify before retrying. ' : '') . $exception->getMessage();
            return Response::html($this->layout('Settings', $this->form($site, $editor, $message, $integrations)), $siteCommitted ? 500 : 400);
        }

        foreach (['brand_logo', 'brand_logo_dark', 'favicon'] as $key) {
            $before = (string)($original[$key] ?? '');
            $after = (string)($site[$key] ?? '');
            if ($before !== '' && $before !== $after) {
                $branding->removeOwned($before);
            }
            if ($before !== $after) {
                $action = 'branding.' . $key . '.' . ($after === '' ? 'removed' : ($before === '' ? 'uploaded' : 'replaced'));
                $this->audit->record((string)($this->user['username'] ?? 'admin'), $action, $after !== '' ? $after : $before, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
            }
        }
        if ((string)($original['brand_display'] ?? 'text') !== (string)$site['brand_display']) {
            $this->audit->record((string)($this->user['username'] ?? 'admin'), 'branding.display.updated', (string)$site['brand_display'], (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        }
        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'settings.updated', 'site', (string)($_SERVER['REMOTE_ADDR'] ?? ''));

        return Response::redirect('/admin/settings');
    }

    private function input(string $label, string $name, string $value): string
    {
        return '<label>' . $this->e($label) . ' <input type="text" name="' . $this->e($name) . '" value="' . $this->e($value) . '" required></label>';
    }

    private function timezoneSelect(string $value): string
    {
        $groups = [];
        foreach ($this->supportedTimezones() as $timezone) {
            $parts = explode('/', $timezone, 2);
            $group = count($parts) === 2 ? $parts[0] : 'Global';
            $groups[$group][] = $timezone;
        }

        $options = '';
        if (!$this->isSupportedTimezone($value)) {
            $options .= '<option value="' . $this->e($value) . '" selected disabled>Unsupported configured timezone — ' . $this->e($value) . '</option>';
        }
        foreach ($groups as $group => $timezones) {
            $options .= '<optgroup label="' . $this->e($group) . '">';
            foreach ($timezones as $timezone) {
                $selected = $timezone === $value ? ' selected' : '';
                $options .= '<option value="' . $this->e($timezone) . '"' . $selected . '>' . $this->e(str_replace('_', ' ', $timezone)) . '</option>';
            }
            $options .= '</optgroup>';
        }

        return '<label>Timezone <select name="timezone" required>' . $options . '</select><span class="bp-field-help">All timezones available in this server&#039;s PHP timezone database.</span></label>';
    }

    private function supportedTimezones(): array
    {
        return \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);
    }

    private function isSupportedTimezone(string $timezone): bool
    {
        return in_array($timezone, $this->supportedTimezones(), true);
    }

    private function brandingField(array $site): string
    {
        $manager = new BrandAssetManager($this->config->paths());
        $branding = $manager->branding($site);
        $logo = (string)($branding['logo_url'] ?? '');
        $logoPreview = '<div class="bp-branding-current"><strong>Current public identity</strong>'
            . ($logo !== '' ? '<img src="' . $this->e($logo) . '" alt="' . $this->e((string)$branding['logo_alt']) . '">' : '<span>' . $this->e((string)$branding['site_name']) . '</span>')
            . '<small>Effective mode: ' . $this->e(str_replace('_', ' + ', (string)$branding['display'])) . '</small></div>';

        $display = (string)($site['brand_display'] ?? 'text');
        $modes = '<fieldset class="bp-field-wide"><legend>Header identity</legend><div class="bp-segmented-control">';
        foreach (['text' => 'Text', 'logo' => 'Logo', 'logo_with_text' => 'Logo + text'] as $value => $label) {
            $modes .= '<label><input type="radio" name="brand_display" value="' . $this->e($value) . '"' . ($display === $value ? ' checked' : '') . '><span>' . $this->e($label) . '</span></label>';
        }
        $modes .= '</div></fieldset>';

        $logoFields = '<label>Logo alt text <input type="text" name="brand_logo_alt" value="' . $this->e((string)($site['brand_logo_alt'] ?? $site['name'] ?? '')) . '"><span class="bp-field-help">Defaults to the site name.</span></label>'
            . '<label>Upload brand logo <input type="file" name="brand_logo" accept=".svg,.png,.jpg,.jpeg,.gif,.webp,image/svg+xml,image/png,image/jpeg,image/gif,image/webp"><span class="bp-field-help">SVG, PNG, JPG, GIF, or WebP up to 2 MB and 4096 x 4096.</span></label>';
        if ((string)($site['brand_logo'] ?? '') !== '') {
            $logoFields .= '<label class="bp-field-wide bp-check-option"><input type="checkbox" name="remove_brand_logo" value="1"> Remove current brand logo</label>';
        }
        $logoFields .= '<label>Dark-mode logo <input type="file" name="brand_logo_dark" accept=".svg,.png,.jpg,.jpeg,.gif,.webp,image/svg+xml,image/png,image/jpeg,image/gif,image/webp"><span class="bp-field-help">Optional alternate logo used on dark surfaces.</span></label>';
        if ((string)($site['brand_logo_dark'] ?? '') !== '') {
            $logoFields .= '<label class="bp-check-option"><input type="checkbox" name="remove_brand_logo_dark" value="1"> Remove dark-mode logo</label>';
        }

        $favicon = (string)($site['favicon'] ?? '');
        $fallbackUrl = $this->defaultFaviconDataUri() ?: $this->assetUrl('/assets/img/batoi-press/press-color-tile-32.png');
        $effectiveFavicon = (string)($branding['favicon_url'] ?? '');
        $previewUrl = $effectiveFavicon !== '' ? (str_starts_with($effectiveFavicon, '/assets/images/site/') ? $effectiveFavicon : $this->assetUrl($effectiveFavicon)) : $fallbackUrl;
        $previewLabel = $favicon !== '' && $manager->resolveUrl($favicon) !== null ? 'Current favicon' : 'Current favicon (default)';
        $notice = $favicon !== '' && $manager->resolveUrl($favicon) === null ? '<small>Configured favicon file was not found. Showing the default Batoi Press icon.</small>' : '';
        $preview = '<div class="bp-favicon-current"><span>' . $this->e($previewLabel) . '</span><img src="' . $this->e($previewUrl) . '" alt="' . ($favicon !== '' ? 'Configured favicon preview' : 'Default Batoi Press favicon') . '">' . $notice . '</div>';
        $faviconFields = '<label class="bp-field-wide">Upload favicon <input type="file" name="favicon" accept=".ico,.png,.jpg,.jpeg,.webp,.svg,image/x-icon,image/png,image/jpeg,image/webp,image/svg+xml"><span class="bp-field-help">SVG, ICO, PNG, JPG, or WebP up to 1 MB. The admin favicon remains the Batoi Press logo.</span></label>';
        if ($favicon !== '') {
            $faviconFields .= '<label class="bp-field-wide bp-check-option"><input type="checkbox" name="remove_favicon" value="1"> Restore default favicon</label>';
        }

        return '<div class="bp-form-grid">' . $logoPreview . $preview . $modes . $logoFields . $faviconFields . '</div>';
    }

    private function dateFormatFields(array $site): string
    {
        $sample = (new \DateTimeImmutable('now', DateFormat::timezone($site)))->format(DATE_ATOM);
        $html = '<div class="bp-date-formats" data-bp-date-formats data-preview-url="' . $this->e(\bp_url('/admin/settings/date-preview')) . '">';
        foreach (['date'=>DateFormat::DATES, 'time'=>DateFormat::TIMES] as $kind=>$presets) {
            $current = DateFormat::preference($site, $kind);
            $custom = !in_array($current, $presets, true);
            $html .= '<fieldset><legend>' . ucfirst($kind) . ' Format</legend><div class="bp-date-format-options">';
            foreach ($presets as $format) {
                $preview = DateFormat::display($sample, array_replace($site, [$kind . '_format'=>$format]), $kind);
                $html .= '<label class="bp-format-choice"><input type="radio" name="' . $kind . '_format" value="' . $this->e($format) . '"' . (!$custom && $current === $format ? ' checked' : '') . '><span>' . $this->e($preview) . '</span><code>' . $this->e($format) . '</code></label>';
            }
            $html .= '<div class="bp-format-custom"><label class="bp-format-choice"><input type="radio" name="' . $kind . '_format" value="custom"' . ($custom ? ' checked' : '') . '><span>Custom</span></label><label><span class="bp-field-help">Custom ' . $kind . ' format</span><input type="text" name="' . $kind . '_format_custom" value="' . $this->e($current) . '" maxlength="80" spellcheck="false" autocomplete="off"></label></div>';
            $html .= '<p class="bp-field-help">Preview: <output data-bp-format-preview="' . $kind . '" aria-live="polite">' . $this->e(DateFormat::display($sample, $site, $kind)) . '</output></p></div></fieldset>';
        }
        return $html . '<p class="bp-field-help">Use PHP date-format characters, such as j F Y or g:i A. Escape literal letters with a backslash. Previews use the selected timezone; month and weekday names are in English. Display preferences do not change stored timestamps.</p><p class="bp-error" role="status" data-bp-format-error hidden></p></div>';
    }

    private function submittedFormats(Request $request, array $site): array
    {
        $formats = [];
        foreach (['date'=>DateFormat::DATES, 'time'=>DateFormat::TIMES] as $kind=>$presets) {
            $field = $kind . '_format';
            if (!array_key_exists($field, $request->post)) {
                $formats[$field] = DateFormat::preference($site, $kind);
                continue;
            }
            $selected = $request->input($field);
            if ($selected !== 'custom' && !in_array($selected, $presets, true)) throw new RuntimeException('Choose a supported ' . $kind . ' format or select Custom.');
            $formats[$field] = DateFormat::validate($selected === 'custom' ? $request->input($field . '_custom') : $selected);
        }
        return $formats;
    }

    public function datePreview(Request $request): Response
    {
        if ($request->method !== 'POST') return Response::json(['ok'=>false], 405)->withHeader('Allow', 'POST');
        if (!$this->csrf->validate($request->input('csrf_token'))) return Response::json(['ok'=>false, 'message'=>'Security token expired. Reload Settings.'], 400);
        try {
            $site = array_replace($this->config->site(), $this->submittedFormats($request, $this->config->site()));
            $site['timezone'] = $request->input('timezone', (string)($site['timezone'] ?? 'UTC'));
            if (!$this->isSupportedTimezone($site['timezone'])) throw new RuntimeException('Select a timezone supported by this server.');
            $sample = (new \DateTimeImmutable('now'))->format(DATE_ATOM);
            $examples = [];
            foreach (['date'=>DateFormat::DATES, 'time'=>DateFormat::TIMES] as $kind=>$formats) {
                foreach ($formats as $format) $examples[$kind][$format] = DateFormat::display($sample, array_replace($site, [$kind . '_format'=>$format]), $kind);
            }
            return Response::json(['ok'=>true, 'date'=>DateFormat::display($sample, $site), 'time'=>DateFormat::display($sample, $site, 'time'), 'examples'=>$examples]);
        } catch (RuntimeException $error) { return Response::json(['ok'=>false, 'message'=>$error->getMessage()], 422); }
    }

    private function editorSelect(string $value): string
    {
        $rich = $value === 'rich_html' ? ' selected' : '';
        $source = $value === 'source_html' ? ' selected' : '';
        return '<label>Body Editor <select name="editor_body_editor"><option value="rich_html"' . $rich . '>Batoi UIF Rich HTML</option><option value="source_html"' . $source . '>HTML Source</option></select><span class="bp-field-help">' . $this->e(ContentEditor::storageDescription()) . '</span></label>';
    }

    private function integrationFields(array $integrations): string
    {
        $provider = (string)($integrations['mail_provider'] ?? 'disabled');
        $options = '';
        foreach (['disabled' => 'Disabled', 'php_mail' => 'Server mail()', 'mailgun' => 'Mailgun'] as $value => $label) {
            $options .= '<option value="' . $value . '"' . ($provider === $value ? ' selected' : '') . '>' . $label . '</option>';
        }
        $mailgunSet = !empty($integrations['mailgun_api_key']);
        $recaptchaSet = !empty($integrations['recaptcha_secret_key']);
        $recaptchaVersion = Recaptcha::version($integrations);
        return '<div class="bp-form-grid">'
            . '<label>Mail provider <select name="mail_provider">' . $options . '</select></label>'
            . '<label>Default From email <input type="email" name="mail_from" value="' . $this->e((string)($integrations['mail_from'] ?? '')) . '"></label>'
            . '<div class="bp-check-stack"><label>Default To email <input type="email" name="mail_to" value="' . $this->e((string)($integrations['mail_to'] ?? '')) . '"></label>'
            . '<label class="bp-check-option"><input type="checkbox" name="mail_copy_to_sender" value="1"' . (($integrations['mail_copy_to_sender'] ?? false) === true ? ' checked' : '') . '><span>Copy to Sender<small>Cc the person submitting the contact form. Both recipients can see each other’s email address.</small></span></label></div>'
            . '<div><label>Mailgun domain <input type="text" name="mailgun_domain" value="' . $this->e((string)($integrations['mailgun_domain'] ?? '')) . '"></label></div>'
            . '<label>Mailgun region <select name="mailgun_region"><option value="us"' . (($integrations['mailgun_region'] ?? 'us') !== 'eu' ? ' selected' : '') . '>United States</option><option value="eu"' . (($integrations['mailgun_region'] ?? '') === 'eu' ? ' selected' : '') . '>Europe</option></select></label>'
            . '<label>Mailgun API key <input type="password" name="mailgun_api_key" value="" autocomplete="new-password" placeholder="' . ($mailgunSet ? 'Configured — leave blank to keep' : 'Enter private API key') . '"></label>'
            . ($mailgunSet ? '<label class="bp-check-option"><input type="checkbox" name="remove_mailgun_api_key" value="1"> Remove saved Mailgun key</label>' : '')
            . '<label>reCAPTCHA version <select name="recaptcha_version"><option value="v3"' . ($recaptchaVersion === 'v3' ? ' selected' : '') . '>V3 score-based (default)</option><option value="v2"' . ($recaptchaVersion === 'v2' ? ' selected' : '') . '>V2 checkbox</option></select></label>'
            . '<label>reCAPTCHA site key <input type="text" name="recaptcha_site_key" value="' . $this->e((string)($integrations['recaptcha_site_key'] ?? '')) . '"><span class="bp-field-help">Use a matching site and secret key. Existing V2 keys stay on V2 until you switch versions and supply a new pair.</span></label>'
            . '<label>reCAPTCHA secret key <input type="password" name="recaptcha_secret_key" value="" autocomplete="new-password" placeholder="' . ($recaptchaSet ? 'Configured — leave blank to keep' : 'Enter secret key') . '"></label>'
            . ($recaptchaSet ? '<label class="bp-check-option"><input type="checkbox" name="remove_recaptcha_secret_key" value="1"> Remove saved reCAPTCHA secret</label>' : '')
            . '<label class="bp-field-wide bp-check-option"><input type="checkbox" name="recaptcha_custom_theme" value="1"' . (($integrations['recaptcha_custom_theme'] ?? false) === true ? ' checked' : '') . '><span>Allow reCAPTCHA used by a custom theme<small>Adds reCAPTCHA browser sources to the generated policy. Your custom theme must render the form and verify tokens on the server. This does not enable CAPTCHA on the built-in form.</small></span></label>'
            . '<label class="bp-field-wide bp-check-option"><input type="checkbox" name="google_maps_embed" value="1"' . (($integrations['google_maps_embed'] ?? false) === true ? ' checked' : '') . '><span>Allow Google Maps embeds<small>Allows Google Maps iframe embeds in the generated policy. Explicit custom policies and hosting policies must allow these sources separately.</small></span></label>'
            . '<label>Google Analytics measurement ID <input type="text" name="analytics_measurement_id" value="' . $this->e((string)($integrations['analytics_measurement_id'] ?? '')) . '" placeholder="G-XXXXXXXXXX"></label>'
            . '<p class="bp-field-wide bp-field-help">Private keys are encrypted in local data storage and are never rendered back into this form.</p></div>';
    }

    private function maintenanceFields(array $site): string
    {
        $pages = new \Batoi\Press\Content\PageRepository($this->config->paths(), $this->files, new \Batoi\Press\Core\HtmlContent());
        $options = '<option value="">Default maintenance message</option>';
        foreach ($pages->all() as $page) {
            if (($page['status'] ?? '') === 'trashed') continue;
            $slug = (string)$page['slug'];
            $options .= '<option value="' . $this->e($slug) . '"' . (($site['maintenance_page'] ?? '') === $slug ? ' selected' : '') . '>' . $this->e((string)$page['title']) . '</option>';
        }
        return '<div class="bp-form-grid"><label>Maintenance mode <select name="maintenance_enabled"><option value="0">Off</option><option value="1"' . (!empty($site['maintenance_enabled']) ? ' selected' : '') . '>On</option></select></label><label>Maintenance page <select name="maintenance_page">' . $options . '</select><span class="bp-field-help">The selected page is shown to visitors, including its draft content. Choose a page intended for public display. Other drafts remain private.</span></label></div>';
    }

    private function archiveWidgetFields(array $site): string
    {
        $posts = new \Batoi\Press\Content\PostRepository($this->config->paths(), $this->files, new \Batoi\Press\Core\HtmlContent());
        $widgets = (new \Batoi\Press\Content\WidgetRepository($this->config->paths()))->load()['widgets'];
        $fields = '<div class="bp-form-grid">';
        foreach ($posts->types() as $type) {
            $fields .= '<label>' . $this->e(ucwords(str_replace('-', ' ', $type))) . ' archive <select name="archive_widget_' . $this->e($type) . '"><option value="">No archive widget</option>';
            foreach ($widgets as $widget) {
                $title = (string)($widget['title'] ?? '');
                $fields .= '<option value="' . $this->e($title) . '"' . (($site['archive_widgets'][$type] ?? '') === $title ? ' selected' : '') . '>' . $this->e($title) . '</option>';
            }
            $fields .= '</select></label>';
        }
        return $fields . '</div>';
    }

    private function categoryViewFields(array $site): string
    {
        $view = \Batoi\Press\Core\PostCategoryView::options((array)($site['post_category_view'] ?? []));
        $fields = '<div class="bp-form-grid"><label>Layout <select name="post_category_layout">';
        foreach (\Batoi\Press\Core\PostCategoryView::LAYOUTS as $value => $label) {
            $fields .= '<option value="' . $value . '"' . ($view['layout'] === $value ? ' selected' : '') . '>' . $label . '</option>';
        }
        $fields .= '</select></label>';
        foreach (['show_image' => 'Featured image', 'show_author' => 'Author', 'show_date' => 'Publication date'] as $field => $label) {
            $fields .= '<label>' . $label . ' <select name="post_category_' . $field . '"><option value="1"' . ($view[$field] ? ' selected' : '')
                . '>Show</option><option value="0"' . (!$view[$field] ? ' selected' : '') . '>Hide</option></select></label>';
        }
        return $fields . '</div>';
    }

    private function appearanceFields(array $site): string
    {
        $mode = (string)($site['appearance_mode'] ?? 'system');
        $options = '';
        foreach (['system' => 'Follow device', 'light' => 'Light', 'dark' => 'Dark'] as $value => $label) {
            $options .= '<option value="' . $value . '"' . ($mode === $value ? ' selected' : '') . '>' . $label . '</option>';
        }
        $paletteFields = '';
        foreach (['light', 'dark'] as $paletteMode) {
            $paletteFields .= '<details class="bp-field-wide"><summary>' . ucfirst($paletteMode) . ' theme colors (default theme)</summary><div class="bp-form-grid">';
            foreach (\Batoi\Press\Core\Appearance::palette($site, $paletteMode) as $key => $color) {
                $paletteFields .= $this->colorField(Appearance::LABELS[$key], 'palette_' . $paletteMode . '_' . $key, $color);
            }
            $paletteFields .= '</div></details>';
        }
        return '<div class="bp-form-grid"><label>Color mode <select name="appearance_mode">' . $options . '</select></label>'
            . '<label class="bp-check-option"><input type="checkbox" name="show_theme_toggle" value="1"' . (!empty($site['show_theme_toggle']) ? ' checked' : '') . '> Show visitor light/dark switch</label>'
            . '<label class="bp-check-option"><input type="checkbox" name="posts_load_more" value="1"' . (($site['posts_load_more'] ?? true) ? ' checked' : '') . '> Enable Load More on post archives (default theme)</label>' . $paletteFields
            . $this->colorField('Primary color', 'brand_primary_color', (string)($site['brand_primary_color'] ?? '#0E68B0'))
            . $this->colorField('Accent color', 'brand_accent_color', (string)($site['brand_accent_color'] ?? '#00B696'))
            . $this->localFontFields($site)
            . '<label>Font family <input type="text" name="font_family" value="' . $this->e((string)($site['font_family'] ?? 'proxima-nova')) . '" placeholder="proxima-nova"></label>'
            . '<label>Font stylesheet URL <input type="url" name="font_stylesheet_url" value="' . $this->e((string)($site['font_stylesheet_url'] ?? '')) . '" placeholder="https://fonts.googleapis.com/..."><span class="bp-field-help">Optional HTTPS Google Fonts or custom hosted stylesheet.</span></label>'
            . $this->typeSizeFields($site)
            . '<label>Top footer columns <input type="number" name="footer_top_columns" min="1" max="4" value="' . max(1,min(4,(int)($site['footer_top_columns'] ?? 2))) . '"><span class="bp-field-help">Arrange top-level Footer menu groups. Mobile layouts stack.</span></label>'
            . '<label>Bottom footer columns <input type="number" name="footer_bottom_columns" min="1" max="4" value="' . max(1,min(4,(int)($site['footer_bottom_columns'] ?? 2))) . '"></label>'
            . '<label class="bp-field-wide">Bottom footer text <textarea name="footer_bottom_text" rows="2" maxlength="500">' . $this->e((string)($site['footer_bottom_text'] ?? '')) . '</textarea></label>'
            . '<label class="bp-field-wide">Bottom footer icon links <textarea name="footer_icon_links" rows="4" maxlength="4000">' . $this->e((string)($site['footer_icon_links'] ?? '')) . '</textarea><span class="bp-field-help">One link per line: label | HTTPS URL or /local-path | UIF icon name or symbol. Example: RSS | /feed.xml | uif:rss-feed. You can also use a literal symbol such as ↗; HTML is not accepted. Labels stay visible for accessibility. Up to 12 links.</span></label>'
            . '<label class="bp-field-wide">Footer text <textarea name="footer_text" rows="3" maxlength="500">' . $this->e((string)($site['footer_text'] ?? '')) . '</textarea></label>'
            . '<details class="bp-field-wide"><summary>Footer HTML</summary><p class="bp-field-help">HTML replaces the corresponding plain text when supplied. Use the signed Public Footer template for PHP.</p>'
            . '<label>Footer text HTML <textarea name="footer_text_html" rows="4" maxlength="16000">' . $this->e((string)($site['footer_text_html'] ?? '')) . '</textarea></label>'
            . '<label>Bottom footer text HTML <textarea name="footer_bottom_text_html" rows="4" maxlength="16000">' . $this->e((string)($site['footer_bottom_text_html'] ?? '')) . '</textarea></label>'
            . '<p>' . AdminLayout::buttonLink('Manage footer template', '/admin/theme-templates/edit/' . rawurlencode((string)($site['theme'] ?? 'default')) . '/footer', 'code', true) . '</p></details></div>';
    }

    private function colorField(string $label, string $name, string $value): string
    {
        $value = $this->e(strtoupper($value));
        $label = $this->e($label);
        return '<div data-bp-color-field><label for="' . $name . '">' . $label . '</label><div class="bp-color-inputs">'
            . '<input id="' . $name . '" type="text" name="' . $name . '" value="' . $value . '" pattern="#[0-9A-Fa-f]{6}" maxlength="7" spellcheck="false" required>'
            . '<input type="color" value="' . $value . '" aria-label="Choose ' . strtolower($label) . '"></div></div>';
    }

    private function typeSizeFields(array $site): string
    {
        $fields = '<fieldset class="bp-field-wide"><legend>Public content font sizes</legend><p class="bp-field-help">Enter a size in pixels. Leave blank to use the theme’s size.</p><div class="bp-form-grid">';
        foreach (Appearance::TYPE_SIZES as $tag) {
            $fields .= '<label>' . strtoupper($tag) . ' (px) <input type="number" min="10" max="96" name="font_size_' . $tag . '" value="' . (Appearance::fontSize($site['font_sizes'][$tag] ?? null) ?? '') . '"></label>';
        }
        return $fields . '</div></fieldset>';
    }

    private function localFontFields(array $site): string
    {
        $url = is_string($site['local_font'] ?? null) ? $site['local_font'] : '';
        $active = (new LocalFontManager($this->config->paths()))->resolve($url) !== null;
        $html = '<div class="bp-field-wide bp-local-font-fields"><label>Upload local font <input type="file" name="local_font" accept=".woff2,.woff,.ttf,.otf"><span class="bp-field-help">WOFF2, WOFF, TTF or OTF, up to 5 MB. Save Settings to use this font on the public site. It takes precedence over the font family and external stylesheet below.</span></label>';
        if ($url !== '') {
            $html .= '<p class="bp-field-help">' . ($active ? 'Current local font: <a href="' . $this->e(\bp_url($url)) . '">' . 'Download ' . $this->e(strtoupper(pathinfo($url, PATHINFO_EXTENSION))) . '</a>' : 'The configured local font is unavailable. Upload another font or use the fallback settings.') . '</p>';
            $html .= '<label class="bp-check-option"><input type="checkbox" name="remove_local_font" value="1"><span>Stop using the local font<small>The file stays in Media. Replacing a font also retains the previous file.</small></span></label>';
        }
        return $html . '<p class="bp-field-help">Upload a font licensed for web use. Use a regular face; the browser synthesizes bold and italic. Themes must honor the site font setting.</p></div>';
    }

    private function section(string $title, string $description, string $body): string
    {
        $id = 'settings-' . strtolower(str_replace(' ', '-', $title));
        return '<section id="' . $this->e($id) . '" tabindex="-1" class="bp-editor-panel"><header><h2>' . $this->e($title) . '</h2><p>' . $this->e($description) . '</p></header>' . $body . '</section>';
    }

    private function changeGuidance(): string
    {
        return '<div class="bp-admin-guidance-grid">'
            . $this->guidanceCard('Public identity', 'Name, logo, favicon, locale, and timezone affect public presentation.', 'site')
            . $this->guidanceCard('Canonical URL', 'Base URL is used by feeds, sitemap output, and static export metadata.', 'file')
            . $this->guidanceCard('Editor behavior', 'Editor settings apply to page and post body fields after the next editor load.', 'edit')
            . '</div>';
    }

    private function guidanceCard(string $title, string $description, string $icon): string
    {
        return '<article><span>' . AdminLayout::icon($icon) . '</span><div><strong>' . $this->e($title) . '</strong><p>' . $this->e($description) . '</p></div></article>';
    }

    private function layout(string $title, string $body): string
    {
        return AdminLayout::render($title, $body);
    }

    private function assetUrl(string $path): string
    {
        $file = $this->publicFile($path);
        return '/' . ltrim($path, '/') . (is_file($file) ? '?v=' . filemtime($file) : '');
    }

    private function defaultFaviconDataUri(): string
    {
        $file = $this->publicFile('/assets/img/batoi-press/press-color-tile-32.png');
        $contents = is_file($file) ? file_get_contents($file) : false;
        return is_string($contents) && $contents !== '' ? 'data:image/png;base64,' . base64_encode($contents) : '';
    }

    private function publicFile(string $path): string
    {
        return dirname(__DIR__, 2) . '/public_html/' . ltrim($path, '/');
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
