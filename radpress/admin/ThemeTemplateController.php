<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\ThemeDelivery;
use Batoi\Press\Application\ThemeDeployment;
use Batoi\Press\Application\ThemeStarter;
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\WidgetRepository;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\BrandAssetManager;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\DeliveryPackage;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Core\PageRegions;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Core\Theme;
use Batoi\Press\Core\ThemeCompatibilityInspector;
use Batoi\Press\Core\ThemeManager;
use Batoi\Press\Core\ThemeInstaller;
use Batoi\Press\Core\ThemePartial;
use Batoi\Press\Security\CspManager;
use Batoi\Press\Security\Csrf;
use Batoi\Press\Security\UploadGuard;
use RuntimeException;

final class ThemeTemplateController
{
    private const EDITABLE_FILES = [
        'email' => ['label' => 'Email Template', 'file' => ThemePartial::FILES['email'], 'type' => 'php', 'description' => 'Branded contact email for this theme. Escape visitor fields; delivery settings remain in Settings.'],
        'block-posts' => ['label' => 'Blog Posts Block', 'file' => ThemePartial::FILES['block-posts'], 'type' => 'php', 'description' => 'Presentation of published, filtered blog posts in page blocks.'],
        'block-gallery' => ['label' => 'Image Gallery Block', 'file' => ThemePartial::FILES['block-gallery'], 'type' => 'php', 'description' => 'Presentation of sanitized gallery content in page blocks.'],
        'block-products' => ['label' => 'Products Block', 'file' => ThemePartial::FILES['block-products'], 'type' => 'php', 'description' => 'Presentation of published, filtered products in page blocks.'],
        'block-widget' => ['label' => 'Widgets Block', 'file' => ThemePartial::FILES['block-widget'], 'type' => 'php', 'description' => 'Presentation of the selected widget in page blocks.'],
        'header' => ['label' => 'Public Header', 'file' => 'partials/header.php', 'type' => 'php', 'description' => 'Public header, brand link, and main navigation markup.'],
        'footer' => ['label' => 'Public Footer', 'file' => 'partials/footer.php', 'type' => 'php', 'description' => 'Public footer and shared closing page content.'],
        'base' => ['label' => 'Base Layout', 'file' => 'layouts/base.php', 'type' => 'php', 'description' => 'Document shell, asset loading, and wrapper around page content.'],
        'page' => ['label' => 'Page Layout', 'file' => 'layouts/page.php', 'type' => 'php', 'description' => 'Rendering structure for static pages.'],
        'post' => ['label' => 'Post Layout', 'file' => 'layouts/post.php', 'type' => 'php', 'description' => 'Rendering structure for blog posts.'],
        'blog' => ['label' => 'Blog Layout', 'file' => 'layouts/blog.php', 'type' => 'php', 'description' => 'Rendering structure for the blog index.'],
        'archive' => ['label' => 'Archive Layout', 'file' => 'layouts/archive.php', 'type' => 'php', 'description' => 'Rendering structure for archive listings.'],
        'contact' => ['label' => 'Contact Layout', 'file' => 'layouts/contact.php', 'type' => 'php', 'description' => 'Contact-page rendering and server-side form handling for themes that declare this layout.'],
        'not-found' => ['label' => '404 Layout', 'file' => 'layouts/404.php', 'type' => 'php', 'description' => 'Rendering structure for missing pages.'],
        'manifest' => ['label' => 'Theme Manifest', 'file' => 'theme.json', 'type' => 'json', 'description' => 'Theme metadata, version, author, and declared support.'],
        'theme-css' => ['label' => 'Theme CSS', 'file' => 'assets/css/theme.css', 'type' => 'css', 'description' => 'Theme-owned public styles and responsive presentation rules.'],
        'theme-js' => ['label' => 'Theme JavaScript', 'file' => 'assets/js/theme.js', 'type' => 'js', 'description' => 'Theme-owned public interactions and progressive enhancement.'],
    ];

    private array $collectionTemplates = [];

    public function __construct(
        private readonly Config $config,
        private readonly FileStore $files,
        private readonly Csrf $csrf,
        private readonly AuditLog $audit,
        private readonly array $user
    ) {
    }

    private function managedTheme(string $slug): bool
    {
        return isset(DeliveryPackage::EXCHANGE_THEMES[$slug]) || str_starts_with($slug, ThemeInstaller::DEPLOYMENT_PREFIX);
    }

    private function canReactivate(string $slug): bool
    {
        if (($this->user['role'] ?? '') !== 'owner' || $slug === $this->activeTheme()
            || !is_dir($this->config->paths()->dataPath('integrations/theme-delivery'))) return false;
        try {
            return (new ThemeDelivery($this->config, []))->canReactivate($slug, (string)($this->user['username'] ?? ''));
        } catch (\Throwable) {
            return false;
        }
    }

    public function themes(): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        $active = $this->activeTheme();
        $canDeploy = ($this->user['role'] ?? '') === 'owner';
        $notice = $this->csrf->session()->pull('theme_deployment_notice');
        $actions = AdminLayout::buttonLink('Customize active theme', '/admin/themes/customize?theme=' . rawurlencode($active), 'paintbrush');
        $actions .= AdminLayout::buttonLink('Upload theme', '#theme-upload', 'upload', true);
        if ($canDeploy) $actions .= AdminLayout::buttonLink('Create UIF theme', '/admin/themes/uif-kit', 'plus', true);
        if (isset($notice['starter'])) $actions .= AdminLayout::buttonLink('Manage collections', '/admin/collections', 'database', true);
        $body = AdminLayout::pageHeader('Themes', 'Preview a design, customize its layout or switch themes.', $actions);
        if (is_array($notice)) {
            $body .= '<div class="bp-notice" role="status">' . $this->e($notice['message']);
            if (isset($notice['staged'])) {
                $body .= ' ' . AdminLayout::buttonLink('Preview staged theme', '/admin/themes/preview/' . rawurlencode($notice['staged']) . '?layout=home', 'eye', true);
            }
            $body .= '</div>';
        }

        $cards = '<div class="bp-admin-action-grid bp-theme-grid">';
        $themes = $this->themesList();
        usort($themes, static fn(array $a, array $b): int => ($b['slug'] === $active) <=> ($a['slug'] === $active));
        foreach ($themes as $theme) {
            $slug = (string)$theme['slug'];
            $isActive = $slug === $active;
            $managed = $this->managedTheme($slug);
            $cards .= '<section class="bp-admin-action-card' . ($isActive ? ' is-active-theme' : '') . '"' . ($isActive ? ' aria-label="Active theme"' : '') . '>';
            $cards .= '<em>' . AdminLayout::icon($isActive ? 'check' : 'code') . '</em>';
            $cards .= '<strong>' . $this->e((string)$theme['name']) . '</strong>';
            $cards .= '<span>Version ' . $this->e((string)$theme['version']) . ' by ' . $this->e((string)$theme['author']) . '</span>';
            $cards .= '<small>' . ($isActive ? 'Active theme' : 'Installed theme') . ' · ' . (int)$theme['asset_count'] . ' assets · ' . ((bool)$theme['valid'] ? 'Valid' : 'Needs attention') . '</small>';
            if (!(bool)$theme['valid']) {
                $cards .= '<span class="bp-error">' . $this->e(implode(' ', (array)$theme['errors'])) . '</span>';
            } elseif ($canDeploy && !$managed && $theme['starter']) {
                try {
                    $review = (new ThemeStarter($this->config, $this->files))->review($slug);
                    if ($review['installed']) {
                        $cards .= '<small>Sample site installed</small>';
                    } else {
                        $body .= $this->starterReview($theme, $review);
                    }
                } catch (RuntimeException $error) {
                    $cards .= '<span class="bp-error">Sample site unavailable. ' . $this->e($error->getMessage()) . '</span>';
                }
            }
            $cards .= '<div class="bp-uif-toolbar">';
            if ($theme['valid']) {
                $cards .= AdminLayout::buttonLink('Customize', '/admin/themes/customize?theme=' . rawurlencode($slug), 'paintbrush', true);
                if ($canDeploy) $cards .= $this->securityLink($slug);
            }
            if ($managed && !is_file($this->config->paths()->themePath($slug.'/'.ThemeInstaller::RECEIPT))) {
                if ($theme['valid'] && $this->canReactivate($slug)) {
                    $cards .= $this->activateForm($slug, false, true);
                } else {
                    $cards .= '<span>Managed in Theme delivery</span>';
                }
                $cards .= '</div></section>';
                continue;
            }
            if ($managed) {
                $cards .= '<span>Signed deployment · ' . $this->e($slug) . '</span>' . AdminLayout::buttonLink('Template drafts', '/admin/theme-templates?theme=' . rawurlencode($slug), 'code', true) . AdminLayout::buttonLink('Preview', '/admin/themes/preview/' . rawurlencode($slug) . '?layout=home', 'eye', true);
                if ($canDeploy) {
                    $cards .= $this->signedThemeAction($slug, $active, $isActive);
                }
                $cards .= '</div></section>';
                continue;
            }
            $cards .= AdminLayout::buttonLink('Edit', '/admin/theme-templates?theme=' . rawurlencode($slug), 'code', true);
            $cards .= AdminLayout::buttonLink('Preview', '/admin/themes/preview/' . rawurlencode($slug) . '?layout=home', 'eye', true);
            $cards .= '<details class="bp-theme-duplicate"><summary>Duplicate theme</summary><form method="post" action="/admin/themes/duplicate" class="bp-inline-form bp-theme-copy-form">' . $this->csrf->field() . '<input type="hidden" name="theme" value="' . $this->e($slug) . '"><input type="text" name="name" aria-label="Duplicated theme name" placeholder="Copy name" required>' . AdminLayout::submitButton('Duplicate', 'copy') . '</form></details>';
            if (!$isActive && (bool)$theme['valid']) {
                $cards .= $this->activateForm($slug, $theme['starter']);
            }
            $cards .= '</div></section>';
        }
        $cards .= '</div>';

        $upload = '<form method="post" action="/admin/themes/upload" enctype="multipart/form-data" class="bp-form bp-compact-form">';
        $upload .= $this->csrf->field();
        $upload .= '<label>Theme ZIP <input type="file" name="theme_zip" accept=".zip" required><span class="bp-field-help">Press inspects the archive first. Compatible packages require <code>theme.json</code> and all required layouts; incompatible source is not installed or executed.</span></label>';
        $upload .= AdminLayout::submitButton('Inspect and Upload', 'upload') . '</form>';

