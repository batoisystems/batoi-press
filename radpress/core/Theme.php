<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

final class Theme
{
    public function __construct(
        private readonly Paths $paths,
        private readonly array $site,
        private readonly bool $warmImages = false
    ) {
    }

    public function usesRelatedBodies(): bool
    {
        $slug = (new ThemeManager($this->paths))->activeSlug($this->site);
        return ($this->site['related_post_bodies'] ?? ($slug !== 'default')) !== false;
    }

    public function render(string $layout, array $data = [], int $status = 200, array $options = []): Response
    {
        $manager = new ThemeManager($this->paths);
        $slug = $manager->activeSlug($this->site);
        $isSearchResults = $layout === 'search' && isset($data['search']);
        $layoutFile = $this->paths->themePath($slug . '/layouts/' . $layout . '.php');
        $archiveOverride = null;
        if (in_array($layout, ['blog', 'category'], true) && isset($data['archivePath'])) {
            $archiveOverride = PostCategoryView::archiveOverride($this->site, $data['archivePath'], $data['category'] ?? '');
            if ($archiveOverride !== null) {
                $layoutFile = $this->paths->themePath('default/layouts/blog.php');
            }
        }
        if ($isSearchResults && !is_file($layoutFile)) {
            $layoutFile = $this->paths->themePath('default/layouts/search.php');
        }
        if ($layout === 'category' && !is_file($layoutFile)) {
            $layoutFile = $this->paths->themePath('default/layouts/blog.php');
        }
        if ($layout === 'contact' && !is_file($layoutFile)) {
            $layoutFile = $this->paths->themePath('default/layouts/contact.php');
        }
        if (!is_file($layoutFile)) {
            $layoutFile = $this->paths->themePath($slug . '/layouts/404.php');
            $status = 404;
        }

        $localFont = (new LocalFontManager($this->paths))->css($this->site, (bool)($options['localized_assets'] ?? true));
        $site = $this->site;
        $themePaths = $this->paths;
        if ($localFont !== '') {
            $site['font_family'] = LocalFontManager::FAMILY;
            $site['font_stylesheet_url'] = '';
        }
        $recordKey = isset($data['page']) ? 'page' : 'post';
        $searchRecord = null;
        if ($status === 200 && empty($options['preview_banner']) && is_array($data[$recordKey] ?? null)) {
            $searchRecord = SocialMetadata::searchDefaults($data[$recordKey], $site, (bool)($data['isHomepage'] ?? false));
        }
        $base = SocialMetadata::siteBase((string)($site['base_url'] ?? ''));
        $canonicalUrl = $base === '' ? '' : (isset($data['canonicalPath'])
            ? $base . $data['canonicalPath']
            : SocialMetadata::canonical($base, (string)($_SERVER['REQUEST_URI'] ?? '/')));
        extract($data, EXTR_SKIP);
        $theme = $manager->context($slug);
        if (array_filter($theme['errors'] ?? [], static fn(string $error): bool => preg_match('/^(?:PHP requires|PRESS requires|.*theme (?:contract|compatibility|token|color|partial)|Theme colors)/i',$error) === 1)) return Response::html('The active theme requires compatibility review. Use Themes to select a compatible theme.',503);
        foreach ($theme['tokens'] ?? [] as $mode => $palette) $site['palette_' . $mode] = array_replace($palette, (array)($site['palette_' . $mode] ?? []));
        $branding = (new BrandAssetManager($this->paths))->branding($site);
        $localizedAssets = (bool)($options['localized_assets'] ?? true);
        $regions = new PageRegions($this->paths, $site);
        $regionMarkup = $status === 200 ? $regions->replacements(
            (array)($data['page'] ?? []), $options['region_defaults'] ?? $regions->themeDefaults($slug)
        ) : [];
        $missingRegions = [];
        $previousDates = $GLOBALS['bp_date_settings'] ?? null;
        $GLOBALS['bp_date_settings'] = $site;
        $previousResolver = $GLOBALS['bp_theme_asset_resolver'] ?? null;
        $GLOBALS['bp_theme_asset_resolver'] = static fn(string $path): string => $manager->assetUrl($slug, $path, $localizedAssets);

        try {
            ob_start();
            require $layoutFile;
            $content = (string)ob_get_clean();
            if ($status === 200 && in_array($layout, ['blog', 'category'], true) && !empty($data['categories'])
                && !str_contains($content, 'data-bp-post-category-filter') && !str_contains($content, 'bp-category-filter')) {
                $content = PostCategoryView::filter($data['archivePath'] ?? '/blog', $data['categories'], $data['category'] ?? '') . $content;
            }
            if ($layout === 'post' && isset($data['discussionHtml'])) {
                $content .= $data['discussionHtml'];
            }
            if (($layout === 'contact' || ($data['page']['template'] ?? '') === 'contact') && isset($data['contact'])
                && ($status === 200 || !empty($data['contact']['errors']))) {
                $content = \Batoi\Press\Application\Recaptcha::upgradeBundledContactMarkup($content, $data['contact']);
                $content = \Batoi\Press\Application\ContactController::withFeedback($content, $data['contact']);
            }
            $mediaSettings = isset($data['page']) ? (array)$data['page'] + ['lazy_images' => true] : ['lazy_images' => $layout === 'post'];
            $content = (new MediaPerformance($this->paths))->markup($content, $mediaSettings, $localizedAssets,
                $status === 200 && $localizedAssets && $this->warmImages && empty($options['preview_banner'])
                && ($this->site['generate_webp_on_request'] ?? true) !== false);
            if ($localizedAssets && function_exists('bp_localize_markup_urls')) {
                $content = \bp_localize_markup_urls($content);
            }

            if ($searchRecord !== null) {
                if ($recordKey === 'page') $page = $searchRecord;
                else $post = $searchRecord;
            }
            $baseFile = $this->paths->themePath($slug . '/layouts/base.php');
            if ($regionMarkup !== []) {
                $boundary = bin2hex(random_bytes(8));
                $regionStart = '<!--bp-page-start-' . $boundary . '-->';
                $regionEnd = '<!--bp-page-end-' . $boundary . '-->';
                $content = $regionStart . $content . $regionEnd;
            }
            ob_start();
            require $baseFile;
            $html = (string)ob_get_clean();
            if ($regionMarkup !== []) {
                [$html, $missingRegions] = $regions->apply($html, $regionStart, $regionEnd, $regionMarkup);
            }
        } finally {
            if ($previousDates === null) unset($GLOBALS['bp_date_settings']);
            else $GLOBALS['bp_date_settings'] = $previousDates;
            if ($previousResolver === null) {
                unset($GLOBALS['bp_theme_asset_resolver']);
            } else {
                $GLOBALS['bp_theme_asset_resolver'] = $previousResolver;
            }
        }

        $themeHead = $manager->tags($slug, 'head', $localizedAssets);
        $themeBody = $manager->tags($slug, 'body', $localizedAssets);
        $libraries = new AssetLibraryManager($this->paths);
        $head = ($status === 200 && empty($options['preview_banner'])
            ? SocialMetadata::missingSearchTags($html, $searchRecord ?? [], $canonicalUrl) : '')
            . $themeHead . $libraries->tags('head', $localizedAssets);
        if ($searchRecord !== null && !empty($data['isHomepage'])) {
            // A theme-only install can wrap the stock hero with its own identical page title.
            if (($searchRecord['id'] ?? '') === 'pg_home' && $slug !== 'default') {
                $heading = '<h1>' . htmlspecialchars((string)$searchRecord['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</h1>';
                $hero = $heading . '<p class="bp-hero-lead">';
                if (substr_count($html, $heading) === 2 && substr_count($html, $hero) === 1
                    && str_contains((string)($searchRecord['body'] ?? ''), $hero)) {
                    $html = str_replace($hero, '<p class="bp-hero-lead">', $html);
                }
            }
            $head .= SocialMetadata::homepageSchema($html, $this->site, $searchRecord);
        }
        if (str_contains($content, 'bp-block-container')) $head .= '<style>' . PageBlockRenderer::containerCss() . '</style>';
        if (str_contains($content, 'bp-block-grid')) $head .= '<style data-bp-grid-layout>' . PageBlockRenderer::gridCss() . '</style>';
        if (str_contains($html, 'bp-collection')) {
            $head .= '<link rel="stylesheet" href="' . htmlspecialchars($localizedAssets && function_exists('bp_url') ? \bp_url('/assets/css/collections.css') : '/assets/css/collections.css', ENT_QUOTES, 'UTF-8') . '">';
        }
        if ($localFont !== '') $head .= '<style data-bp-local-font>' . $localFont . '</style>';
        $typography = Appearance::typographyCss($site);
        if ($typography !== '') $head .= '<style>' . $typography . '</style>';
        if (array_filter($regionMarkup) !== []) {
            $head .= '<style>.bp-page-region{padding:1rem clamp(1rem,4vw,3rem);overflow-wrap:anywhere}.bp-page-region strong{font-size:1.2em}.bp-page-region p{margin:.4rem 0}.bp-page-region ul{display:flex;flex-wrap:wrap;gap:.5rem 1.25rem;list-style:none;margin:.5rem 0;padding:0}.bp-page-region-header{border-bottom:1px solid currentColor}.bp-page-region-footer{border-top:1px solid currentColor}</style>';
        }
        $body = $themeBody . $libraries->tags('body', $localizedAssets);
        $asset = static fn(string $path): string => htmlspecialchars($localizedAssets && function_exists('bp_url') ? \bp_url($path) : $path, ENT_QUOTES, 'UTF-8');
        // Delivered layouts may declare a sample icon or omit the link altogether.
        // Keep their signed files intact and use the same selection as Press Admin.
        if (isset($this->site['theme_favicons'][$slug]) && ($end = stripos($html, '</head>')) !== false) {
            $markup = substr($html, 0, $end);
            $markup = preg_replace('~<link\b[^>]*\srel\s*=\s*(["\'])(?:shortcut\s+)?icon\1[^>]*>~i', '', $markup) ?? $markup;
            $html = $markup . substr($html, $end);
            $head .= '<link rel="icon" href="' . $asset($branding['favicon_url'] ?? BrandAssetManager::DEFAULT_FAVICON) . '">';
        }
        // A custom header can remove the navbar that originally requested UIF.
        if (str_contains($html, 'data-bp-widget-uif') || str_contains($content, 'data-uif="tabs"')
            || ($regionMarkup !== [] && str_contains($html, 'data-uif='))
            || str_contains($content, 'data-bp-uif-content-target')) {
            if (!str_contains($html . $head, '/assets/uif/uif.css')) $head .= '<link rel="stylesheet" href="' . $asset('/assets/uif/uif.css') . '">';
            if (!str_contains($html . $head . $body, '/assets/uif/uif.iife.js')) $body .= '<script src="' . $asset('/assets/uif/uif.iife.js') . '" defer></script>';
            if (!str_contains($html . $head . $body, '/assets/uif/uif.js')) $body .= '<script src="' . $asset('/assets/uif/uif.js') . '" defer></script>';
        }
        if (str_contains($html, 'data-bp-countdown')) $body .= '<script src="' . $asset('/assets/js/countdown.js') . '" defer></script>';
        if ($archiveOverride !== null || str_contains($html, 'bp-widget-') || str_contains($html, 'bp-category-filter')) {
            $head .= '<link rel="stylesheet" href="' . $asset('/assets/css/structured-content.css') . '">';
        }
        $integrationsPath = $this->paths->configPath('integrations.json');
        $integrations = is_file($integrationsPath) ? (new FileStore())->readJson($integrationsPath) : [];
        $measurementId = strtoupper((string)($integrations['analytics_measurement_id'] ?? ''));
        $inlineScripts = [];
        if (!$isSearchResults && preg_match('/^G-[A-Z0-9]{4,20}$/', $measurementId) === 1) {
            $encodedId = rawurlencode($measurementId);
            $jsonId = json_encode($measurementId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $analyticsScript = 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("js",new Date());gtag("config",' . $jsonId . ');';
            $inlineScripts[] = $analyticsScript;
            $head .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $encodedId . '"></script><script>' . $analyticsScript . '</script>';
        }
        $page = is_array($data['page'] ?? null) ? $data['page'] : [];
        $head .= (new MediaPerformance($this->paths))->head($page, $localizedAssets);
        $pageCss = (string)($page['custom_css'] ?? '');
        $pageJs = (string)($page['custom_js'] ?? '');
        $code = '';
        if ($pageCss !== '' || $pageJs !== '') {
            // A preview or a caller-supplied page array is not permission to execute code.
            $id = (string)($page['slug'] ?? '');
            $meta = $this->paths->contentPath('pages/' . $id . '/meta.json');
            $record = $id !== '' && Slug::normalize($id) === $id && strlen($id) <= 240
                && !is_link(dirname($meta)) && !is_link($meta) && is_file($meta) ? (new FileStore())->readJson($meta) : [];
            if (($record['slug'] ?? '') === $id && ($record['custom_css'] ?? '') === $pageCss && ($record['custom_js'] ?? '') === $pageJs) {
                $code = hash('sha256', serialize([$pageCss, $pageJs]));
            } else {
                $pageCss = $pageJs = '';
            }
        }
        if ($pageCss !== '' && preg_match('#</style(?=[\s/>])#i', $pageCss) !== 1) {
            $head .= '<style data-bp-page-css>' . $pageCss . '</style>';
        }
        if ($pageJs !== '' && preg_match('#</script(?=[\s/>])#i', $pageJs) !== 1) {
            $body .= '<script data-bp-page-js>' . $pageJs . '</script>';
            $inlineScripts[] = $pageJs;
        }
        if ($head !== '') {
            $html = preg_replace_callback('~</head\s*>~i', static fn(array $match): string => $head . $match[0], $html, 1, $inserted) ?? $html;
            if ($inserted === 0) $html = $head . $html;
        }
        if ($body !== '') {
            $html = str_contains($html, '</body>') ? str_replace('</body>', $body . '</body>', $html) : $html . $body;
        }
        $previewBanner = (string)($options['preview_banner'] ?? '');
        if ($previewBanner !== '') {
            if ($missingRegions !== []) $previewBanner .= '<p role="status">This theme did not expose a clear page ' . implode(' or ', $missingRegions) . ' for replacement.</p>';
            $html = preg_replace('/<body\b([^>]*)>/i', '<body$1>' . $previewBanner, $html, 1) ?? $html;
        }
        // The built-in prose renderer loads one pinned math component for TeX notation.
        $prose = (string)($page['body'] ?? $data['post']['body'] ?? '');
        $math = (str_contains($prose, '\\(') && str_contains($prose, '\\)'))
            || (str_contains($prose, '\\[') && str_contains($prose, '\\]'));
        $response = Response::html($html, $status)->withCspContext(
            $slug, pathinfo($layoutFile, PATHINFO_FILENAME), (string)($page['slug'] ?? ''), $this->paths, $code, $math
        );
        foreach ($inlineScripts as $script) {
            $response = $response->withInlineScript($script);
        }
        return $response;
    }

    public function pageLayout(string $template): string
    {
        $manager = new ThemeManager($this->paths);
        $slug = $manager->activeSlug($this->site);
        $layout = $manager->resolvePageLayout($slug, $template);
        if ($template === 'contact' && $layout === 'page' && ($manager->pageTemplates($slug)['contact']['layout'] ?? '') !== 'page') return 'contact';
        return $layout;
    }
}
