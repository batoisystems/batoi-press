<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Application\HealthReports;
use Batoi\Press\Application\{DeliveryConnector,ThemeDelivery};
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\ProductRepository;
use Batoi\Press\Security\SecurityHeaders;
use Batoi\Press\Security\{StudioPairing, StudioResolver};

final class App
{
    public function __construct(private readonly string $root, private readonly StudioResolver $studioResolver = new StudioResolver())
    {
    }

    public function handle(Request $request): Response
    {
        if ($request->path === '/csp-report') {
            return (new \Batoi\Press\Security\CspReports(Config::load($this->root)))->handle($request);
        }
        if ($request->path === DeliveryConnector::VERIFY || str_starts_with($request->path, DeliveryConnector::PREFIX)) {
            try {
                $response = (new DeliveryConnector(Config::load($this->root)))->accept($request);
            } catch (\Throwable $e) {
                $response = Response::json(['error'=>'Request rejected'], $e->getMessage()==='conflict' ? 409 : 403);
            }
            return $response->withHeader('Cache-Control','no-store');
        }
        // Keep readers and ordinary admin edits outside a multi-file activation.
        if ($request->path === '/admin/themes/delivery') return $this->dispatch($request);
        $paths = Config::pathsFor($this->root);
        $dir = $paths->dataPath('integrations/theme-delivery');
        if (!is_dir($dir)) return $this->published($request, $paths);
        $lock = @fopen($dir.'/site.lock', 'c+');
        try {
            if (!$lock || !flock($lock, LOCK_SH) || is_file($dir.'/pending.json')) {
                return Response::html('Website update in progress.',503)->withHeader('Retry-After','10');
            }
            return $this->published($request, $paths);
        } finally {
            if ($lock) fclose($lock);
        }
    }

    private function published(Request $request, Paths $paths): Response
    {
        $themes = new ThemeManager($paths);
        // Administrative writes acquire the exclusive publication lock at the change itself.
        if (preg_match('~^/(?:admin|api|mcp)(?:/|$)~', $request->path) && !\Batoi\Press\Security\CspPolicy::preview($request)) {
            if (is_file($paths->dataPath('locks/theme-publication.json'))) {
                try { $themes->recoverPublication(); }
                catch (\RuntimeException) {
                    return Response::html('Theme update needs recovery.', 503)
                        ->withHeader('Retry-After', '10')->withHeader('Cache-Control', 'no-store');
                }
            }
            return $this->dispatch($request);
        }
        // Load the selected theme under the lock, before cache lookup or rendering.
        return $themes->whilePublished(fn() => $this->dispatch($request));
    }

    private function dispatch(Request $request): Response
    {
        unset($GLOBALS['bp_plugin_context']);
        // Keep response middleware from the same code generation during an update request.
        class_exists(SecurityHeaders::class);
        class_exists(Response::class);
        $config = Config::load($this->root);
        if (str_starts_with($request->path, '/theme-preview/')) {
            try { $result = ThemeDelivery::preview($config, $request); }
            catch (\Throwable) { $result = Response::html('Preview unavailable.',404); }
            $result = SecurityHeaders::apply($result,$request,$config);
            return $result->withHeader('Cache-Control','private, no-store')->withHeader('X-Robots-Tag','noindex, nofollow');
        }
        $site = $config->site();
        $pairing = in_array($request->path, [StudioPairing::EXCHANGE, StudioPairing::CONFIRM], true);
        $redirect = $pairing ? null : PublicDelivery::canonicalHost($request, (string)($site['base_url'] ?? ''));
        if ($redirect !== null) return SecurityHeaders::apply($redirect, $request, $config)->withHeader('X-Request-ID', $request->requestId);
        $healthReport = $pairing || HealthReports::isRoute($request->path);
        $backupRequest = $request->path === '/api/v2/backups' || str_starts_with($request->path, '/api/v2/backups/');
        if (!$healthReport && !$backupRequest && !str_starts_with($request->path, '/api/v2/csp/') && !str_starts_with($request->path, '/admin')) {
            try { $GLOBALS['bp_plugin_context'] = (new PluginManager($config->paths()))->boot(); }
            catch (\RuntimeException) { return SecurityHeaders::apply(Response::html('An optional extension is unavailable. Please try again later.', 503), $request, $config); }
        }
        $maintenance = new MaintenanceMode($config->paths());
        if (!$healthReport && $maintenance->active() && !str_starts_with($request->path, '/admin')) {
            return SecurityHeaders::apply($maintenance->response(), $request, $config);
        }

        $files = new FileStore();
        $html = new HtmlContent($config->paths(), $site);
        $theme = new Theme($config->paths(), $site, PHP_SAPI !== 'cli' && $request->method === 'GET'
            && PublicDelivery::isPublicRead($request));
        $pages = new PageRepository($config->paths(), $files, $html);
        $posts = new PostRepository($config->paths(), $files, $html, PublicDelivery::isPublicRead($request));
        $products = new ProductRepository($config->paths(), $files, $html);

        $manualMaintenance = !$healthReport && !empty($site['maintenance_enabled']) && !str_starts_with($request->path, '/admin');
        $assetRequest = $request->path === '/favicon.ico' || preg_match('#^/(?:assets|theme-assets|media)/#', $request->path) === 1;
        $adminPreview = false;
        if ($manualMaintenance && !$assetRequest) {
            $settings = (array)($config->security()['session'] ?? []);
            $sessionName = (string)($config->security()['session_name'] ?? 'batoi_press_session');
            // Do not create sessions for anonymous visitors or trust cookie presence as authentication.
            if (isset($_COOKIE[$sessionName])) {
                $session = new \Batoi\Press\Security\Session($sessionName, $config->paths()->dataPath('sessions'), max(60, (int)($settings['idle_seconds'] ?? 1800)), max(300, (int)($settings['absolute_seconds'] ?? 43200)));
                $user = (new \Batoi\Press\Security\Auth($config->paths(), $session, $files))->user();
                $adminPreview = in_array($user['role'] ?? '', ['owner', 'admin'], true);
            }
            if (!$adminPreview) {
                $page = $pages->findBySlug((string)($site['maintenance_page'] ?? ''));
                if ($page !== null && is_array($page['blocks'] ?? null) && $page['blocks'] !== []) $page['body'] = (new PageBlockRenderer($config->paths(), $posts, $products, $site))->render($page['blocks']);
                $response = $page !== null && ($page['status'] ?? '') !== 'trashed'
                    ? $theme->render('page', ['page'=>$page, 'title'=>(string)$page['title']], 503)
                    : $maintenance->response();
                $response = $response->withHeader('Retry-After', '120')->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
                return SecurityHeaders::apply($response, $request, $config)->withHeader('X-Request-ID', $request->requestId);
            }
        }

        $cache = $healthReport || $manualMaintenance || $assetRequest ? null : PublicPageCache::begin($config, $request);
        $response = $cache?->read();
        if ($response === null) {
            $response = (new Router($theme, $pages, $posts, $config, $products, $this->studioResolver, $cache))->dispatch($request);
        } else {
            \Batoi\Press\Application\HealthSamples::observe($config, $request, $response);
        }
        if ($adminPreview) $response = $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex, nofollow');
        if (str_starts_with($request->path, '/admin')) $response = $response->withHeader('Cache-Control', 'private, no-store');
        $response = SecurityHeaders::apply($response, $request, $config)->withHeader('X-Request-ID', (string)($response->headers()['X-Request-ID'] ?? $request->requestId));
        return $pairing ? $response : PublicDelivery::compress($request, $response, $site);
    }
}
