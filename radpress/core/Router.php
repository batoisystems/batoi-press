<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Admin\DashboardController;
use Batoi\Press\Admin\AdminLayout;
use Batoi\Press\Admin\AifController;
use Batoi\Press\Admin\AuditController;
use Batoi\Press\Admin\AuthController;
use Batoi\Press\Admin\BackupController;
use Batoi\Press\Admin\CacheController;
use Batoi\Press\Admin\CommentController;
use Batoi\Press\Admin\ConnectionController;
use Batoi\Press\Admin\ExportController;
use Batoi\Press\Admin\MediaController;
use Batoi\Press\Admin\ImportController;
use Batoi\Press\Admin\MenuController;
use Batoi\Press\Admin\PageController;
use Batoi\Press\Admin\PageRegionController;
use Batoi\Press\Admin\PostController;
use Batoi\Press\Admin\ProductController;
use Batoi\Press\Admin\SecurityController;
use Batoi\Press\Admin\SettingsController;
use Batoi\Press\Admin\ThemeTemplateController;
use Batoi\Press\Admin\UpdateController;
use Batoi\Press\Admin\UserController;
use Batoi\Press\Admin\WidgetController;
use Batoi\Press\Application\ContactController;
use Batoi\Press\Application\Recaptcha;
use Batoi\Press\Application\PostDiscussion;
use Batoi\Press\Application\SiteSearch;
use Batoi\Press\Api\ApiController;
use Batoi\Press\Security\{StudioPairing, StudioResolver};
use Batoi\Press\Api\OAuthMetadataController;
use Batoi\Press\Content\CommentRepository;
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\ProductRepository;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\StaticExporter;
use Batoi\Press\Mcp\McpController;
use Batoi\Press\Security\Auth;
use Batoi\Press\Security\AdminAccess;
use Batoi\Press\Security\AccessTokenRepository;
use Batoi\Press\Security\Csrf;
use Batoi\Press\Security\RateLimiter;
use Batoi\Press\Security\Session;

final class Router
{
    public function __construct(
        private readonly Theme $theme,
        private readonly PageRepository $pages,
        private readonly PostRepository $posts,
        private readonly Config $config,
        private readonly ?ProductRepository $productRepository = null,
        private readonly StudioResolver $studioResolver = new StudioResolver(),
        private readonly ?PublicPageCache $cache = null
    ) {
    }