        $body .= AdminLayout::section('Installed themes', $cards, 'The active theme appears first. Preview an installed theme before activation.');
        if ($canDeploy) $body .= (new DeliveryController($this->config,$this->csrf,$this->user))->panel();
        $body .= '<details class="bp-admin-section bp-list-guidance"><summary>Theme operations and package checks</summary>' . $this->themeOperations() . '</details>';
        $body .= '<div id="theme-upload" tabindex="-1">';
        if ($canDeploy) {
            $form = '<form method="post" action="/admin/themes/deployments/stage" enctype="multipart/form-data" class="bp-form bp-compact-form">' . $this->csrf->field();
            $form .= '<label for="signed-theme-zip">Signed theme ZIP <input id="signed-theme-zip" type="file" name="theme_zip" accept=".zip,application/zip" required><span class="bp-field-help">Maximum 10 MiB.</span></label>';
            $form .= '<label for="signed-theme-signature">Theme signature JSON <input id="signed-theme-signature" type="file" name="theme_signature" accept=".json,application/json" required><span class="bp-field-help">Use the detached signature for this ZIP. Maximum 64 KiB.</span></label>';
            $form .= AdminLayout::submitButton('Stage signed theme', 'upload') . '</form>';
            $body .= AdminLayout::section('Signed theme deployment', $form, 'Upload the package and signature from your trusted signer. Press verifies both files and stages the theme for preview.');
        }
        $body .= AdminLayout::section('Inspect or upload theme', $upload, 'Upload a theme or starter ZIP here. If it includes sample content, the site owner can review and publish it after upload. Use Batoi Platform Build for packages that need conversion.');
        $body .= '</div>';