    public function dispatch(Request $request): Response
    {
        if ($request->path === \Batoi\Press\Application\PressDeliveryHistory::PATH) {
            return (new \Batoi\Press\Application\PressDeliveryHistory($this->config))->handle($request);
        }
        if ($request->path === '/commerce' || str_starts_with($request->path, '/commerce/')) {
            return (new \Batoi\Press\Commerce\StorefrontController($this->config, $this->theme))->handle($request);
        }
        if (preg_match('#^/forms/([a-z][a-z0-9-]{0,63})$#D', $request->path, $formMatch)) {
            if (!in_array($request->method, ['GET','POST'], true)) return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, POST');
            return (new \Batoi\Press\Application\FormController($this->config))->handle($formMatch[1], $request);
        }
        if ($request->path === '/.well-known/oauth-protected-resource' || $request->path === '/.well-known/oauth-protected-resource/mcp') {
            return (new OAuthMetadataController($this->config))->handle($request);
        }

        if ($request->path === '/api/v2' || str_starts_with($request->path, '/api/v2/')) {
            return (new ApiController($this->config, $this->pages, $this->posts, $this->studioResolver))->handle($request);
        }

        if ($request->path === '/mcp') {
            return (new McpController($this->config, $this->pages, $this->posts))->handle($request);
        }

        if ($request->path === '/sitemap.xml') {
            return Response::xml($this->sitemap());
        }

        if ($request->path === '/robots.txt' && in_array($request->method, ['GET', 'HEAD'], true)) {
            $site = SocialMetadata::siteBase((string)($this->config->site()['base_url'] ?? ''));
            $mount = (string)parse_url($site, PHP_URL_PATH);
            $robots = "User-agent: *\n";
            foreach (['admin', 'install.php', 'api/', 'mcp'] as $path) {
                $robots .= 'Disallow: ' . $mount . '/' . $path . "\n";
            }
            if ($site !== '') $robots .= 'Sitemap: ' . $site . "/sitemap.xml\n";
            return Response::body($robots, 'text/plain; charset=UTF-8');
        }

        if ($request->path === '/feed.xml') {
            return Response::xml($this->feed());
        }

        if ($request->path === '/contact/submit' && $request->method === 'POST') {
            return (new ContactController($this->config))->submit($request, $this->renderPage(...));
        }

        if (str_starts_with($request->path, '/media/')) {
            return $this->media(rawurldecode(substr($request->path, 7)), $request);
        }

        if ($request->path === '/favicon.ico' && in_array($request->method, ['GET', 'HEAD'], true)) {
            $paths = $this->config->paths();
            $icon = (string)($this->config->site()['favicon'] ?? '');
            if (!preg_match('#^/assets/(?:[\w-]+/)*[\w.-]+\.(?:png|ico|svg|jpe?g|webp)$#iD', $icon)
                || ((new BrandAssetManager($paths))->resolveUrl($icon) === null
                    && (new AssetManager($paths))->resolveAsset(substr($icon, 8)) === null)) {
                $icon = BrandAssetManager::DEFAULT_FAVICON;
            }
            // The selected icon can change on activation or rollback. Cache the image, not this choice.
            return Response::redirect($icon)->withHeader('Cache-Control', 'private, no-store');
        }

        if (in_array($request->path, [AssetResponse::CHECKLIST_DOWNLOAD, AssetResponse::CHECKLIST], true)) {
            $pdf = $this->config->paths()->publicPath(ltrim(AssetResponse::CHECKLIST, '/'));
            return AssetResponse::make($pdf, $request, $this->config->site());
        }

        if (str_starts_with($request->path, '/assets/')) {
            return $this->asset(rawurldecode(substr($request->path, 8)), $request);
        }

        if (str_starts_with($request->path, '/theme-assets/')) {
            return $this->themeAsset(rawurldecode(substr($request->path, 14)), $request);
        }

        $postType = explode('/', trim($request->path, '/'))[0];
        $isPostType = in_array($postType, $this->posts->types(), true);
        if ($isPostType && $request->path === '/' . $postType) {
            $publishedPosts = array_values(array_filter($this->posts->allPublished(false), static fn(array $post): bool => ($post['post_type'] ?? 'blog') === $postType));
            $categories = PostCategoryView::categories($publishedPosts);
            $category = $request->input('category');
            if ($category !== '' && !in_array($category, $categories, true)) return $this->notFound();
            if ($category !== '') {
                $publishedPosts = array_values(array_filter($publishedPosts, static fn(array $post): bool => (string)($post['category'] ?? '') === $category));
            }
            $perPage = max(1, min(48, (int)($this->config->site()['posts_per_page'] ?? 12)));
            $pageNumber = max(1, (int)($request->query['page'] ?? 1));
            $pageCount = max(1, (int)ceil(count($publishedPosts) / $perPage));
            if ($pageNumber > $pageCount) {
                return $this->notFound();
            }
            $response = $this->theme->render($category === '' ? 'blog' : 'category', [
                'posts' => $this->posts->withPublishedBodies(array_slice($publishedPosts, ($pageNumber - 1) * $perPage, $perPage)),
                'postUrls' => $this->posts->publicPaths($publishedPosts),
                'pageNumber' => $pageNumber,
                'pageCount' => $pageCount,
                'title' => $category !== '' ? $category : ucwords(str_replace('-', ' ', $postType)),
                'categories' => $categories,
                'category' => $category,
                'categoryView' => $category === '' ? null : PostCategoryView::options((array)($this->config->site()['post_category_view'] ?? [])),
                'archivePath' => '/' . $postType,
                'archiveWidget' => $this->archiveWidget($postType),
                'canonicalPath' => PostCategoryView::url('/' . $postType, $category, $pageNumber),
            ]);
            // Existing installations must explicitly select each archive.
            $selected = $this->config->site()['public_page_cache_paths'] ?? null;
            if ($this->cache !== null && $category === '' && $pageNumber === 1
                && is_array($selected) && in_array($request->path, $selected, true)) {
                return $this->cache->store($response, PostCategoryView::filter($request->path, $categories, ''));
            }
            return $response;
        }

        if ($request->path === '/shop') {
            return $this->theme->render('shop', ['products' => $this->products()->published(), 'title' => 'Shop']);
        }

        if (str_starts_with($request->path, '/product/')) {
            $product = $this->products()->findBySlug(Slug::normalize(rawurldecode(substr($request->path, 9))));
            return $product !== null && ($product['status'] ?? '') === 'published'
                ? $this->theme->render('product', ['product' => $product, 'title' => (string)$product['title'], 'commerceEnabled' => (new \Batoi\Press\Commerce\StoreSettings($this->config))->read()['enabled']])
                : $this->notFound();
        }

        if ($isPostType && str_starts_with($request->path, '/' . $postType . '/')) {
            $post = $this->posts->findByPath(substr($request->path, strlen($postType) + 2), $postType);
            if ($post === null || !PublicationState::isPublic($post)) {
                return $this->notFound();
            }
            $postPath = $this->posts->publicPath($post);
            $expanded = ($request->query['discussion'] ?? null) === '1';
            $commentsEnabled = ($this->config->site()['comments_enabled'] ?? false) === true
                && ($post['comments_closed'] ?? false) !== true;
            if ($expanded && !$commentsEnabled) return $this->notFound();
            if ($expanded && !in_array($request->method, ['GET', 'HEAD', 'POST'], true)) {
                return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, HEAD, POST');
            }
            $discussion = $commentsEnabled
                ? (new PostDiscussion($this->config))->handle($post, $postPath, $request, $expanded)
                : ['html' => '', 'status' => 200];
            if ($discussion instanceof Response) return $discussion;
            if (is_array($post['blocks'] ?? null) && $post['blocks'] !== []) {
                $post['body'] = (new PageBlockRenderer($this->config->paths(), $this->posts, $this->products(), $this->config->site()))->render($post['blocks']);
            }
            // Legacy PHP themes may use full bodies in their related article templates.
            $withBodies = $this->theme->usesRelatedBodies();
            $adjacent = $this->posts->adjacentPublished((string)($post['slug'] ?? ''), $withBodies);
            $response = $this->theme->render('post', [
                'post' => $post,
                'title' => (string)$post['title'],
                'canonicalPath' => $postPath,
                'discussionHtml' => $discussion['html'],
                'widgets' => $this->sidebarWidgets(),
                'recentPosts' => $this->posts->allPublished($withBodies),
                'postUrls' => $this->posts->publicPaths($this->posts->allPublished(false)),
                'previousPost' => $adjacent['previous'],
                'nextPost' => $adjacent['next'],
            ], $discussion['status']);
            if ($expanded) {
                return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex, follow');
            }
            \Batoi\Press\Application\HealthSamples::observe($this->config, $request, $response);
            if ($commentsEnabled) return $response->withHeader('Cache-Control', 'no-cache');
            return $this->cacheRecord($post, $response, true);
        }

        if (str_starts_with($request->path, '/admin')) {
            return $this->admin($request);
        }

        $homepage = self::homepageSlug($this->config->site());
        $page = $request->path === '/'
            ? $this->pages->findBySlug($homepage)
            : $this->pages->findByPath($request->path);

        if ($page === null && $request->path === '/search' && ($this->config->site()['search_enabled'] ?? false) === true) {
            if (!in_array($request->method, ['GET', 'HEAD'], true)) {
                return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, HEAD');
            }
            $search = new SiteSearch($this->pages, $this->posts, $this->products(), $homepage);
            return $this->theme->render('search', [
                'title' => 'Search',
                'canonicalPath' => '/search',
                'search' => $search->find($request->input('q'), (int)$request->input('page', '1')),
            ])->withHeader('X-Robots-Tag', 'noindex, follow')
                ->withHeader('Cache-Control', 'private, no-store')
                ->withHeader('Referrer-Policy', 'no-referrer');
        }

        if ($page !== null && PublicationState::isPublic($page) && ($page['slug'] ?? '') === $homepage
            && $request->path !== '/' && in_array($request->method, ['GET', 'HEAD'], true)) {
            $query = $request->query;
            unset($query['route']);
            $suffix = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $location = BasePath::detect($request->server) . '/' . ($suffix === '' ? '' : '?' . $suffix);
            return Response::body('Redirecting to homepage', 'text/plain; charset=UTF-8', 301)->withHeader('Location', $location);
        }

        if ($page === null || !PublicationState::isPublic($page)) return $this->notFound();
        $response = $this->renderPage($page, ($page['template'] ?? '') === 'contact' && ($request->query['contact'] ?? '') === 'sent'
            ? ['status' => 'sent'] : []);
        \Batoi\Press\Application\HealthSamples::observe($this->config, $request, $response);
        return $this->cacheRecord($page, $response);
    }

    private function cacheRecord(array $record, Response $response, bool $isPost = false): Response
    {
        if ($this->cache === null) return $response;
        $templates = $isPost ? ['post', 'page', 'landing'] : ['page', 'landing'];
        if (!in_array($record['template'] ?? 'page', $templates, true)) return $response;
        $blocks = (array)($record['blocks'] ?? []);
        foreach ($blocks as $block) {
            if (!is_array($block) || !in_array($block['type'] ?? 'html', ['html', 'gallery', 'posts', 'widget'], true)) return $response;
        }
        return $this->cache->store($response);
    }

    public static function homepageSlug(array $site): string
    {
        return Slug::normalize((string)($site['homepage'] ?? 'home'));
    }

    /** Routes dispatched before the general page resolver. */
    public static function shadowsPage(string $path, array $postTypes): bool
    {
        if ($path === '/') return false;
        $prefix = explode('/', ltrim($path, '/'), 2)[0];
        return in_array($prefix, $postTypes, true)
            || in_array($path, ['/sitemap.xml', '/robots.txt', '/feed.xml', '/shop', '/mcp',
                '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp', '/api/v2', '/commerce'], true)
            || preg_match('#^/(?:api/v2/|commerce/|media/|assets/|theme-assets/|product/|admin|forms/[a-z][a-z0-9-]{0,63}$)#D', $path) === 1;
    }

    public static function reservedPostPrefix(string $prefix): bool
    {
        return in_array($prefix, ['commerce', 'media', 'assets', 'theme-assets'], true);
    }

    private function renderPage(array $page, array $contact = [], int $status = 200): Response
    {
        $isHomepage = ($page['slug'] ?? '') === self::homepageSlug($this->config->site());
        $response = $this->theme->render($this->theme->pageLayout((string)($page['template'] ?? 'page')), $this->pageData($page, $contact) + [
            'canonicalPath' => $isHomepage ? '/' : $this->pages->publicPath($page),
            'isHomepage' => $isHomepage,
        ], $status);
        return $contact !== [] ? $response->withHeader('Cache-Control', 'private, no-store') : $response;
    }

    private function pageData(array $page, array $contact = []): array
    {
        $limit = max(1, min(12, (int)($page['latest_posts_limit'] ?? 3)));
        $integrations = $this->config->integrations();
        if (is_array($page['blocks'] ?? null) && $page['blocks'] !== []) {
            $page['body'] = (new PageBlockRenderer($this->config->paths(), $this->posts, $this->products(), $this->config->site()))->render($page['blocks']);
        }
        $showLatest = !empty($page['show_latest_posts']);
        $publishedPosts = $this->posts->allPublished(false);
        return [
            'page' => $page,
            'title' => (string)($page['title'] ?? ''),
            'postUrls' => $this->posts->publicPaths($publishedPosts),
            'latestPosts' => $showLatest ? $this->posts->withPublishedBodies(array_slice($publishedPosts, 0, $limit)) : [],
            'contact' => $contact + [
                'status' => '',
                'recaptcha_site_key' => (string)($integrations['recaptcha_site_key'] ?? ''),
                'recaptcha_version' => Recaptcha::version($integrations),
            ],
        ];
    }