        return Response::html($this->layout('Themes', $body));
    }

    private function starterReview(array $theme, array $review): string
    {
        $summary = sprintf(
            'Press will publish %d pages, %d posts and %d records in %d collections. It will add %d media files and a navigation menu, activate this theme and set “%s” as the homepage. Press keeps your existing content.',
            $review['pages'], $review['posts'], $review['records'], $review['collections'], $review['media'], $review['homepage']
        );
        $form = '<form method="post" action="/admin/themes/activate" class="bp-form bp-compact-form">'
            . $this->csrf->field() . '<input type="hidden" name="theme" value="' . $this->e($theme['slug']) . '">'
            . '<input type="hidden" name="install_starter" value="1">'
            . '<input type="hidden" name="revision" value="' . $this->e($review['revision']) . '">';
        if (($this->config->integrations()['google_maps_embed'] ?? false) === true) {
            $form .= '<span class="bp-field-help">Google Maps embeds are already enabled.</span>';
        } else {
            $form .= '<label class="bp-check-option"><input type="checkbox" name="enable_maps" value="1">'
                . '<span>Enable Google Maps embeds<small>Visitors will load embedded maps from Google. You can change this later in Settings.</small></span></label>';
        }
        $form .= '<div class="bp-uif-toolbar">' . AdminLayout::submitButton('Install sample site', 'check') . '</div></form>';
        return AdminLayout::section($theme['name'] . ' ' . $theme['version'] . ' sample site', $form, $summary);
    }

    private function signedThemeAction(string $slug, string $active, bool $isActive): string
    {
        $action = $isActive ? 'rollback' : 'activate';
        $label = $isActive ? 'Roll back theme' : 'Activate signed theme';
        $confirm = $isActive ? 'Restore the previous theme on the public site?' : 'Activate this signed theme on the public site?';
        return '<form method="post" action="/admin/themes/deployments/' . $action . '" class="bp-inline-form" data-confirm="' . $this->e($confirm) . '">'
            . $this->csrf->field() . '<input type="hidden" name="theme" value="' . $this->e($slug) . '">'
            . '<input type="hidden" name="expected_active" value="' . $this->e($active) . '">'
            . AdminLayout::submitButton($label, $isActive ? 'refresh' : 'check') . '</form>';
    }

    public function signedDeployment(Request $request, string $action): Response
    {
        if (($this->user['role'] ?? '') !== 'owner') return $this->deploymentError('Only the site owner can deploy signed themes.', 403);
        if ($request->method !== 'POST') return $this->deploymentError('Submit this action from Themes.', 405)->withHeader('Allow', 'POST');
        $token = $request->post['csrf_token'] ?? null;
        if (!is_string($token) || !$this->csrf->validate($token)) return $this->deploymentError('Security token expired. Return to Themes and retry.', 400);

        $deployment = new ThemeDeployment($this->config, $this->files);
        try {
            if ($action === 'stage') {
                $zip = $this->deploymentUpload('theme_zip', 'zip', ThemeDeployment::MAX_ARCHIVE, 'signed theme ZIP');
                $signature = $this->deploymentUpload('theme_signature', 'json', ThemeDeployment::MAX_SIGNATURE, 'theme signature JSON');
                $theme = $deployment->stage($zip, $signature);
                $details = ['staged' => $theme];
                $message = 'Signed theme staged. Preview it before activation.';
            } else {
                $theme = is_string($request->post['theme'] ?? null) ? $request->post['theme'] : '';
                $expected = is_string($request->post['expected_active'] ?? null) ? $request->post['expected_active'] : '';
                $details = match ($action) {
                    'activate' => $deployment->activate($theme, $expected),
                    'rollback' => $deployment->rollback($theme),
                    default => throw new RuntimeException('Unknown theme deployment action.'),
                };
                $message = ($action === 'rollback' ? 'Theme restored: ' : 'Active theme: ') . $details['active'];
            }
        } catch (\JsonException) {
            return $this->deploymentError('The theme signature or verification record contains invalid JSON.', 422);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 409 && $action === 'activate') return $this->themeChangeError($theme, $error);
            return $this->deploymentError($error->getMessage(), $action === 'stage' ? 422 : 409);
        }

        try {
            $this->audit->record((string)($this->user['username'] ?? 'owner'), 'theme.deployment.' . $action, $theme, (string)($request->server['REMOTE_ADDR'] ?? ''), details: $details);
        } catch (RuntimeException) {
            $message .= ' Press could not write the audit entry.';
        }
        $this->csrf->session()->set('theme_deployment_notice', ['message' => $message] + $details);
        return Response::redirect('/admin/themes');
    }

    private function deploymentUpload(string $field, string $extension, int $limit, string $label): string
    {
        $file = $_FILES[$field] ?? [];
        $path = $file['tmp_name'] ?? null;
        $name = $file['name'] ?? null;
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            throw new RuntimeException('Choose a ' . $label . ' within the hosting upload limit.');
        }
        $bytes = filesize($path);
        if (!is_string($name) || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $extension || $bytes === false || $bytes < 1 || $bytes > $limit) {
            throw new RuntimeException('Check the file type and size of the ' . $label . '.');
        }
        return $path;
    }

    private function deploymentError(string $message, int $status): Response
    {
        return Response::html($this->layout('Signed theme deployment', '<p class="bp-error" role="alert">' . $this->e($message) . '</p>'
            . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true)), $status);
    }

    private function activateForm(string $slug, bool $starter, bool $delivered = false): string
    {
        $demo = $delivered ? '<label class="bp-check-option"><input type="checkbox" name="import_demo" value="yes">'
            . '<span>Import demo content and complete design<small>Review changes before activation</small></span></label>' : '';
        return '<form method="post" action="/admin/themes/activate" class="bp-inline-form" data-confirm="Switch the public site to ' . $this->e($this->themeName($slug)) . '?">'
            . $this->csrf->field() . '<input type="hidden" name="theme" value="' . $this->e($slug) . '">' . $demo
            . AdminLayout::submitButton($starter ? 'Activate theme only' : 'Activate', 'check') . '</form>';
    }

    public function activate(Request $request): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Security token expired.</p>'), 400);
        }

        $theme = $this->sanitizeSlug($request->input('theme'));
        if ($this->managedTheme($theme) && (array_key_exists('install_starter', $request->post) || !$this->canReactivate($theme))) {
            return $this->deploymentManaged();
        }
        if ($theme === '' || !$this->themeExists($theme)) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Theme not found.</p><p>' . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true) . '</p>'), 404);
        }
        $validation = (new ThemeManager($this->config->paths(), $this->files))->validate($theme);
        if (!($validation['ok'] ?? false)) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Theme cannot be activated: ' . $this->e(implode(' ', (array)$validation['errors'])) . '</p><p>' . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true) . '</p>'), 400);
        }
        if ($request->input('import_demo') === 'yes') {
            // Keep the live theme unchanged until the separate delivery review is approved.
            if (!$this->managedTheme($theme)) return Response::html('Demo unavailable.', 409);
            return Response::redirect('/admin/themes/customize?theme=' . rawurlencode($theme) . '&demo=1', 303);
        }
        if (array_key_exists('install_starter', $request->post)) {
            return $this->installStarter($request, $theme);
        }

        $manager = new ThemeManager($this->config->paths(), $this->files);
        try {
            $manager->change(function () use ($manager, $theme): void {
                $store = new \Batoi\Press\Content\WebsiteDocumentStore($this->config->paths(), $this->files);
                $site = $store->read('site');
                $revision = \Batoi\Press\Application\ContentRevision::for($site);
                if ($this->managedTheme($theme) && !$this->canReactivate($theme)) throw new RuntimeException('Delivery changed.');
                if (!$manager->validate($theme)['ok']) throw new RuntimeException('Theme changed.');
                $manager->requirePolicy($theme);
                BrandAssetManager::selectTheme($site, $theme);
                $store->commit('site', $site, $revision);
                (new CspManager($this->config->paths()))->invalidate();
            });
        }
        catch (\Batoi\Press\Content\MenuConflictException $exception) { return Response::html($this->layout('Themes', '<p class="bp-error">Settings changed during activation. Reload and try again.</p>'), 409); }
        catch (RuntimeException $exception) {
            return $this->themeChangeError($theme, $exception);
        }
        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.activated', $theme, (string)($_SERVER['REMOTE_ADDR'] ?? ''));

        return Response::redirect('/admin/themes');
    }

    private function securityLink(string $slug): string
    {
        return AdminLayout::buttonLink('Review permissions', '/admin/security?theme=' . rawurlencode($slug) . '#csp', 'shield', true);
    }

    private function themeChangeError(string $theme, RuntimeException $error): Response
    {
        $message = $error->getCode() === 409 ? $error->getMessage() : 'Press could not confirm this change. Check the theme files and permissions before trying again.';
        $body = '<p class="bp-error">' . $this->e($message) . '</p>';
        if (($this->user['role'] ?? '') === 'owner') $body .= $this->securityLink($theme) . ' ';
        return Response::html($this->layout('Themes', $body . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true)), 409);
    }

    private function installStarter(Request $request, string $theme): Response
    {
        if (($this->user['role'] ?? '') !== 'owner') {
            return Response::html(AdminLayout::message('Themes', 'Only the site owner can install a sample site.', true), 403);
        }
        $revision = $request->post['revision'] ?? null;
        if ($request->method !== 'POST' || $request->post['install_starter'] !== '1' || !is_string($revision) || $revision === '') {
            return Response::html(AdminLayout::message('Themes', 'Return to Themes and review the sample site before installing it.', true), 400);
        }
        $actor = (string)($this->user['username'] ?? 'owner');
        $enableMaps = ($request->post['enable_maps'] ?? '') === '1';
        try {
            $details = (new ThemeStarter($this->config, $this->files))->install($theme, $actor, $enableMaps, $revision);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 409) return $this->themeChangeError($theme, $error);
            return Response::html($this->layout('Themes', '<p class="bp-error" role="alert">' . $this->e($error->getMessage()) . '</p>'
                . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true)), 409);
        }
        $message = $this->themeName($theme) . ' sample site installed.';
        try {
            $this->audit->record($actor, 'theme.starter.installed', $theme, (string)($request->server['REMOTE_ADDR'] ?? ''), details: $details);
        } catch (RuntimeException) {
            $message .= ' Press could not write the audit entry.';
        }
        $this->csrf->session()->set('theme_deployment_notice', ['message' => $message, 'starter' => $theme]);
        return Response::redirect('/admin/themes');
    }

    public function upload(): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        if (!$this->csrf->validate((string)($_POST['csrf_token'] ?? ''))) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Security token expired.</p>'), 400);
        }

        $file = $_FILES['theme_zip'] ?? [];
        $guard = new UploadGuard(['zip'], 10 * 1024 * 1024);
        $error = $guard->validate($file);
        if ($error !== null) {
            return Response::html($this->layout('Themes', '<p class="bp-error">' . $this->e($error) . '</p><p>' . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true) . '</p>'), 400);
        }

        try {
            $report = (new ThemeCompatibilityInspector())->inspect((string)$file['tmp_name'], (string)$file['name']);
            if (!($report['installable'] ?? false)) {
                $classification = (string)($report['classification'] ?? 'unsafe');
                $sourceType = (string)($report['source_type'] ?? 'unknown');
                $this->audit->record(
                    (string)($this->user['username'] ?? 'admin'),
                    'theme.compatibility_reviewed',
                    $classification . ':' . $sourceType . ':' . substr((string)($report['archive_sha256'] ?? ''), 0, 16),
                    (string)($_SERVER['REMOTE_ADDR'] ?? '')
                );
                return Response::html($this->layout('Theme Compatibility', $this->compatibilityReport($report)), 422);
            }
            $slug = (new ThemeInstaller($this->config->paths(), $this->files))->install((string)$file['tmp_name'], (string)$file['name']);
        } catch (RuntimeException $exception) {
            if ($exception->getCode() === 409) return $this->themeChangeError($this->activeTheme(), $exception);
            return Response::html($this->layout('Themes', '<p class="bp-error">' . $this->e($exception->getMessage()) . '</p><p>' . AdminLayout::buttonLink('Back to themes', '/admin/themes', 'back', true) . '</p>'), 400);
        }

        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.uploaded', $slug, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return Response::redirect('/admin/themes');
    }

    public function duplicate(Request $request): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }
        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Security token expired.</p>'), 400);
        }
        $sourceSlug = $this->sanitizeSlug($request->input('theme'));
        $name = trim($request->input('name'));
        $slug = $this->sanitizeSlug($name);
        if ($this->managedTheme($slug) || $this->managedTheme($sourceSlug)) return $this->deploymentManaged();
        if ($sourceSlug === '' || !$this->themeExists($sourceSlug) || $slug === '' || is_dir($this->config->paths()->themePath($slug))) {
            return Response::html($this->layout('Themes', '<p class="bp-error">Choose a unique name for the duplicated theme.</p>'), 400);
        }
        $target = $this->config->paths()->themePath($slug);
        $manager = new ThemeManager($this->config->paths(), $this->files);
        try {
            $manager->change(function () use ($manager, $sourceSlug, $slug, $target, $name): void {
                if (file_exists($target) || is_link($target) || $this->activeTheme() === $slug) throw new RuntimeException('Theme exists.');
                $source = $this->config->paths()->themePath($sourceSlug);
                $manifest = $this->files->readJson($source . '/theme.json');
                $manifest['name'] = $name;
                $manifest['slug'] = $slug;
                unset($manifest['starter']); // A duplicate never inherits starter content or security approvals.
                $manager->requirePolicy($slug, $source, ['theme.json' => json_encode($manifest, JSON_THROW_ON_ERROR)], true);
                (new ThemeInstaller($this->config->paths(), $this->files))->copyDirectory($source, $target);
                $this->files->writeJson($target . '/theme.json', $manifest);
            });
        } catch (RuntimeException $error) {
            return $this->themeChangeError($slug, $error);
        }
        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.duplicated', $sourceSlug . ':' . $slug, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return Response::redirect('/admin/themes');
    }

    public function customize(Request $request): Response
    {
        if (!in_array($this->user['role'] ?? '', ['owner', 'admin'], true)) return Response::html('Access denied.', 403);
        $slug = $request->input('theme');
        $paths = $this->config->paths();
        $manager = new ThemeManager($paths);
        if (!$this->validExplicitTheme($slug) || !$manager->validate($slug)['ok']) return Response::html('Theme unavailable.', 404);
        $regions = new PageRegions($paths, $this->config->site());
        $url = '/admin/themes/customize?theme=' . rawurlencode($slug);
        if ($request->method === 'POST') {
            if (!$this->csrf->validate($request->input('csrf_token'))) return Response::html('Invalid request token.', 400);
            $action = $request->input('action');
            try {
                if ($action === 'preview') return $this->preview($slug, 'home', $regions->selections($request->post));
                $input = ['action' => $action, 'version' => $request->input('version')] + $request->post;
                $regions->saveLayout($slug, $input, $request->input('revision'), $this->user['username']);
                (new CspManager($paths))->invalidate();
            } catch (RuntimeException $error) {
                return Response::html($this->layout('Customize', '<p class="bp-error">Check the selected regions and reload the latest settings.</p>'
                    . AdminLayout::buttonLink('Reload settings', $url, 'back')), 409);
            }
            $this->audit->record($this->user['username'], 'theme.layout.' . $action, $slug);
            return Response::redirect($url . '&saved=1', 303);
        }
        if ($request->method !== 'GET') return Response::html('Method not allowed.', 405);

        $layout = $regions->themeLayout($slug);
        $library = $regions->library();
        $body = AdminLayout::pageHeader('Customize ' . $this->themeName($slug),
            $slug === $this->activeTheme() ? 'Active theme. Saved changes take effect immediately.' : 'Installed theme. Changes take effect when activated.',
            AdminLayout::buttonLink('All themes', '/admin/themes', 'back', true));
        if ($request->input('saved') === '1') $body .= '<p class="bp-notice" role="status">Theme settings saved.</p>';
        $demoPanel = '';
        if ($this->user['role'] === 'owner' && $this->managedTheme($slug) && is_dir($paths->dataPath('integrations/theme-delivery'))) {
            $service = new ThemeDelivery($this->config, []);
            $parent = $service->installedDelivery($slug, $this->user['username']);
            if ($parent !== null) {
                $demo = '<form method="post" action="/admin/themes/delivery" class="bp-form">' . $this->csrf->field()
                    . '<input type="hidden" name="step" value="demo"><input type="hidden" name="confirm" value="yes">'
                    . '<input type="hidden" name="delivery" value="' . $this->e($parent) . '">'
                    . '<input type="hidden" name="revision" value="' . $this->e($service->revision()) . '">'
                    . ($request->input('demo') === '1' ? '<input type="hidden" name="import_demo" value="yes">' : '')
                    . AdminLayout::submitButton('Review demo content', 'site') . '</form>';
                if ($request->input('demo') === '1') {
                    return Response::html($this->layout('Review demo', $body . AdminLayout::section('Import demo content and complete design', $demo,
                        'Press will verify the installed package and list existing content to keep. Your current theme stays active until you approve the private preview.')));
                }
                $demoPanel = AdminLayout::section('Demo content', $demo,
                    'Check the installed package for missing content. You can preview the design before activating it.');
            }
        }
        $open = '<form class="bp-form bp-compact-form" method="post" action="' . $this->e($url) . '">' . $this->csrf->field()
            . '<input type="hidden" name="revision" value="' . $this->e($layout['revision']) . '">';
        $form = $open . '<div class="bp-form-grid">';
        $labels = [];
        foreach (PageRegions::FIELDS as $kind => $field) {
            $value = $layout['current'][$field];
            $labels[$field] = ['default' => 'Theme original', 'hidden' => 'Hidden'];
            foreach ($library[$kind] ?? [] as $id => $entry) $labels[$field][$id] = $entry['name'];
            $form .= '<div class="bp-theme-region"><label>' . ucfirst($kind) . '<select name="' . $field . '">';
            foreach ($labels[$field] as $id => $label) {
                $form .= '<option value="' . $this->e($id) . '"' . ($value === $id ? ' selected' : '') . '>' . $this->e($label) . '</option>';
            }
            $form .= '</select></label><div class="bp-uif-toolbar">';
            $edit = '/admin/pages/regions?kind=' . $kind;
            if (isset($library[$kind][$value])) $form .= AdminLayout::buttonLink('Edit shared ' . $kind, $edit . '&id=' . rawurlencode($value), 'edit', true);
            $form .= AdminLayout::buttonLink('Create ' . $kind, $edit, 'plus', true) . '</div></div>';
        }
        $form .= '</div><div class="bp-uif-toolbar">'
            . AdminLayout::submitButton('Preview homepage', 'site', 'name="action" value="preview" formtarget="_blank" class="bp-button-secondary"')
            . AdminLayout::submitButton('Save layout', 'check', 'name="action" value="save"')
            . AdminLayout::submitButton('Reset to originals', 'back', 'name="action" value="reset" class="bp-button-secondary"') . '</div></form>';
        $body .= AdminLayout::section('Header and footer', $form,
            'Page overrides take priority. Editing a shared header or footer changes every page using it. Create a new one for this theme only.');
        if ($layout['history']) {
            $history = '<details><summary>Previous selections</summary>';
            foreach ($layout['history'] as $id => $version) {
                $names = [];
                foreach ($version['selection'] as $field => $value) $names[] = $labels[$field][$value] ?? 'Unavailable';
                $history .= $open . '<input type="hidden" name="version" value="' . $this->e((string)$id) . '">'
                    . $this->e(implode(' / ', $names) . ' · replaced ' . $version['at'] . ' UTC by ' . $version['changed_by'])
                    . AdminLayout::submitButton('Restore selections', 'back', 'name="action" value="restore"') . '</form>';
            }
            $body .= $history . '</details>';
        }

        $links = AdminLayout::buttonLink('Site identity and logo', '/admin/settings', 'edit', true)
            . AdminLayout::buttonLink('Navigation', '/admin/menus' . (ThemeSections::isRealEstate($slug) ? '?location=estate' : ''), 'edit', true)
            . AdminLayout::buttonLink('Collections', '/admin/collections', 'database', true);
        if (ThemeSections::isRealEstate($slug) && is_file($paths->contentPath('collections/estate-brand.json'))) {
            $links .= AdminLayout::buttonLink('Real Estate branding, header and footer', '/admin/collections?id=estate-brand', 'edit', true);
        }
        $body .= AdminLayout::section('Branding and navigation', '<div class="bp-uif-toolbar">' . $links . '</div>', 'Site identity is shared across themes.');
        $pages = new PageRepository($paths, $this->files, new HtmlContent($paths, $this->config->site()));
        $templates = $manager->pageTemplates($slug);
        $links = '';
        foreach ($pages->metadata() as $page) {
            $template = $page['template'] ?? 'page';
            if ($template === 'page' || !isset($templates[$template])) continue;
            $links .= AdminLayout::buttonLink($page['title'], '/admin/pages/edit/' . rawurlencode($page['slug']), 'edit', true);
        }
        $body .= AdminLayout::section('Pages and sections', '<div class="bp-uif-toolbar">' . $links . AdminLayout::buttonLink('All pages', '/admin/pages', 'web-page', true) . '</div>',
            'Open a page to edit its template, sections and additional blocks.');
        $body .= $demoPanel;
        return Response::html($this->layout('Customize', $body));
    }

    public function preview(string $theme, string $layout = 'home', ?array $defaults = null): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        $requestedTheme = $this->sanitizeSlug($theme);
        if ($this->managedTheme($requestedTheme)) {
            try {
                if (!is_file($this->config->paths()->themePath($requestedTheme . '/' . ThemeInstaller::RECEIPT))) {
                    $service = new ThemeDelivery($this->config, []);
                    if (!$service->canReactivate($requestedTheme, $this->user['username'])) throw new RuntimeException('Unverified delivery.');
                } else {
                    (new ThemeDeployment($this->config, $this->files))->checkStaged($requestedTheme);
                }
            } catch (RuntimeException | \JsonException $exception) {
                return Response::html($this->layout('Theme Preview', '<p class="bp-error">Unable to verify this staged theme for preview.</p>'), 409);
            }
        }
        $theme = $this->resolveTheme($theme);
        try {
            (new ThemeManager($this->config->paths()))->requirePolicy($theme, inactive: true);
        } catch (RuntimeException $error) {
            return $this->themeChangeError($theme, $error);
        }
        $site = $this->config->site();
        BrandAssetManager::selectTheme($site, $theme);
        $files = new FileStore();
        $html = new HtmlContent($this->config->paths(), $site);
        $pages = new PageRepository($this->config->paths(), $files, $html);
        $posts = new PostRepository($this->config->paths(), $files, $html);
        $previewTargets = ['home', 'page', 'landing', 'shop', 'product', 'cart', 'checkout', 'account', 'contact', 'post', 'blog', 'archive', '404'];
        $postLayouts = ['post' => 'As saved', 'sidebar-left' => 'Left sidebar', 'sidebar-right' => 'Right sidebar'];
        $postLayout = $theme === 'default' && isset($postLayouts[$layout]) ? $layout : null;
        if ($postLayout !== null) $layout = 'post';
        $layout = in_array($layout, $previewTargets, true) ? $layout : 'home';
        $page = $layout === 'home' ? $pages->findBySlug(\Batoi\Press\Core\Router::homepageSlug($site)) : null;
        if ($layout === 'home' && $theme !== $this->activeTheme() && ThemeSections::isRealEstate($theme)) {
            $demoHome = $pages->findBySlug('real-estate-home');
            if (($demoHome['template'] ?? '') === 'estate-home') $page = $demoHome;
        }
        $published = $layout === 'post' ? $posts->allPublished(false) : [];
        $post = $layout === 'post' ? ($posts->withPublishedBodies(array_slice($published, 0, 1))[0] ?? null) : null;
        $pageTargets = ['home', 'page', 'landing', 'shop', 'product', 'cart', 'checkout', 'account', 'contact'];
        if (in_array($layout, $pageTargets, true) && ($layout !== 'home' || !is_array($page))) {
            $page = $this->previewPage($layout);
        }
        if ($layout === 'post' && !is_array($post)) {
            $post = ['title' => 'Preview Post', 'body' => '<p>Theme post layout preview.</p>', 'published_at' => date(DATE_ATOM)];
        }

        $previewLinks = '';
        foreach ($previewTargets as $target) {
            $label = $target === '404' ? '404' : ucwords(str_replace('-', ' ', $target));
            $previewLinks .= '<a' . ($layout === $target ? ' class="is-current" aria-current="page"' : '') . ' href="' . $this->e(\bp_url('/admin/themes/preview/' . rawurlencode($theme)) . '?layout=' . $target) . '">' . $this->e($label) . '</a>';
        }
        $previewBanner = '<div class="bp-preview-banner"><div class="bp-preview-banner-inner"><span class="bp-preview-badge">Preview</span><strong>' . $this->e($this->themeName($theme)) . '</strong><nav aria-label="Preview layout">' . $previewLinks . '</nav><a href="' . $this->e(\bp_url('/admin/themes')) . '">Back to Themes</a></div></div>';

        $renderLayout = $layout;
        $data = ['title' => ucfirst($layout)];
        if (in_array($layout, $pageTargets, true) && is_array($page)) {
            // Some themes supply the entire homepage in their own layout, with only an empty HTML block stored.
            $hasBlocks = array_filter((array)($page['blocks'] ?? []), static fn($block): bool =>
                is_array($block) && (($block['type'] ?? '') !== 'html' || trim((string)($block['body'] ?? '')) !== '' || !empty($block['title'])));
            if ($layout === 'home' && $theme === 'default' && $theme !== $this->activeTheme()
                && !$hasBlocks && trim((string)($page['body'] ?? '')) === '' && empty($page['show_latest_posts'])) {
                $page = $this->previewPage('home');
                $page['show_latest_posts'] = true;
                $previewBanner .= '<p class="bp-preview-note" role="status">Sample homepage. The current homepage has no content for this theme. Activation will not add this sample.</p>';
            }
            if (!empty($page['blocks']) && is_array($page['blocks'])) {
                $products = new \Batoi\Press\Content\ProductRepository($this->config->paths(), $files, $html);
                $page['body'] = (new \Batoi\Press\Core\PageBlockRenderer($this->config->paths(), $posts, $products, $site))->render($page['blocks']);
            }
            $renderer = new Theme($this->config->paths(), $site);
            $renderLayout = $renderer->pageLayout((string)($page['template'] ?? 'page'));
            $data = ['page' => $page, 'title' => (string)($page['title'] ?? ucfirst($layout))];
            if (!empty($page['show_latest_posts'])) {
                $published = $posts->allPublished(false);
                $limit = max(1, min(12, (int)($page['latest_posts_limit'] ?? 3)));
                $data['postUrls'] = $posts->publicPaths($published);
                $data['latestPosts'] = $posts->withPublishedBodies(array_slice($published, 0, $limit));
            }
        } elseif ($layout === 'post' && is_array($post)) {
            if ($postLayout !== null) {
                $previewBanner .= '<nav class="bp-preview-note" aria-label="Post layout">Post layout';
                foreach ($postLayouts as $target => $label) {
                    $previewBanner .= '<a href="' . $this->e(\bp_url('/admin/themes/preview/default') . '?layout=' . $target) . '"'
                        . ($target === $postLayout ? ' aria-current="page"' : '') . '>' . $label . '</a>';
                }
                $previewBanner .= '</nav>';
                if ($postLayout !== 'post') $post['layout'] = $postLayout;
            }
            if (!empty($post['blocks']) && is_array($post['blocks'])) {
                $products = new \Batoi\Press\Content\ProductRepository($this->config->paths(), $files, $html);
                $post['body'] = (new \Batoi\Press\Core\PageBlockRenderer($this->config->paths(), $posts, $products, $site))->render($post['blocks']);
            }
            $data = ['post' => $post, 'title' => (string)($post['title'] ?? 'Post')];
            if ($theme === 'default') {
                $data['widgets'] = (new WidgetRepository($this->config->paths()))->load()['widgets'];
                $data['recentPosts'] = $published;
                $data['postUrls'] = $posts->publicPaths($published);
            }
        } elseif ($layout === 'blog') {
            $data = ['posts' => $posts->allPublished(), 'title' => 'Blog'];
        } elseif ($layout === 'archive') {
            $data = ['posts' => $posts->allPublished(), 'title' => 'Archive'];
        }

        $response = (new Theme($this->config->paths(), $site))->render($renderLayout, $data, $layout === '404' ? 404 : 200, ['preview_banner' => $previewBanner, 'region_defaults' => $defaults]);

        $body = $response->content();
        $body = str_replace('</head>', '<style>' . $this->previewCss() . '</style></head>', $body);
        return $response->withContent($body, 200)->withHeader('Cache-Control', 'private, no-store');
    }

    private function previewPage(string $template): array
    {
        $asset = '/assets/img/batoi-press/press-color-512.png';
        $fixtures = [
            'page' => '<h1>Built for clear communication</h1><p>This standard page supports long-form company, service, policy, and informational content.</p><h2>Flexible by design</h2><p>Use headings, lists, tables, media, quotes, and links while the theme keeps reading width and rhythm consistent.</p>',
            'landing' => '<section class="bp-hero"><div class="bp-hero-copy"><p class="bp-eyebrow">A stronger digital presence</p><h1>Publish a site that works as hard as you do</h1><p class="bp-hero-lead">A versatile foundation for company sites, campaigns, services, editorial content, and commerce journeys.</p><div class="bp-button-row"><a class="bp-button" href="#capabilities">Explore capabilities</a><a class="bp-button bp-button-secondary" href="/contact">Talk to us</a></div></div><div class="bp-hero-media"><img src="' . $asset . '" alt="Batoi Press"></div></section><section class="bp-section bp-section-alt" id="capabilities"><div class="bp-section-inner"><header class="bp-section-header"><p class="bp-eyebrow">One theme, many uses</p><h2>Adapt without rebuilding</h2></header><div class="bp-grid bp-grid-3"><article class="bp-feature"><span class="bp-feature-mark">01</span><h3>Corporate</h3><p>Present services, teams, credentials, and contact paths.</p></article><article class="bp-feature"><span class="bp-feature-mark">02</span><h3>Publishing</h3><p>Share articles and durable reference content.</p></article><article class="bp-feature"><span class="bp-feature-mark">03</span><h3>Commerce</h3><p>Build product discovery and purchase handoff pages.</p></article></div></div></section>',
            'shop' => '<header class="bp-commerce-toolbar"><div><p class="bp-eyebrow">Collection</p><h1>Shop essentials</h1><p>Thoughtfully selected products for modern work.</p></div><div class="bp-filter-row"><a class="bp-filter-chip is-active" href="#">All</a><a class="bp-filter-chip" href="#">Featured</a><a class="bp-filter-chip" href="#">New</a></div></header><section class="bp-product-grid">' . $this->previewProducts($asset) . '</section>',
            'product' => '<section class="bp-product-detail"><div class="bp-product-gallery"><div class="bp-product-thumbnails"><button class="bp-product-thumbnail"><img src="' . $asset . '" alt="Product thumbnail"></button></div><div class="bp-product-gallery-main"><img src="' . $asset . '" alt="Batoi Press product preview"></div></div><div class="bp-product-summary"><p class="bp-eyebrow">Featured</p><h1>Versatile digital edition</h1><p class="bp-rating" aria-label="Rated 4.8 out of 5">4.8 / 5 · 24 reviews</p><p class="bp-price">$49.00</p><p>A focused product summary with clear benefits, options, fulfilment notes, and a purchase handoff.</p><fieldset class="bp-option-group"><legend>Edition</legend><div class="bp-swatches"><button class="bp-swatch is-selected" type="button" data-bp-swatch>Standard</button><button class="bp-swatch" type="button" data-bp-swatch>Extended</button></div></fieldset><div class="bp-purchase-row"><div class="bp-quantity" data-bp-quantity><button type="button" data-step="-1" aria-label="Decrease quantity">−</button><input type="number" min="1" max="99" value="1" aria-label="Quantity"><button type="button" data-step="1" aria-label="Increase quantity">+</button></div><a class="bp-button" href="/cart">Add to cart</a></div><div class="bp-product-notes"><p><strong>Delivery:</strong> Instant digital access</p><p><strong>Support:</strong> Email assistance included</p></div></div></section>',
            'cart' => '<header class="bp-page-heading"><p class="bp-eyebrow">Your order</p><h1>Shopping cart</h1></header><div class="bp-commerce-shell"><section class="bp-cart-list"><article class="bp-cart-item"><img class="bp-cart-item-media" src="' . $asset . '" alt="Digital edition"><div><h2>Versatile digital edition</h2><p>Standard edition</p><a class="bp-text-link" href="#">Remove</a></div><div class="bp-quantity" data-bp-quantity><button type="button" data-step="-1" aria-label="Decrease quantity">−</button><input type="number" min="1" max="99" value="1" aria-label="Quantity"><button type="button" data-step="1" aria-label="Increase quantity">+</button></div><strong>$49.00</strong></article></section>' . $this->previewOrderSummary('Proceed to checkout', '/checkout') . '</div>',
            'checkout' => '<header class="bp-page-heading"><p class="bp-eyebrow">Secure checkout</p><h1>Complete your order</h1></header><div class="bp-commerce-shell"><form><section class="bp-form-section"><h2>Contact</h2><div class="bp-field-grid"><label class="bp-field-wide">Email address<input type="email" autocomplete="email"></label></div></section><section class="bp-form-section"><h2>Billing details</h2><div class="bp-field-grid"><label>First name<input type="text" autocomplete="given-name"></label><label>Last name<input type="text" autocomplete="family-name"></label><label class="bp-field-wide">Address<input type="text" autocomplete="street-address"></label><label>City<input type="text" autocomplete="address-level2"></label><label>Postal code<input type="text" autocomplete="postal-code"></label></div></section><button type="submit">Continue to payment provider</button></form>' . $this->previewOrderSummary('Order total', '#') . '</div>',
            'account' => '<header class="bp-page-heading"><p class="bp-eyebrow">Customer area</p><h1>Your account</h1><p>Review profile details, purchases, and available downloads.</p></header><nav class="bp-account-nav" aria-label="Account sections"><a aria-current="page" href="#">Overview</a><a href="#">Orders</a><a href="#">Downloads</a><a href="#">Profile</a></nav><section class="bp-card"><h2>Recent orders</h2><div class="bp-data-list"><div class="bp-data-row"><strong>#BP-1042</strong><span>Versatile digital edition</span><span>Complete</span><a class="bp-text-link" href="#">View</a></div></div></section>',
            'contact' => '<div class="bp-contact-grid"><section><p class="bp-eyebrow">Contact</p><h1>Let us help</h1><p>Tell us what you are building and the team will route your enquiry.</p><div class="bp-card"><h2>Support</h2><p>support@example.com<br>Monday–Friday, 09:00–17:00</p></div></section><form><div class="bp-field-grid"><label>First name<input type="text"></label><label>Last name<input type="text"></label><label class="bp-field-wide">Email<input type="email"></label><label class="bp-field-wide">How can we help?<textarea></textarea></label></div><div class="bp-button-row"><button type="submit">Send enquiry</button></div></form></div>',
        ];
        $resolved = $template === 'home' ? 'landing' : $template;
        return ['title' => ucwords($resolved), 'template' => $resolved, 'body' => $fixtures[$resolved] ?? $fixtures['page'], 'seo_description' => 'Theme preview for ' . $resolved . '.'];
    }

    private function previewProducts(string $asset): string
    {
        $items = '';
        foreach ([['Essential edition', '$29.00'], ['Versatile edition', '$49.00'], ['Team edition', '$89.00'], ['Complete collection', '$129.00']] as [$name, $price]) {
            $items .= '<article class="bp-product-card"><a class="bp-product-card-media" href="/product"><img src="' . $asset . '" alt="' . $this->e($name) . '"></a><h2><a href="/product">' . $this->e($name) . '</a></h2><p class="bp-price">' . $this->e($price) . '</p></article>';
        }
        return $items;
    }

    private function previewOrderSummary(string $label, string $url): string
    {
        return '<aside class="bp-order-summary"><h2>Summary</h2><div class="bp-order-line"><span>Subtotal</span><strong>$49.00</strong></div><div class="bp-order-line"><span>Delivery</span><span>Digital</span></div><div class="bp-order-line bp-order-total"><span>Total</span><strong>$49.00</strong></div><a class="bp-button" href="' . $this->e($url) . '">' . $this->e($label) . '</a></aside>';
    }

    public function index(?string $theme = null): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        $theme = $this->resolveTheme($theme);
        if ($this->managedTheme($theme)) {
            $body = AdminLayout::pageHeader('Theme Templates', 'Save template drafts for review and signed deployment.', AdminLayout::buttonLink('Themes', '/admin/themes', 'back', true));
            foreach (ThemeDeployment::DRAFT_FILES as $key => $path) {
                if (is_file($this->config->paths()->themePath($theme . '/' . $path))) {
                    $body .= AdminLayout::buttonLink(self::EDITABLE_FILES[$key]['label'], '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . $key, 'code', true) . ' ';
                }
            }
            $body .= AdminLayout::buttonLink('Preview theme', '/admin/themes/preview/' . rawurlencode($theme) . '?layout=home', 'eye', true);
            return Response::html($this->layout('Theme Templates', $body));
        }
        $body = AdminLayout::pageHeader(
            'Theme Templates',
            'Edit approved source files for the selected theme.',
            AdminLayout::buttonLink('Themes', '/admin/themes', 'back', true) . AdminLayout::buttonLink('View site', '/', 'site', true)
        );

        $cards = '<div class="bp-admin-action-grid">';
        foreach ($this->editableFiles($theme) as $key => $template) {
            $path = $this->templatePath($theme, $key);
            $creatable = $this->isCreatable($key);
            $status = is_file($path) && is_writable($path) ? 'Editable' : (is_file($path) ? 'Read only' : ($creatable ? 'Create on save' : 'Missing'));
            $cards .= '<a class="bp-admin-action-card" href="/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key) . '"><em>' . AdminLayout::icon('code') . '</em><strong>' . $this->e((string)$template['label']) . '</strong><span>' . $this->e((string)$template['description']) . '</span><small>' . $this->e($status) . '</small></a>';
        }
        $cards .= '</div>';

        $body .= AdminLayout::section('Editable files', $cards, 'Theme: ' . $theme);
        $body .= AdminLayout::section('Template safety', $this->templateSafety(), 'Constrained theme source editing.');

        return Response::html($this->layout('Theme Templates', $body));
    }

    public function edit(string $target, ?string $recovery = null, string $message = ''): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        [$theme, $key] = $this->parseTarget($target);
        if (!$this->validExplicitTheme($theme)) return Response::html($this->layout('Theme Templates', '<p class="bp-error">Theme not found.</p>'), 404);
        if ($this->managedTheme($theme)) {
            return isset(ThemeDeployment::DRAFT_FILES[$key]) ? $this->editSignedDraft($theme, $key) : $this->deploymentManaged();
        }
        try {
            $template = $this->template($theme, $key);
        } catch (RuntimeException $exception) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">' . $this->e($exception->getMessage()) . '</p><p>' . AdminLayout::buttonLink('Back to templates', '/admin/theme-templates', 'back', true) . '</p>'), 404);
        }

        $path = $this->templatePath($theme, $key);
        if (!is_file($path) && !$this->isCreatable($key)) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">Template file is missing.</p><p>' . AdminLayout::buttonLink('Back to templates', '/admin/theme-templates?theme=' . rawurlencode($theme), 'back', true) . '</p>'), 404);
        }
        $source = $recovery ?? (is_file($path) ? $this->files->read($path) : $this->starterSource($key));

        $body = AdminLayout::pageHeader(
            (string)$template['label'],
            (string)$template['description'],
            AdminLayout::buttonLink('Back to templates', '/admin/theme-templates?theme=' . rawurlencode($theme), 'back', true)
                . (($this->user['role'] ?? '') === 'owner' ? $this->securityLink($theme) : '')
                . AdminLayout::buttonLink('View site', '/', 'site', true)
        );
        $body .= '<p role="status" data-bp-save-status>' . $this->e($message) . '</p>';
        if ($key === 'manifest') {
            $body .= '<details class="bp-editor-assistance"><summary>Declare custom content attributes</summary>'
                . '<p>Add this property to the existing JSON object. Each rule names its allowed HTML elements and a value type such as <code>enum</code>, <code>token</code>, <code>integer</code>, <code>boolean</code>, or <code>text</code>. Enum rules also list the allowed values.</p>'
                . '<pre tabindex="0" role="region" aria-label="Theme attribute JSON example"><code>' . $this->e(<<<'JSON'
"content_data_attributes": {
  "data-theme-example-layout": {
    "elements": ["section"],
    "type": "enum",
    "values": ["wide", "compact"]
  }
}
JSON) . '</code></pre><p>Save the manifest for the active theme, then add <code>data-theme-example-layout="wide"</code> to a <code>&lt;section&gt;</code> in Body HTML source.</p></details>';
        }
        $active = $this->activeTheme();
        if ($this->managedTheme($active) && isset(ThemeDeployment::DRAFT_FILES[$key])) {
            $body .= '<p class="bp-field-help">Theme: ' . $this->e($theme) . ' (inactive). For live-site changes, open the signed theme draft.</p>' . AdminLayout::buttonLink('Edit signed theme draft', '/admin/theme-templates/edit/' . rawurlencode($active) . '/' . $key, 'code', true);
        }
        // Post back to the editor route, which is already available on this installation.
        $savePath = '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key);
        $body .= '<form method="post" action="' . $this->e($savePath) . '" class="bp-form bp-admin-editor bp-template-editor" autocomplete="off" data-bp-code-submit>';
        $body .= '<p class="bp-field-help">Changes are applied only after Save Template succeeds. Use Download source to keep a copy of your edits if the server cannot confirm the save.</p>';
        $body .= $this->csrf->field();
        $body .= '<input type="hidden" name="theme" value="' . $this->e($theme) . '">';
        $body .= '<input type="hidden" name="template" value="' . $this->e($key) . '">';
        $body .= '<input type="hidden" name="source_encoded" value="">';
        $body .= '<div class="bp-editor-main">' . $this->editorPanel('Template code', $this->codeEditor($source, (string)$template['type']), 'Edit source carefully. PHP templates are checked before saving.') . '</div>';
        $body .= '<aside class="bp-editor-side">' . $this->editorPanel('Reference', $this->referencePanel($theme, $key, $path), 'Available context and file ownership.') . $this->editorPanel('Editing standard', $this->editingStandard(), 'Required checks before saving and previewing templates.') . '</aside>';
        $body .= '<div class="bp-form-actions">' . AdminLayout::buttonLink('Cancel', '/admin/theme-templates?theme=' . rawurlencode($theme), 'back', true) . '<button type="button" class="bp-button bp-button-secondary" data-bp-source-download>Download source</button>' . AdminLayout::submitButton('Save Template', 'save') . '</div></form>';

        return Response::html($this->layout((string)$template['label'], $body));
    }

    private function editSignedDraft(string $theme, string $key): Response
    {
        $label = self::EDITABLE_FILES[$key]['label'];
        $back = AdminLayout::buttonLink('Back to templates', '/admin/theme-templates?theme=' . rawurlencode($theme), 'back', true);
        try {
            $draft = (new ThemeDeployment($this->config, $this->files))->templateDraft($theme, $key);
        } catch (RuntimeException | \JsonException) {
            return Response::html($this->layout($label, $back . '<p class="bp-error">Unable to verify the signed theme or read its template. Check the deployment before retrying.</p>'), 409);
        }
        $source = $draft['source'];
        unset($draft['source']);
        $preview = AdminLayout::buttonLink('Preview signed version', '/admin/themes/preview/' . rawurlencode($theme) . '?layout=' . ($key === 'blog' ? 'blog' : 'home'), 'eye', true);
        $body = AdminLayout::pageHeader($label, self::EDITABLE_FILES[$key]['description'], $back . $preview);
        $body .= '<div class="bp-form bp-template-editor" data-bp-template-draft="' . $this->e(json_encode($draft, JSON_THROW_ON_ERROR)) . '">';
        $body .= '<p class="bp-field-help">Save Template downloads a draft for this signed version. A deployment operator prepares and signs the new package before preview and activation.</p>';
        $body .= '<p role="status" data-bp-draft-status></p><noscript><p>Enable JavaScript to download the template draft.</p></noscript>';
        $body .= $this->editorPanel('Template code', $this->codeEditor($source, 'php'), 'Signed base version: ' . $theme);
        $body .= '<div class="bp-form-actions"><button type="button" class="bp-button bp-button-primary" data-bp-draft-save>Save Template</button></div></div>';
        return Response::html($this->layout($label, $body));
    }

    public function save(Request $request): Response
    {
        if ($blocked = $this->authorize()) return $blocked;
        if ($request->method !== 'POST') {
            $message = 'Template saving requires POST. No template was saved by this request. Return to the editor; if this followed Save Template, ask the host to inspect redirects that change POST to GET. Preserve or download your unsaved source before reloading.';
            $response = $request->header('X-Press-Editor') === '1'
                ? Response::json(['ok' => false, 'message' => $message, 'request_id' => $request->requestId], 405)
                : Response::html($this->layout('Template save not submitted', '<p class="bp-error">' . $this->e($message) . '</p><p>Reference: ' . $this->e($request->requestId) . '</p>' . AdminLayout::buttonLink('Back to templates', '/admin/theme-templates', 'back', true)), 405);
            return $this->finishSaveResponse($request, $response->withHeader('Allow', 'POST'));
        }
        $id = $request->requestId;
        try {
            $response = $this->saveAttempt($request);
        } catch (\Throwable $exception) {
            $response = Response::html('<p class="bp-error">Save was not confirmed. Download source, check theme/snapshot permissions, and inspect the current file before retrying.</p>', 500);
        }
        $message = '';
        if ($response->status() >= 400) {
            // Only extract our escaped error paragraph, never log the response or source.
            preg_match('/<p class="bp-error">(.*?)<\/p>/s', $response->content(), $match);
            $message = html_entity_decode(strip_tags($match[1] ?? 'Save failed. Review the source and retry.'), ENT_QUOTES, 'UTF-8');
            $message .= ' Reference: ' . $id . '. Download or copy your source before reloading.';
            $source = is_string($request->post['source'] ?? null) ? $request->post['source'] : '';
            if ($request->input('source_encoded') !== '') {
                $decoded = base64_decode($request->input('source_encoded'), true);
                if (is_string($decoded)) $source = $decoded;
            }
            $theme = $request->input('theme');
            if (strlen($source) <= 2097152 && $this->validExplicitTheme($theme) && !$this->managedTheme($theme)) {
                try {
                    $editor = $this->edit($theme . '/' . rawurlencode($request->input('template')), $source, $message);
                    $response = Response::html($editor->content(), $response->status());
                } catch (\Throwable $exception) { /* Keep the original failure for an invalid target. */ }
            }
        }
        if ($message !== '' && !str_contains($response->content(), $id)) {
            $recovery = isset($source) && strlen($source) <= 2097152 ? $this->codeEditor($source, 'php') : '';
            $response = Response::html($this->layout('Template save failed', '<p role="status">' . $this->e($message) . '</p>' . $recovery), $response->status());
        }
        if ($request->header('X-Press-Editor') === '1') {
            $response = Response::json(['ok' => $response->status() < 400, 'message' => $message, 'request_id' => $id, 'location' => $response->headers()['Location'] ?? null], $response->status() < 400 ? 200 : $response->status());
        }
        return $this->finishSaveResponse($request, $response);
    }

    private function finishSaveResponse(Request $request, Response $response): Response
    {
        try {
            $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.template.save_result', $request->path, '', $response->status() < 400 ? 'success' : 'failed', ['request_id' => $request->requestId, 'method' => $request->method, 'status' => $response->status()]);
        } catch (RuntimeException $exception) {
            error_log('Press template-save audit unavailable; reference ' . $request->requestId);
        }
        return $response->withHeader('X-Request-ID', $request->requestId)->withHeader('Cache-Control', 'private, no-store');
    }

    private function saveAttempt(Request $request): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">Security token expired.</p>'), 400);
        }

        $theme = $request->input('theme');
        if (!$this->validExplicitTheme($theme)) return Response::html('<p class="bp-error">Theme not found.</p>', 404);
        if ($this->managedTheme($theme)) return $this->deploymentManaged();
        $key = $request->input('template');
        try {
            $template = $this->template($theme, $key);
        } catch (RuntimeException $exception) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">' . $this->e($exception->getMessage()) . '</p><p>' . AdminLayout::buttonLink('Back to templates', '/admin/theme-templates?theme=' . rawurlencode($theme), 'back', true) . '</p>'), 404);
        }

        $path = $this->templatePath($theme, $key);
        $source = is_string($request->post['source'] ?? null) ? $request->post['source'] : '';
        $encoded = $request->input('source_encoded');
        if ($encoded !== '') {
            $decoded = base64_decode($encoded, true);
            if (!is_string($decoded) || strlen($decoded) > 2097152) {
                return Response::html($this->layout('Theme Templates', '<p class="bp-error">Encoded template source is invalid or too large.</p><p>' . AdminLayout::buttonLink('Back to editor', '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 'back', true) . '</p>'), 400);
            }
            $source = $decoded;
        }
        if (strlen($source) > 2097152) return Response::html('<p class="bp-error">Template source exceeds the 2 MiB limit.</p>', 400);
        if (trim($source) === '') {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">Template source cannot be empty.</p><p>' . AdminLayout::buttonLink('Back to editor', '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 'back', true) . '</p>'), 400);
        }

        $validationError = $this->validateSource($source, (string)$template['type']);
        if ($validationError === null && $key === 'manifest') {
            $manifest = json_decode($source, true);
            if (!is_array($manifest) || array_is_list($manifest)) {
                $validationError = 'The theme manifest must be a JSON object.';
            } elseif (array_key_exists('content_data_attributes', $manifest)) {
                try {
                    \Batoi\Press\Core\SafeHtml::normalizeThemeAttributes($manifest['content_data_attributes']);
                } catch (RuntimeException $exception) {
                    $validationError = $exception->getMessage();
                }
            }
        }
        if ($validationError !== null) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">' . $this->e($validationError) . '</p><p>' . AdminLayout::buttonLink('Back to editor', '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 'back', true) . '</p>'), 400);
        }

        try {
            $this->publishTemplate($theme, $key, $path, $source);
        } catch (RuntimeException $exception) {
            if ($exception->getCode() === 409) return $this->themeChangeError($theme, $exception);
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">' . 'Unable to save. Check theme and snapshot directory permissions.' . '</p><p>' . AdminLayout::buttonLink('Back to editor', '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 'back', true) . '</p>'), 500);
        }

        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.template.updated', $theme . ':' . $key, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return Response::redirect('/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 303);
    }

    private function publishTemplate(string $theme, string $key, string $path, string $source): void
    {
        $paths = $this->config->paths();
        $manager = new ThemeManager($paths, $this->files);
        $manager->change(function () use ($manager, $paths, $theme, $key, $path, $source): void {
            $site = (new \Batoi\Press\Content\WebsiteDocumentStore($paths, $this->files))->read('site');
            $relative = $this->template($theme, $key)['file'];
            if ($relative === 'theme.json') {
                $manifest = json_decode($source, true);
                if (!is_array($manifest)) throw new RuntimeException('Invalid theme manifest.', 409);
                $validation = $manager->validate($theme, candidate: $manifest);
                if (!$validation['ok']) throw new RuntimeException(implode(' ', array_slice($validation['errors'], 0, 3)), 409);
            }
            $manager->requirePolicy($theme, overrides: [$relative => $source], inactive: $manager->activeSlug($site) !== $theme);
            $this->snapshot($theme, $key, $path);
            $this->files->write($path, $source);
            if (str_ends_with($path, '.php') && function_exists('opcache_invalidate')) opcache_invalidate($path, true);
            (new CspManager($paths))->invalidate();
        });
    }

    public function restore(Request $request): Response
    {
        if ($blocked = $this->authorize()) {
            return $blocked;
        }

        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">Security token expired.</p>'), 400);
        }

        $theme = $request->input('theme');
        if (!$this->validExplicitTheme($theme)) return Response::html('<p class="bp-error">Theme not found.</p>', 404);
        if ($this->managedTheme($theme)) return $this->deploymentManaged();
        $key = $request->input('template');
        $snapshot = $request->input('snapshot');
        try {
            $this->template($theme, $key);
            $snapshotPath = $this->snapshotPath($theme, $key, $snapshot);
            if ($snapshotPath === null || !is_file($snapshotPath)) {
                throw new RuntimeException('Snapshot not found.');
            }
            $target = $this->templatePath($theme, $key);
            $this->publishTemplate($theme, $key, $target, $this->files->read($snapshotPath));
        } catch (RuntimeException $exception) {
            if ($exception->getCode() === 409) return $this->themeChangeError($theme, $exception);
            return Response::html($this->layout('Theme Templates', '<p class="bp-error">' . 'Unable to save. Check theme and snapshot directory permissions.' . '</p><p>' . AdminLayout::buttonLink('Back to editor', '/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key), 'back', true) . '</p>'), 400);
        }

        $this->audit->record((string)($this->user['username'] ?? 'admin'), 'theme.template.restored', $theme . ':' . $key, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return Response::redirect('/admin/theme-templates/edit/' . rawurlencode($theme) . '/' . rawurlencode($key));
    }

    private function deploymentManaged(): Response
    {
        return Response::html('<p class="bp-error">Use the signed deployment controls in Themes for this theme.</p>', 409);
    }

    private function themesList(): array
    {
        $themes = [];
        foreach (glob($this->config->paths()->themePath('*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $slug = basename($dir);
            $manifest = $this->readManifest($slug);
            $manager = new ThemeManager($this->config->paths(), $this->files);
            $validation = $manager->validate($slug);
            $themes[] = [
                'slug' => $slug,
                'name' => (string)($manifest['name'] ?? ucfirst($slug)),
                'version' => (string)($manifest['version'] ?? 'unknown'),
                'author' => (string)($manifest['author'] ?? 'Unknown'),
                'asset_count' => count($manager->assetFiles($slug)),
                'starter' => ($manifest['starter'] ?? null) === 'starter.json',
                'valid' => (bool)($validation['ok'] ?? false),
                'errors' => (array)($validation['errors'] ?? []),
            ];
        }
        usort($themes, static fn (array $a, array $b): int => strcmp((string)$a['name'], (string)$b['name']));
        return $themes;
    }

    private function readManifest(string $theme): array
    {
        $path = $this->config->paths()->themePath($theme . '/theme.json');
        if (!is_file($path)) {
            return [];
        }
        try {
            return $this->files->readJson($path);
        } catch (RuntimeException) {
            return [];
        }
    }

    private function themeName(string $theme): string
    {
        $manifest = $this->readManifest($theme);
        $name = trim((string)($manifest['name'] ?? ''));
        return $name !== '' ? $name : ucfirst($theme);
    }

    private function previewCss(): string
    {
        return '.bp-preview-banner{background:#0f172a;border-bottom:3px solid #00b696;color:#fff;position:sticky;top:0;z-index:9999;box-shadow:0 8px 24px rgba(15,23,42,.18)}'
            . '.bp-preview-banner-inner{align-items:center;display:flex;gap:12px;justify-content:center;margin:0 auto;max-width:1320px;min-height:46px;padding:8px 20px}'
            . '.bp-preview-banner strong{font-size:.95rem;font-weight:600;overflow-wrap:anywhere}'
            . '.bp-preview-banner-inner>.bp-preview-badge,.bp-preview-banner-inner>a{flex:none;white-space:nowrap}'
            . '.bp-preview-note{margin:0;padding:.55rem 1rem;background:#e6f4ff;color:#07497c;text-align:center;font-size:.9rem}'
            . 'nav.bp-preview-note{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:.4rem 1rem}.bp-preview-note a{color:inherit;text-decoration:underline;padding:.25rem 0}.bp-preview-note a[aria-current]{font-weight:700;text-decoration:none}'
            . '.bp-preview-banner span{color:#cbd5e1;font-size:.86rem}'
            . '.bp-preview-banner .bp-preview-badge{background:rgba(0,182,150,.16);border:1px solid rgba(0,182,150,.42);border-radius:999px;color:#99f6e4;font-size:.72rem;font-weight:600;letter-spacing:0;padding:4px 8px;text-transform:uppercase}'
            . '.bp-preview-banner a{background:#fff;border:1px solid rgba(255,255,255,.78);border-radius:3px;color:#0f172a;font-size:.84rem;font-weight:600;margin-left:auto;padding:7px 10px;text-decoration:none}'
            . '.bp-preview-banner nav{align-items:center;display:flex;flex-wrap:wrap;gap:4px}.bp-preview-banner nav a{background:transparent;border-color:transparent;color:#cbd5e1;margin:0;padding:5px 7px}.bp-preview-banner nav a.is-current{background:rgba(255,255,255,.14);color:#fff}'
            . '.bp-preview-banner a:hover{background:#e6f4ff;color:#07497c}'
            . '@media(max-width:960px){.bp-preview-banner-inner{display:grid;grid-template-columns:auto 1fr auto;gap:6px;padding:8px}.bp-preview-banner nav{grid-column:1/-1;grid-row:2;min-width:0;overflow-x:auto;flex-wrap:nowrap}.bp-preview-banner nav a{flex:none}.bp-preview-banner-inner>a{padding:5px}}'
            . '@media(max-height:480px){.bp-preview-banner{position:static}}';
    }

    private function codeEditor(string $source, string $type): string
    {
        $language = match ($type) {
            'json' => 'JSON',
            'css' => 'CSS',
            'js' => 'JavaScript',
            default => 'PHP / HTML',
        };
        return '<label class="bp-field-wide bp-code-editor-label" for="theme-template-source"><span>Source</span><small>' . $this->e($language) . ' source editor</small><textarea id="theme-template-source" class="bp-editor-textarea bp-template-code-editor" name="source" rows="28" spellcheck="false" autocomplete="off" autocapitalize="off" autocorrect="off" wrap="off" aria-readonly="false">' . $this->e($source) . '</textarea></label>';
    }

    private function themeOperations(): string
    {
        return '<div class="bp-admin-guidance-grid">'
            . $this->guidanceCard('Preview first', 'Use Preview to review public rendering before activating another theme.', 'site')
            . $this->guidanceCard('Compatibility inspection', 'ZIP packages are classified without executing uploaded PHP, JavaScript, hooks, or build scripts.', 'upload')
            . $this->guidanceCard('Platform conversion', 'Third-party presentation sources require governed conversion, quality gates, signed output, and human approval.', 'refresh')
            . $this->guidanceCard('Audit trail', 'Theme uploads, activations, template saves, and restores are recorded.', 'shield')
            . '</div>';
    }

    private function compatibilityReport(array $report): string
    {
        $classification = strtolower((string)($report['classification'] ?? 'unsafe'));
        $sourceType = str_replace('_', ' ', (string)($report['source_type'] ?? 'unknown'));
        $title = match ($classification) {
            'repairable' => 'Press theme requires repair',
            'convertible' => 'Theme conversion required',
            default => 'Theme package rejected',
        };
        $body = AdminLayout::pageHeader(
            $title,
            'The uploaded archive was inspected without executing source code. It was not installed, retained, or activated.',
            AdminLayout::buttonLink('Back to Themes', '/admin/themes', 'back', true)
        );
        $body .= '<div class="' . ($classification === 'unsafe' ? 'bp-error' : 'bp-notice') . '" role="' . ($classification === 'unsafe' ? 'alert' : 'status') . '">'
            . '<strong>' . $this->e(ucfirst($classification)) . '</strong> · Detected source: ' . $this->e(ucwords($sourceType))
            . '<br>' . $this->e((string)($report['recommendation'] ?? 'Review the compatibility findings.')) . '</div>';

        if ($classification === 'convertible' && ($report['source_type'] ?? '') === 'static_html') {
            $body .= '<p class="bp-notice">Press identified this ZIP as a static website template. Keep the original ZIP for conversion. An installable Press theme requires <code>theme.json</code> and the native PHP layouts listed below.</p>';
        }

        $summary = '<dl class="bp-meta-list bp-theme-compatibility-summary">'
            . '<div><dt>Package</dt><dd>' . $this->e((string)($report['original_name'] ?? 'theme.zip')) . '</dd></div>'
            . '<div><dt>Contract</dt><dd><code>' . $this->e((string)($report['contract'] ?? 'unknown')) . '</code></dd></div>'
            . '<div><dt>Files</dt><dd>' . (int)($report['file_count'] ?? 0) . '</dd></div>'
            . '<div><dt>Extracted size</dt><dd>' . number_format(((int)($report['extracted_bytes'] ?? 0)) / 1024, 1) . ' KB</dd></div>'
            . '<div><dt>SHA-256</dt><dd><code>' . $this->e((string)($report['archive_sha256'] ?? '')) . '</code></dd></div>'
            . '</dl>';
        $body .= AdminLayout::section('Inspection summary', $summary, 'Use the checksum to bind any later Platform conversion to this exact archive.');

        $checks = '<ul class="bp-admin-checklist">';
        foreach ((array)($report['checks'] ?? []) as $check) {
            $status = (string)($check['status'] ?? 'warn');
            $icon = $status === 'pass' ? 'check' : ($status === 'fail' ? 'shield' : 'info');
            $checks .= '<li>' . AdminLayout::icon($icon) . '<span><strong>' . $this->e(strtoupper($status)) . '</strong> · ' . $this->e((string)($check['message'] ?? '')) . '</span></li>';
        }
        $checks .= '</ul>';
        $body .= AdminLayout::section('Compatibility checks', $checks, 'A structural pass is not an activation decision; preview and review remain mandatory.');

        if ($classification === 'convertible') {
            $handoff = '<ol><li>In Batoi Build, select a <strong>Batoi Press App</strong> and open <strong>Press Theme Converter</strong>.</li>'
                . '<li>Under <strong>Start Conversion</strong>, upload the original ZIP. Save the JSON below as <code>compatibility-report.json</code> and upload it in the matching field. Build checks the ZIP against the report’s SHA-256.</li>'
                . '<li>Run inspection and conversion, review the quality checks, and have an authorized reviewer approve and sign the result. Download the generated ZIP and its detached signature envelope.</li>'
                . '<li>Ask the installation owner to stage the signed ZIP and envelope with <code>php radpress/updates/deploy-theme.php stage</code>. Choose a versioned conversion name beginning with <code>press-deploy-</code> before signing. Review the inactive theme in Preview before activation.</li></ol>'
                . '<p>If Build conversion or signing is unavailable, a theme developer can port the presentation into a copy of the bundled default theme and review it on a test installation.</p>'
                . '<p><a class="bp-button" href="https://www.batoi.com/platform/build" target="_blank" rel="noopener noreferrer">Open Batoi Platform Build</a></p>';
            $body .= AdminLayout::section('Convert the original ZIP', $handoff, 'The conversion starts in your selected Build App. Keep the exact source ZIP and its compatibility report.');
        }

        $safeReport = $report;
        unset($safeReport['installable'], $safeReport['compatible']);
        $encoded = json_encode($safeReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $reportField = '<label class="bp-field-wide bp-code-editor-label bp-compatibility-report-field" for="theme-compatibility-report"><span>Compatibility report JSON</span>'
                . '<textarea id="theme-compatibility-report" class="bp-compatibility-report" rows="16" readonly aria-readonly="true" spellcheck="false" wrap="off">' . $this->e($encoded) . '</textarea></label>';
            $body .= AdminLayout::section('Platform handoff report', $reportField, 'Copy this non-secret report into the Platform conversion record. The uploaded source archive is not embedded.');
        }
        return $body;
    }

    private function templateSafety(): string
    {
        return '<ul class="bp-admin-checklist">'
            . '<li>' . AdminLayout::icon('check') . '<span>Only approved files inside the selected theme can be edited.</span></li>'
            . '<li>' . AdminLayout::icon('check') . '<span>PHP templates are syntax-checked before saving when a PHP CLI binary is available.</span></li>'
            . '<li>' . AdminLayout::icon('check') . '<span>The previous version is snapshotted before each successful save.</span></li>'
            . '<li>' . AdminLayout::icon('check') . '<span>Use the cache page after template changes if public output looks stale.</span></li>'
            . '</ul>';
    }

    private function editingStandard(): string
    {
        return '<ul class="bp-admin-checklist">'
            . '<li>' . AdminLayout::icon('check') . '<span>Escape dynamic output with the documented helper for its context.</span></li>'
            . '<li>' . AdminLayout::icon('check') . '<span>Keep layout changes compatible with page, post, blog, and 404 views.</span></li>'
            . '<li>' . AdminLayout::icon('check') . '<span>Save and preview the site. If output is stale, inspect browser caching and PHP OPcache.</span></li>'
            . '</ul>';
    }

    private function guidanceCard(string $title, string $description, string $icon): string
    {
        return '<article><span>' . AdminLayout::icon($icon) . '</span><div><strong>' . $this->e($title) . '</strong><p>' . $this->e($description) . '</p></div></article>';
    }

    private function validateSource(string $source, string $type): ?string
    {
        if ($type === 'json') {
            json_decode($source, true);
            return json_last_error() === JSON_ERROR_NONE ? null : 'JSON is invalid: ' . json_last_error_msg();
        }
        if (in_array($type, ['css', 'js'], true)) {
            return null;
        }

        $tmpDir = $this->config->paths()->dataPath('tmp');
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
            return 'Unable to prepare the template syntax check workspace.';
        }

        $tmp = $tmpDir . '/template-lint-' . bin2hex(random_bytes(4)) . '.php';
        try {
            $this->files->write($tmp, $source);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }
        $php = $this->phpCliBinary();
        if ($php === null) {
            if (is_file($tmp)) {
                unlink($tmp);
            }
            return null;
        }

        $command = escapeshellarg($php) . ' -l ' . escapeshellarg($tmp) . ' 2>&1';
        $output = [];
        $code = 0;
        exec($command, $output, $code);
        if (is_file($tmp)) {
            unlink($tmp);
        }
        if ($code !== 0 && $this->isPhpRuntimeStartupNoise($output)) {
            return null;
        }
        return $code === 0 ? null : 'PHP syntax check failed: ' . implode(' ', $output);
    }

    private function phpCliBinary(): ?string
    {
        if (!function_exists('exec')) {
            return null;
        }

        $candidates = [
            PHP_BINDIR . '/php',
            dirname(PHP_BINARY) . '/php',
            PHP_BINARY,
            '/usr/bin/php',
            '/usr/local/bin/php',
        ];

        foreach ($candidates as $candidate) {
            $candidate = (string)$candidate;
            if ($candidate === '' || !is_file($candidate) || !is_executable($candidate)) {
                continue;
            }

            if ($this->isCliCandidateName(basename($candidate)) && $this->isCliPhpBinary($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isCliCandidateName(string $name): bool
    {
        return preg_match('/^php(?:[0-9]+(?:\.[0-9]+)*)?(?:\.exe)?$/i', $name) === 1;
    }

    private function isCliPhpBinary(string $candidate): bool
    {
        $command = escapeshellarg($candidate) . ' -r ' . escapeshellarg('echo PHP_SAPI;') . ' 2>&1';
        $output = [];
        $code = 0;
        exec($command, $output, $code);

        if ($code !== 0 || $output === []) {
            return false;
        }

        $sapi = strtolower(trim((string)$output[0]));
        return in_array($sapi, ['cli', 'phpdbg'], true);
    }

    private function isPhpRuntimeStartupNoise(array $output): bool
    {
        $message = strtolower(implode(' ', array_map('strval', $output)));
        if ($message === '') {
            return false;
        }

        $hasSyntaxError = str_contains($message, 'parse error')
            || str_contains($message, 'syntax error')
            || str_contains($message, 'errors parsing');
        if ($hasSyntaxError) {
            return false;
        }

        return str_contains($message, 'mpm_winnt')
            || str_contains($message, 'unable to retrieve my generation from the parent')
            || preg_match('/\bah\d{5}\b/', $message) === 1;
    }

    private function snapshot(string $theme, string $key, string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $template = $this->template($theme, $key);
        $extension = pathinfo((string)$template['file'], PATHINFO_EXTENSION) ?: 'txt';
        $target = $this->config->paths()->dataPath('versions/theme/' . $theme . '/' . $key . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $extension);
        $this->files->write($target, $this->files->read($path));
    }

    private function snapshots(string $theme, string $key): array
    {
        $dir = $this->config->paths()->dataPath('versions/theme/' . $theme . '/' . $key);
        $files = is_dir($dir) ? glob($dir . '/*') ?: [] : [];
        rsort($files);
        return array_slice(array_values(array_filter($files, 'is_file')), 0, 8);
    }

    private function snapshotPath(string $theme, string $key, string $snapshot): ?string
    {
        $safe = basename($snapshot);
        if ($safe === '' || $safe !== $snapshot) {
            return null;
        }

        $path = $this->config->paths()->dataPath('versions/theme/' . $theme . '/' . $key . '/' . $safe);
        return is_file($path) ? $path : null;
    }

    private function referencePanel(string $theme, string $key, string $path): string
    {
        $relative = str_replace($this->config->paths()->root() . '/', '', $path);
        $items = '<dl class="bp-meta-list">';
        $items .= '<div><dt>Theme</dt><dd>' . $this->e($theme) . '</dd></div>';
        $items .= '<div><dt>Template</dt><dd>' . $this->e($key) . '</dd></div>';
        $items .= '<div><dt>File</dt><dd><code>' . $this->e($relative) . '</code></dd></div>';
        $context = match ($key) {
            'email' => '$site, $name, $email, $subject, $message, $escape. Visitor fields are plain text: escape before output. Use inline styles and absolute URLs for email.',
            'block-posts', 'block-products' => '$site, $title, $block, $items, $escape. Items are published and filtered; each has url. Post items also have image_url. Escape dynamic text and attributes.',
            'block-gallery' => '$site, $title, $block, $body, $escape. Body is already sanitized gallery HTML.',
            'block-widget' => '$site, $title, $block, $widget, $body, $escape. Body is the rendered widget HTML.',
            default => str_starts_with($key, 'collection-')
                ? '$layout, $site, $title, $fields, $items, $escape. Fields and items contain only selected public values. Escape all dynamic output.'
                : '$site, $title, $page, $post, and URL/escaping helpers from the active layout.',
        };
        $items .= '<div><dt>Context</dt><dd>' . $this->e($context) . '</dd></div>';
        $items .= '</dl><p class="bp-field-help">Avoid unescaped dynamic output. Use <code>bp_esc()</code> for text, <code>bp_attr()</code> for attributes, and <code>bp_url()</code> for local URLs.</p>';
        $snapshots = $this->snapshots($theme, $key);
        if ($snapshots === []) {
            return $items . '<p class="bp-muted">No saved snapshots yet.</p>';
        }

        $items .= '<div class="bp-snapshot-list">';
        foreach ($snapshots as $snapshot) {
            $name = basename($snapshot);
            $items .= '<div class="bp-inline-form"><span>' . $this->e($name) . '</span>'
                . AdminLayout::submitButton('Restore', 'refresh', 'class="bp-button bp-button-secondary" name="snapshot" value="' . $this->e($name) . '" formaction="' . $this->e(\bp_url('/admin/theme-templates/restore')) . '" formmethod="post"')
                . '</div>';
        }
        $items .= '</div>';
        return $items;
    }

    private function authorize(): ?Response
    {
        if (in_array($this->user['role'] ?? '', ['owner', 'admin'], true)) {
            return null;
        }

        return Response::html(AdminLayout::message('Themes', 'You do not have permission to manage themes.', true), 403);
    }

    private function editorPanel(string $title, string $body, string $description): string
    {
        return '<section class="bp-editor-panel"><header><h2>' . $this->e($title) . '</h2><p>' . $this->e($description) . '</p></header>' . $body . '</section>';
    }

    private function editableFiles(string $theme): array
    {
        if (!isset($this->collectionTemplates[$theme])) {
            $manager = new ThemeManager($this->config->paths(), $this->files);
            $templates = [];
            foreach ($manager->collectionLayouts($theme) as $key => $label) {
                $templates['collection-' . $key] = ['label' => 'Collection · ' . $label, 'file' => 'partials/collections/' . $key . '.php',
                    'type' => 'php', 'description' => 'Layout for selected public collection fields and records.'];
            }
            $this->collectionTemplates[$theme] = $templates;
        }
        return self::EDITABLE_FILES + $this->collectionTemplates[$theme];
    }

    private function template(string $theme, string $key): array
    {
        $templates = $this->editableFiles($theme);
        if (!isset($templates[$key])) {
            throw new RuntimeException('Unknown theme template.');
        }

        return $templates[$key];
    }

    private function templatePath(string $theme, string $key): string
    {
        $template = $this->template($theme, $key);
        return $this->config->paths()->themePath($theme . '/' . (string)$template['file']);
    }

    private function isCreatable(string $key): bool
    {
        return isset(ThemePartial::FILES[$key]) || str_starts_with($key, 'collection-') || in_array($key, ['contact', 'theme-css', 'theme-js'], true);
    }

    private function starterSource(string $key): string
    {
        if (isset(ThemePartial::FILES[$key])) return $this->files->read(ThemePartial::bundledPath($key));
        if (str_starts_with($key, 'collection-')) {
            $source = $this->files->read(ThemePartial::bundledCollectionPath());
            return isset(\Batoi\Press\Core\CollectionView::LAYOUTS[substr($key, strlen('collection-'))])
                ? $source : substr_replace($source, "\n\$layout = 'cards';", strlen('<?php'), 0);
        }
        $bundledContact = $this->config->paths()->themePath('default/layouts/contact.php');
        if ($key === 'contact' && is_file($bundledContact)) {
            return $this->files->read($bundledContact);
        }
        return match ($key) {
            'contact' => "<?php\ndeclare(strict_types=1);\n?>\n<article class=\"bp-page bp-contact-page\">\n    <?php echo \$page['body'] ?? ''; ?>\n</article>\n",
            'theme-css' => "/* Add theme styles here. */\n",
            default => "// Add theme interactions here.\n",
        };
    }

    private function parseTarget(string $target): array
    {
        $parts = array_values(array_filter(explode('/', trim($target, '/')), static fn (string $part): bool => $part !== ''));
        if (count($parts) >= 2) {
            return [rawurldecode($parts[0]), rawurldecode($parts[1])];
        }
        return [$this->activeTheme(), rawurldecode($parts[0] ?? '')];
    }

    private function resolveTheme(?string $theme): string
    {
        $theme = $this->sanitizeSlug((string)($theme ?? ''));
        $theme = $theme !== '' ? $theme : $this->activeTheme();
        if (!$this->themeExists($theme)) {
            return $this->activeTheme();
        }
        return $theme;
    }

    private function activeTheme(): string
    {
        $theme = $this->sanitizeSlug((string)($this->config->site()['theme'] ?? 'default'));
        return $theme !== '' ? $theme : 'default';
    }

    private function themeExists(string $theme): bool
    {
        return is_dir($this->config->paths()->themePath($theme)) && is_file($this->config->paths()->themePath($theme . '/theme.json'));
    }

    private function validExplicitTheme(string $theme): bool
    {
        return $theme !== '' && $this->sanitizeSlug($theme) === $theme && $this->themeExists($theme);
    }

    private function sanitizeSlug(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug) ?: '';
        return trim($slug, '-_');
    }

    private function layout(string $title, string $body): string
    {
        return AdminLayout::render($title, $body);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