    private function admin(Request $request): Response
    {
        $sessionSettings = is_array($this->config->security()['session'] ?? null) ? $this->config->security()['session'] : [];
        $session = new Session(
            (string)($this->config->security()['session_name'] ?? 'batoi_press_session'),
            $this->config->paths()->dataPath('sessions'),
            max(60, (int)($sessionSettings['idle_seconds'] ?? 1800)),
            max(300, (int)($sessionSettings['absolute_seconds'] ?? 43200))
        );
        $csrf = new Csrf($session);
        AdminLayout::setCsrf($csrf);
        AdminLayout::setSite($this->config->site());
        AdminLayout::setCommerce((new \Batoi\Press\Commerce\StoreSettings($this->config))->read()['enabled'] || is_dir($this->config->paths()->dataPath('commerce/orders')));
        AdminLayout::setUser([]);
        $files = new FileStore();
        $audit = new AuditLog($this->config->paths(), $files);
        $auth = new Auth($this->config->paths(), $session, $files);
        $rateLimiter = new RateLimiter($this->config->paths());
        $authController = new AuthController($this->config, $auth, $csrf, $rateLimiter, $audit);

        if ($request->path === '/admin/login') {
            return $authController->login($request);
        }

        if ($request->path === '/admin/login/mfa') {
            return $authController->mfa($request);
        }

        if ($request->path === '/admin/forgot-password') {
            return $authController->forgotPassword();
        }

        if ($request->path === '/admin/logout') {
            return $authController->logout($request);
        }

        $user = $auth->user();
        if ($user === null) {
            if ($request->method === 'GET' && $request->path === StudioPairing::REVIEW
                && array_keys($request->query) === ['request'] && StudioPairing::validId($request->query['request'])) {
                try {
                    StudioPairing::origin($this->config, $request);
                    $session->set('studio_login', ['id' => $request->query['request'], 'until' => time() + 600]);
                } catch (\Batoi\Press\Security\MachineAccessException $error) {
                    return Response::html('Invalid Studio origin.', $error->status());
                }
            }
            if ($request->method==='GET' && $request->path===\Batoi\Press\Application\PressConnect::PATH && isset($request->query['start'])) {
                try {
                    \Batoi\Press\Security\StudioPairing::origin($this->config,$request);
                    \Batoi\Press\Application\PressConnect::selection($request->query['start']);
                    $session->set('press_connect_login',['selection'=>$request->query['start'],'until'=>time()+600]);
                } catch (\Throwable) {
                    return Response::html('Start again in Press Studio.',400);
                }
            }
            return Response::redirect('/admin/login')->withHeader('Referrer-Policy', 'no-referrer');
        }
        $user['_commerce_active'] = (new \Batoi\Press\Commerce\StoreSettings($this->config))->read()['enabled'] || is_file($this->config->paths()->dataPath('commerce/state.json')) || is_dir($this->config->paths()->dataPath('commerce/orders'));
        $statusPoll = $request->method === 'GET' && $request->path === '/admin/connections' && $request->header('X-Press-Studio-Status') === '1';
        if (!$statusPoll && ($request->path !== '/admin/updates/upgrade-status' || $request->method !== 'GET')) {
            $audit->recordRequest($user, $request);
        }
        AdminLayout::setUser($user);

        if (!AdminAccess::canAccess($user, $request->path, $request->method)) {
            $audit->record((string)($user['username'] ?? 'admin'), 'admin.access_blocked', $request->method . ' ' . $request->path, (string)($_SERVER['REMOTE_ADDR'] ?? ''), 'blocked', [
                'role' => AdminAccess::role($user),
            ]);
            return $this->forbidden($request->path);
        }

        if (str_starts_with($request->path,'/admin/editor-recovery/')) return (new \Batoi\Press\Admin\EditorRecoveryController($this->config,$csrf,$audit,$user))->handle($request);

        if (in_array($request->path, ['/admin/social-publishing', '/admin/social-publishing/publish'], true)) {
            return (new \Batoi\Press\Admin\SocialPublishingController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->handle($request, $_FILES);
        }

        if ($request->path === '/admin/plugins') return (new \Batoi\Press\Admin\PluginController($this->config, $csrf, $audit, $user))->handle($request);
        if ($request->path === '/admin/forms') return (new \Batoi\Press\Admin\FormController($this->config, $csrf, $audit, $user))->handle($request);
        if ($request->path === '/admin/comments') {
            return (new CommentController(new CommentRepository($this->config->paths()), $this->posts, $csrf, $audit, (string)$user['username']))->handle($request);
        }
        if ($request->path === '/admin/collections') return (new \Batoi\Press\Admin\CollectionController($this->config, $csrf, $audit, $user))->handle($request, $_FILES);
        if (preg_match('#^/admin/extensions/([a-z][a-z0-9-]{0,63})/(index|[a-z][a-z0-9-]{0,63})$#D', $request->path, $extension)) {
            if (!in_array($request->method, ['GET','POST'], true)) return Response::html('Method not allowed.', 405)->withHeader('Allow','GET, POST');
            if ($request->method === 'POST' && !$csrf->validate($request->input('csrf_token'))) return Response::html('Invalid request token.',400);
            if (!(new RateLimiter($this->config->paths(),60,60))->consume('plugin-admin:' . $user['username'])) return Response::html('Too many extension requests.',429);
            try { return (new PluginManager($this->config->paths()))->boot()->adminPage($extension[1] . '/' . $extension[2], $request, $csrf); }
            catch (\Throwable) { $audit->record($user['username'],'plugin.page.failed',$extension[1],'','failed'); return Response::html('Extension page unavailable. Use Plugins to disable or recover it.',503); }
        }

        if ($request->path === '/admin') {
            return (new DashboardController($this->config, $this->pages, $this->posts, $csrf, $user))->index();
        }

        if ($request->path === '/admin/security/csp') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->policy($request);
        }
        if ($request->path === '/admin/security') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->index(theme: $request->input('theme'));
        }

        if ($request->path === '/admin/security/mfa/start' && $request->method === 'POST') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->start($request);
        }

        if ($request->path === '/admin/security/mfa/confirm' && $request->method === 'POST') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->confirm($request);
        }

        if ($request->path === '/admin/security/mfa/disable' && $request->method === 'POST') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->disable($request);
        }
        if ($request->path === '/admin/security/sessions/revoke' && $request->method === 'POST') {
            return (new SecurityController($this->config, $csrf, $session, $audit, $user))->revokeSession($request);
        }

        if ($request->path === '/admin/pages') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->index($request);
        }

        if ($request->path === '/admin/pages/new') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->edit();
        }

        if (str_starts_with($request->path, '/admin/pages/edit/')) {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->edit(rawurldecode(substr($request->path, 18)));
        }

        if ($request->path === '/admin/pages/save' && $request->method === 'POST') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->save($request);
        }
        if ($request->path === '/admin/pages/regions') {
            return (new PageRegionController(new PageRegions($this->config->paths()), $csrf, $audit, $user))->handle($request);
        }
        if ($request->path === '/admin/pages/preview' && $request->method === 'POST') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->preview($request, function (array $page): Response {
                return $this->theme->render($this->theme->pageLayout((string)$page['template']), $this->pageData($page), 200, [
                    'preview_banner' => '<div class="bp-notice" role="status">Page preview. Changes are private until saved and published.</div>',
                ]);
            });
        }
        if ($request->path === '/admin/pages/duplicate' && $request->method === 'POST') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->duplicate($request);
        }
        if ($request->path === '/admin/pages/trash' && $request->method === 'POST') {
            return (new PageController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->trash($request);
        }

        if ($request->path === '/admin/posts') {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->index($request);
        }

        if ($request->path === '/admin/posts/archive-layouts' && in_array($request->method, ['GET', 'POST'], true)) {
            return (new SettingsController($this->config, $files, $csrf, $audit, $user))->archiveLayouts($request, $this->posts);
        }

        if ($request->path === '/admin/posts/new') {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->edit();
        }

        if (str_starts_with($request->path, '/admin/posts/edit/')) {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->edit(rawurldecode(substr($request->path, 18)));
        }

        if ($request->path === '/admin/posts/save' && $request->method === 'POST') {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->save($request);
        }
        if ($request->path === '/admin/posts/duplicate' && $request->method === 'POST') {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->duplicate($request);
        }
        if ($request->path === '/admin/posts/trash' && $request->method === 'POST') {
            return (new PostController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->trash($request);
        }

        if ($request->path === '/admin/products') {
            return (new ProductController($this->config, $this->products(), $csrf, $audit, $user))->index($request);
        }

        if ($request->path === '/admin/themes/uif-kit') return (new \Batoi\Press\Admin\ThemeKitController($this->config, $csrf, $audit, $user))->handle($request);

        if ($request->path === '/admin/commerce' && $request->method === 'GET') return (new \Batoi\Press\Admin\CommerceController($this->config, $csrf, $audit, $user))->settings();
        if ($request->path === '/admin/commerce/save' && $request->method === 'POST') return (new \Batoi\Press\Admin\CommerceController($this->config, $csrf, $audit, $user))->save($request);
        if ($request->path === '/admin/orders' && $request->method === 'GET') return (new \Batoi\Press\Admin\CommerceController($this->config, $csrf, $audit, $user))->index($request);
        if (preg_match('#^/admin/orders/(ord_[a-f0-9]{32})(?:/(fulfil|reconcile))?$#D', $request->path, $orderMatch)) {
            $controller = new \Batoi\Press\Admin\CommerceController($this->config, $csrf, $audit, $user);
            if (isset($orderMatch[2]) && $request->method === 'POST') return $controller->action($request, $orderMatch[1], $orderMatch[2]);
            if (!isset($orderMatch[2]) && $request->method === 'GET') return $controller->detail($orderMatch[1]);
            return Response::html('Method not allowed.', 405);
        }
        if ($request->path === '/admin/products/new') {
            return (new ProductController($this->config, $this->products(), $csrf, $audit, $user))->edit();
        }
        if (str_starts_with($request->path, '/admin/products/edit/')) {
            return (new ProductController($this->config, $this->products(), $csrf, $audit, $user))->edit(rawurldecode(substr($request->path, 21)));
        }
        if ($request->path === '/admin/products/save' && $request->method === 'POST') {
            return (new ProductController($this->config, $this->products(), $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/media') {
            return (new MediaController($this->config, $csrf, $audit, $user))->index($request);
        }

        if ($request->path === '/admin/media/upload' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->upload($request);
        }
        if ($request->path === '/admin/media/picker' && $request->method === 'GET') return (new MediaController($this->config,$csrf,$audit,$user))->picker($request);

        if ($request->path === '/admin/media/edit' && $request->method === 'GET') {
            return (new MediaController($this->config, $csrf, $audit, $user))->edit($request);
        }

        if ($request->path === '/admin/media/update-text' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->updateText($request);
        }
        if ($request->path === '/admin/media/update-metadata' && $request->method === 'POST') return (new MediaController($this->config, $csrf, $audit, $user))->updateMetadata($request);

        if ($request->path === '/admin/media/replace' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->replace($request);
        }

        if ($request->path === '/admin/media/delete' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->delete($request);
        }

        if ($request->path === '/admin/media/libraries/upload' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->installLibrary($request);
        }

        if ($request->path === '/admin/media/libraries/toggle' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->toggleLibrary($request);
        }

        if ($request->path === '/admin/media/libraries/delete' && $request->method === 'POST') {
            return (new MediaController($this->config, $csrf, $audit, $user))->deleteLibrary($request);
        }

        if ($request->path === '/admin/menus') {
            return (new MenuController($this->config, $files, $csrf, $audit, $user))->edit();
        }

        if ($request->path === '/admin/menus/save' && $request->method === 'POST') {
            return (new MenuController($this->config, $files, $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/widgets') {
            return (new WidgetController($this->config, $files, $csrf, $audit, $user))->edit();
        }

        if ($request->path === '/admin/widgets/save' && $request->method === 'POST') {
            return (new WidgetController($this->config, $files, $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/settings') {
            return (new SettingsController($this->config, $files, $csrf, $audit, $user))->edit();
        }

        if ($request->path === '/admin/settings/date-preview' && $request->method === 'POST') {
            return (new SettingsController($this->config, $files, $csrf, $audit, $user))->datePreview($request);
        }

        if ($request->path === '/admin/settings/save' && $request->method === 'POST') {
            return (new SettingsController($this->config, $files, $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/import') {
            $body = AdminLayout::pageHeader('XML Import', 'Import Batoi Press site content without replacing existing slugs.', AdminLayout::buttonLink('Back to Settings', '/admin/settings', 'back', true));
            $body .= AdminLayout::section('Upload site content', '<form method="post" action="/admin/import/xml" enctype="multipart/form-data" class="bp-form">' . $csrf->field() . '<label>XML file <input type="file" name="site_xml" accept=".xml,application/xml,text/xml" required><span class="bp-field-help">Maximum 10 MiB. Root element: &lt;batoi-press&gt;.</span></label>' . AdminLayout::submitButton('Import XML', 'upload') . '</form>', 'Pages and posts with existing slugs are skipped.');
            $example = '<batoi-press><pages><page><title>About</title><slug>about</slug><status>draft</status><body><![CDATA[<p>About us</p>]]></body></page></pages><posts><post><title>First news</title><slug>first-news</slug><post_type>news</post_type><status>draft</status><body><![CDATA[<p>News content</p>]]></body></post></posts></batoi-press>';
            $body .= AdminLayout::section('Supported XML format', '<p>This importer accepts Batoi Press content XML, not a sitemap or WordPress export. Import a backup on a test site first. Media must be embedded as base64 in <code>media/file</code> with <code>name</code>, <code>encoding="base64"</code>, and an optional <code>source</code> URL matching content references. Remote media is never downloaded.</p><pre>' . htmlspecialchars($example, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>', 'Imports are additive, not transactional. A storage failure can leave earlier records imported. Back up before importing.');
            return Response::html(AdminLayout::render('XML Import', $body));
        }
        if ($request->path === '/admin/import/xml' && $request->method === 'POST') {
            return (new ImportController($this->config, $this->pages, $this->posts, $csrf, $audit, $user))->xml();
        }

        if ($request->path === '/admin/themes/delivery') {
            return (new \Batoi\Press\Admin\DeliveryController($this->config,$csrf,$user))->submit($request);
        }

        if ($request->path === '/admin/themes/customize') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->customize($request)
                ->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex');
        }

        if ($request->path === '/admin/themes') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->themes();
        }

        if ($request->path === '/admin/themes/activate' && $request->method === 'POST') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->activate($request);
        }

        if ($request->path === '/admin/themes/upload' && $request->method === 'POST') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->upload();
        }

        $deploymentAction = match ($request->path) {
            '/admin/themes/deployments/stage' => 'stage',
            '/admin/themes/deployments/activate' => 'activate',
            '/admin/themes/deployments/rollback' => 'rollback',
            default => null,
        };
        if ($deploymentAction !== null) {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->signedDeployment($request, $deploymentAction);
        }

        if ($request->path === '/admin/themes/duplicate' && $request->method === 'POST') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->duplicate($request);
        }

        if (str_starts_with($request->path, '/admin/themes/preview/')) {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->preview(rawurldecode(substr($request->path, 22)), $request->input('layout'));
        }

        if (in_array($request->path, ['/admin/health', '/admin/health/refresh'], true)) {
            $health = new \Batoi\Press\Admin\HealthController($this->config, $user);
            if ($request->path === '/admin/health' && $request->method === 'GET') return $health->index($request, $csrf);
            if ($request->path === '/admin/health/refresh' && $request->method === 'POST') return $health->refresh($request, $csrf);
            return Response::html('Method not allowed.', 405)->withHeader('Allow', $request->path === '/admin/health' ? 'GET' : 'POST');
        }

        if ($request->path === '/admin/theme-templates') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->index($request->input('theme'));
        }

        if (str_starts_with($request->path, '/admin/theme-templates/edit/')) {
            $controller = new ThemeTemplateController($this->config, $files, $csrf, $audit, $user);
            return $request->method === 'POST'
                ? $controller->save($request)
                : $controller->edit(rawurldecode(substr($request->path, 28)));
        }

        if ($request->path === '/admin/theme-templates/save') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/theme-templates/restore' && $request->method === 'POST') {
            return (new ThemeTemplateController($this->config, $files, $csrf, $audit, $user))->restore($request);
        }

        if ($request->path === '/admin/users') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->index();
        }

        if (in_array($request->path, [StudioPairing::REVIEW, StudioPairing::DECISION], true)) {
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))
                ->studio($request, $this->studioResolver)->withHeader('Referrer-Policy', 'no-referrer');
        }
        if ($request->path === '/admin/connections') {
            if ($statusPoll) {
                $state = (new AccessTokenRepository($this->config->paths(), $files))->studioStatus();
                return Response::json(['status' => $state['status']])->withHeader('Cache-Control', 'private, no-store');
            }
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))->index();
        }

        if ($request->path === '/admin/proposals' || str_starts_with($request->path, '/admin/proposals/')) {
            $mutations = new \Batoi\Press\Application\ContentMutationService($this->config, $this->pages, $this->posts, $audit, new \Batoi\Press\Application\IdempotencyStore($this->config->paths()));
            $controller = new \Batoi\Press\Admin\ProposalController($this->config, $mutations, $csrf, $user);
            if ($request->path === '/admin/proposals' && $request->method === 'GET') return $controller->index();
            if ($request->method === 'GET' && preg_match('#^/admin/proposals/(proposal_[a-f0-9]{32})/media-preview$#D', $request->path, $match)) return $controller->mediaPreview($match[1]);
            if (preg_match('#^/admin/proposals/(proposal_[a-f0-9]{32})(/review)?$#D', $request->path, $match)) {
                if ($request->method === 'GET' && empty($match[2])) return $controller->show($match[1]);
                if ($request->method === 'POST' && ($match[2] ?? '') === '/review') return $controller->review($match[1], $request);
            }
            return Response::html('<p>Proposal route not found.</p>', 404);
        }

        if ($request->path === '/admin/connections/issue' && $request->method === 'POST') {
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))->issue($request);
        }

        if ($request->path === '/admin/connections/revoke' && $request->method === 'POST') {
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))->revoke($request);
        }
        if ($request->path === '/admin/connections/rotate' && $request->method === 'POST') {
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))->rotate($request);
        }
        if (in_array($request->path, ['/admin/connections/oauth/link', '/admin/connections/oauth/revoke'], true) && $request->method === 'POST') {
            return (new ConnectionController($this->config, new AccessTokenRepository($this->config->paths(), $files), $csrf, $audit, $user))->oauthChange($request, str_ends_with($request->path, '/revoke'));
        }

        if ($request->path === '/admin/users/new') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->create();
        }

        if (str_starts_with($request->path, '/admin/users/edit/')) {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->edit(rawurldecode(substr($request->path, 18)));
        }

        if (str_starts_with($request->path, '/admin/users/reset/')) {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->reset(rawurldecode(substr($request->path, 19)));
        }

        if ($request->path === '/admin/users/save' && $request->method === 'POST') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->save($request);
        }

        if ($request->path === '/admin/users/update' && $request->method === 'POST') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->update($request);
        }

        if ($request->path === '/admin/users/reset-password' && $request->method === 'POST') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->resetPassword($request);
        }

        if ($request->path === '/admin/users/toggle' && $request->method === 'POST') {
            return (new UserController($this->config, $files, $csrf, $audit, $user))->toggle($request);
        }

        if ($request->path === '/admin/audit/export') {
            return (new AuditController($this->config, $csrf, $user))->export($request);
        }

        if ($request->path === '/admin/audit/cleanup' && $request->method === 'POST') {
            return (new AuditController($this->config, $csrf, $user))->cleanup($request);
        }

        if ($request->path === '/admin/audit') {
            return (new AuditController($this->config, $csrf, $user))->index($request);
        }

        if ($request->path === '/admin/cache') {
            return (new CacheController(new Cache($this->config->paths()), $csrf, $audit, $user))->index();
        }

        if ($request->path === '/admin/cache/clear' && $request->method === 'POST') {
            return (new CacheController(new Cache($this->config->paths()), $csrf, $audit, $user))->clear($request->input('csrf_token'));
        }

        if ($request->path === '/admin/export-static') {
            return (new ExportController(new StaticExporter($this->config->paths(), $this->pages, $this->posts, $this->config->site(), $this->products()), $csrf, $audit, $user))->index();
        }

        if (str_starts_with($request->path, '/admin/export-static/download/')) {
            $name = rawurldecode(substr($request->path, strlen('/admin/export-static/download/')));
            return (new ExportController(new StaticExporter($this->config->paths(), $this->pages, $this->posts, $this->config->site(), $this->products()), $csrf, $audit, $user))->download($name);
        }

        if ($request->path === '/admin/export-static/run' && $request->method === 'POST') {
            return (new ExportController(new StaticExporter($this->config->paths(), $this->pages, $this->posts, $this->config->site(), $this->products()), $csrf, $audit, $user))->run($request->input('csrf_token'));
        }

        if ($request->path === '/admin/aif') {
            return (new AifController($this->config, $csrf, $audit, $user))->index();
        }

        if ($request->path === '/admin/aif/assist' && $request->method === 'POST') {
            return (new AifController($this->config, $csrf, $audit, $user))->assist($request);
        }

        if ($request->path === '/admin/backups') {
            if (!in_array($request->method, ['GET', 'POST'], true)) {
                return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, POST');
            }
            return (new BackupController($this->config, $csrf, $audit, $user, $session))->handle($request);
        }

        if ($request->path === '/admin/updates') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->index();
        }

        if ($request->path === '/admin/updates/check' && $request->method === 'POST') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->check($request->input('csrf_token'));
        }

        if ($request->path === '/admin/updates/upgrade') {
            if (in_array($request->method, ['GET', 'HEAD'], true)) return Response::redirect('/admin/updates');
            if ($request->method !== 'POST') return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, HEAD, POST');
            $token = $request->post['csrf_token'] ?? '';
            $run = $request->post['progress_run'] ?? '';
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->upgrade(is_string($token) ? $token : '', is_string($run) ? $run : '');
        }

        if ($request->path === '/admin/updates/upgrade-status' && $request->method === 'GET') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->upgradeStatus($request->input('run'));
        }

        if ($request->path === '/admin/updates/backup' && $request->method === 'POST') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->backup($request->input('csrf_token'));
        }

        if ($request->path === '/admin/updates/stage' && $request->method === 'POST') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->stage(
                $request->input('csrf_token'),
                $_FILES,
                $request->input('sha256'),
                (int)$request->header('Content-Length')
            );
        }

        if ($request->path === '/admin/updates/apply' && $request->method === 'POST') {
            return (new UpdateController($this->config, $csrf, $audit, $user, $session))->apply($request->input('csrf_token'), $request->input('stage'));
        }

        if ($request->path === '/admin/updates/apply' && in_array($request->method, ['GET', 'HEAD'], true)) {
            // Older installers can leave the browser on the apply URL after replacing the runtime.
            return Response::redirect('/admin/updates');
        }

        if ($request->path === '/admin/updates/rollback' && $request->method === 'POST') {
            // Old forms must go through the new owner review and confirmation.
            return Response::redirect('/admin/backups', 303);
        }

        return $this->notFound();
    }

    private function forbidden(string $path): Response
    {
        $body = AdminLayout::pageHeader(
            'Access Restricted',
            'Your role does not include access to this admin area.',
            AdminLayout::buttonLink('Back to Dashboard', '/admin', 'back', true)
        );
        $body .= '<section class="bp-empty-state"><h2>Permission required</h2><p>Access to <code>' . htmlspecialchars($path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code> is limited by the current account role.</p></section>';
        return Response::html(AdminLayout::render('Access Restricted', $body), 403);
    }

    private function archiveWidget(string $postType): string
    {
        $title = (string)($this->config->site()['archive_widgets'][$postType] ?? '');
        if ($title === '') return '';
        return (new PageBlockRenderer($this->config->paths(), $this->posts, $this->products(), $this->config->site()))->render([['type'=>'widget', 'widget'=>$title]]);
    }

    private function sidebarWidgets(): array
    {
        $widgets = (new \Batoi\Press\Content\WidgetRepository($this->config->paths()))->load()['widgets'];
        return array_values(array_filter($widgets, static fn(array $widget): bool => ($widget['target'] ?? '') !== 'custom'));
    }

    private function products(): ProductRepository
    {
        return $this->productRepository ?? new ProductRepository($this->config->paths(), new FileStore(), new HtmlContent());
    }

    private function notFound(): Response
    {
        return $this->theme->render('404', ['title' => 'Page Not Found'], 404);
    }

    private function media(string $name, Request $request): Response
    {
        $asset = (new AssetManager($this->config->paths()))->find('media', $name);
        if ($asset === null) {
            return $this->notFound();
        }

        return AssetResponse::make($asset['path'], $request, $this->config->site());
    }

    private function asset(string $relative, Request $request): Response
    {
        $file = (new AssetManager($this->config->paths()))->resolveAsset($relative);
        if ($file === null) {
            return $this->notFound();
        }

        return AssetResponse::make($file, $request, $this->config->site());
    }

    private function themeAsset(string $target, Request $request): Response
    {
        $parts = explode('/', ltrim(str_replace('\\', '/', $target), '/'), 2);
        if (count($parts) !== 2) {
            return $this->notFound();
        }
        $manager = new ThemeManager($this->config->paths());
        $file = $manager->resolveAsset($parts[0], $parts[1]);
        return $file !== null ? AssetResponse::make($file, $request, $this->config->site(), true) : $this->notFound();
    }

    private function sitemap(): string
    {
        $site = $this->config->site();
        $baseUrl = SocialMetadata::siteBase((string)($site['base_url'] ?? ''));
        $urls = [];
        $homepage = Slug::normalize((string)($site['homepage'] ?? 'home'));
        $parents = null;
        foreach ($this->pages->allPublished(false) as $page) {
            $slug = (string)($page['slug'] ?? '');
            if ((string)($page['parent_slug'] ?? '') !== '') $parents ??= array_column($this->pages->metadata(), null, 'slug');
            $urls[] = $baseUrl . ($slug === $homepage ? '/' : $this->pages->pathFromCatalog($page, $parents ?? []));
        }
        $urls[] = $baseUrl . '/blog';
        foreach ($this->posts->publicPaths($this->posts->allPublished(false)) as $path) {
            $urls[] = $baseUrl . '/' . explode('/', ltrim($path, '/'), 2)[0];
            $urls[] = $baseUrl . $path;
        }
        $publishedProducts = $this->products()->published();
        if ($publishedProducts !== []) {
            $urls[] = $baseUrl . '/shop';
        }
        foreach ($publishedProducts as $product) {
            $urls[] = $baseUrl . '/product/' . rawurlencode((string)($product['slug'] ?? ''));
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($baseUrl === '' ? [] : array_unique($urls) as $url) {
            $xml .= '  <url><loc>' . htmlspecialchars($url, ENT_XML1) . '</loc></url>' . "\n";
        }
        return $xml . '</urlset>';
    }

    private function feed(): string
    {
        $site = $this->config->site();
        $baseUrl = rtrim((string)($site['base_url'] ?? ''), '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<rss version="2.0"><channel>';
        $xml .= '<title>' . htmlspecialchars((string)($site['name'] ?? 'Batoi Press'), ENT_XML1) . '</title>';
        $xml .= '<link>' . htmlspecialchars($baseUrl . '/blog', ENT_XML1) . '</link>';
        foreach ($this->posts->allPublished() as $post) {
            $xml .= '<item>';
            $xml .= '<title>' . htmlspecialchars((string)($post['title'] ?? ''), ENT_XML1) . '</title>';
            $xml .= '<link>' . htmlspecialchars($baseUrl . $this->posts->publicPath($post), ENT_XML1) . '</link>';
            $xml .= '<pubDate>' . date(DATE_RSS, strtotime((string)($post['published_at'] ?? 'now'))) . '</pubDate>';
            $xml .= '</item>';
        }
        return $xml . '</channel></rss>';
    }
}
