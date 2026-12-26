<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Security\AdminAccess;
use Batoi\Press\Security\Csrf;

final class AdminLayout
{
    private static ?Csrf $csrf = null;
    private static array $user = [];
    private static array $site = [];
    private static bool $commerce = false;

    public static function setCommerce(bool $enabled): void { self::$commerce = $enabled; }

    public static function setSite(array $site): void
    {
        self::$site = $site;
    }

    public static function setCsrf(Csrf $csrf): void
    {
        self::$csrf = $csrf;
    }

    public static function setUser(array $user): void
    {
        self::$user = $user;
    }

    public static function render(string $title, string $body, string $mainClass = 'bp-admin bp-uif-surface'): string
    {
        $body = function_exists('bp_localize_markup_urls') ? \bp_localize_markup_urls($body) : $body;
        $content = self::isAuthRoute() ? self::authShell($title, $body, $mainClass) : self::adminShell($title, $body, $mainClass);
        $collectionStyle = str_contains($body, 'class="bp-content-block bp-collection"') ? '<link rel="stylesheet" href="' . self::e(self::assetUrl('/assets/css/collections.css')) . '">' : '';
        $listScript = str_contains($body, 'data-bp-list-next')
            ? '<script src="' . self::e(self::assetUrl('/assets/js/admin-lists.js')) . '" defer></script>' : '';
        $navigation = self::isAuthRoute() ? '' : '<script src="' . self::e(self::assetUrl('/assets/js/admin-navigation.js')) . '" defer></script>';
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . self::e($title) . ' | Batoi Press</title><link rel="icon" type="image/svg+xml" href="' . self::e(self::assetUrl('/assets/img/batoi-press/press-color.svg')) . '"><link rel="apple-touch-icon" sizes="180x180" href="' . self::e(self::assetUrl('/assets/img/batoi-press/press-color-tile-180.png')) . '"><link rel="stylesheet" href="' . self::e(self::assetUrl('/assets/uif/uif.css')) . '"><link rel="stylesheet" href="' . self::e(self::assetUrl('/assets/css/style.css')) . '">' . $collectionStyle . '<script src="' . self::e(self::assetUrl('/assets/uif/uif.iife.js')) . '" defer></script><script src="' . self::e(self::assetUrl('/assets/uif/uif.js')) . '" defer></script><script src="' . self::e(self::assetUrl('/assets/js/app.js')) . '" defer></script>' . $navigation . $listScript . '</head><body class="bp-admin-body">' . $content . '</body></html>';
    }

    public static function message(string $title, string $message, bool $error = false): string
    {
        $class = $error ? 'bp-error bp-uif-danger' : 'bp-notice bp-uif-notice';
        return self::render($title, self::pageHeader($title) . '<p class="' . $class . '">' . self::e($message) . '</p>');
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function buttonLink(string $label, string $href, string $icon, bool $secondary = false, bool $newTab = false, bool $download = false): string
    {
        $class = $secondary ? 'bp-button bp-button-secondary' : 'bp-button';
        $attributes = $newTab ? ' target="_blank" rel="noopener" aria-label="' . self::e($label . ' (opens in a new tab)') . '"' : '';
        if ($download) $attributes .= ' download';
        return '<a class="' . $class . '" href="' . self::e($href) . '"' . $attributes . '>' . self::buttonIcon($icon) . '<span>' . self::e($label) . '</span></a>';
    }

    public static function submitButton(string $label, string $icon, string $attributes = ''): string
    {
        $attributes = trim($attributes);
        $attributes = $attributes !== '' ? ' ' . $attributes : '';
        return '<button type="submit"' . $attributes . '>' . self::buttonIcon($icon) . '<span>' . self::e($label) . '</span></button>';
    }

    /** Use only fixed, developer-authored button attributes. */
    public static function iconButton(string $label, string $icon, string $attributes): string
    {
        $text = self::e($label);
        return '<button type="button" ' . $attributes . ' aria-label="' . $text . '" title="' . $text . '">'
            . self::icon($icon) . '</button>';
    }

    private static function assetUrl(string $path): string
    {
        $url = \bp_url($path);
        $file = dirname(__DIR__, 2) . '/public_html/' . ltrim($path, '/');
        return is_file($file) ? $url . '?v=' . filemtime($file) : $url;
    }

    public static function pageHeader(string $title, string $description = '', string $actions = ''): string
    {
        $html = '<header class="bp-admin-page-header"><div><h1>' . self::e($title) . '</h1>';
        if ($description !== '') {
            $html .= '<p>' . self::e($description) . '</p>';
        }
        $html .= '</div>';
        if ($actions !== '') {
            $html .= '<div class="bp-admin-page-actions">' . $actions . '</div>';
        }
        return $html . '</header>';
    }

    /**
     * @param array{0:?int,1:?int}|null $coverage Measured count and total, if known.
     * @param array<string,string> $links Admin paths mapped to action labels.
     */
    public static function statCard(
        string $label, string $value, string $note = '', string $valueId = '',
        ?array $coverage = null, array $links = []
    ): string {
        $id = $valueId === '' ? '' : ' id="' . self::e($valueId) . '"';
        $html = '<div class="bp-admin-stat"><dt><span class="bp-admin-stat-icon" aria-hidden="true">'
            . self::icon(self::iconForLabel($label)) . '</span>' . self::e($label) . '</dt><dd' . $id . '>'
            . self::e($value) . '</dd>';
        if (isset($coverage[0], $coverage[1]) && is_int($coverage[0]) && is_int($coverage[1])
            && $coverage[1] > 0 && $coverage[0] >= 0 && $coverage[0] <= $coverage[1]) {
            $html .= '<dd class="bp-stat-coverage"><meter aria-label="' . self::e($label) . '" min="0" max="'
                . $coverage[1] . '" value="' . $coverage[0] . '"></meter></dd>';
        }
        if ($note !== '') {
            $html .= '<dd class="bp-stat-note">' . self::e($note) . '</dd>';
        }
        if ($links) {
            $actions = [];
            foreach ($links as $path => $text) {
                $actions[] = '<a href="' . self::e($path) . '" aria-label="' . self::e($label . ' · ' . $text) . '">' . self::e($text) . '</a>';
            }
            $html .= '<dd class="bp-workflow-links">' . implode(' · ', $actions) . '</dd>';
        }
        return $html . '</div>';
    }

    public static function section(string $title, string $body, string $description = ''): string
    {
        $html = '<section class="bp-admin-section"><header><div><h2>' . self::e($title) . '</h2>';
        if ($description !== '') {
            $html .= '<p>' . self::e($description) . '</p>';
        }
        $html .= '</div></header>' . $body . '</section>';
        return $html;
    }

    private static function adminShell(string $title, string $body, string $mainClass): string
    {
        $siteName = self::siteName();
        $updates = AdminAccess::canSeeNav(self::$user, '/admin/updates') ? self::buttonLink('Updates', \bp_url('/admin/updates'), 'refresh', true) : '';
        $finder = '<button type="button" class="bp-admin-command" data-bp-find-open aria-haspopup="dialog" aria-keyshortcuts="Control+k Meta+k" hidden>'
            . self::icon('search') . 'Find in Admin<kbd>Ctrl K</kbd></button>';
        return '<a class="bp-skip-link" href="#bp-admin-content">Skip to content</a>'
            . '<div class="bp-admin-shell"><aside class="bp-admin-sidebar" id="bp-admin-navigation">'
            . '<div class="bp-sidebar-head"><a class="bp-admin-brand" href="' . self::e(\bp_url('/admin')) . '">'
            . self::brandMark() . '<div><span>Batoi Press</span><small>' . self::e($siteName === 'Batoi Press' ? 'Admin console' : $siteName) . '</small></div></a>'
            . '<button type="button" class="bp-shell-control" data-bp-admin-nav-close aria-label="Close menu" hidden>' . self::icon('close') . '</button></div>'
            . self::navigation() . '</aside>'
            . '<div data-bp-nav-backdrop aria-hidden="true" hidden></div>'
            . '<div class="bp-admin-workspace"><header class="bp-admin-topbar">'
            . '<button type="button" class="bp-shell-control" data-bp-admin-nav-toggle aria-label="Menu" aria-controls="bp-admin-navigation" aria-expanded="false" hidden>' . self::icon('menu') . '</button>'
            . '<button type="button" class="bp-shell-control" data-bp-sidebar-toggle aria-controls="bp-admin-navigation" aria-expanded="true" aria-label="Collapse sidebar" hidden>'
            . self::icon('sidebar-collapse') . self::icon('sidebar-expand') . '</button>'
            . $finder . '<nav aria-label="Admin actions">' . self::buttonLink('View site', \bp_url('/'), 'external-link', true, newTab: true)
            . $updates . self::accountMenu() . '</nav></header><main id="bp-admin-content" tabindex="-1" class="' . self::e($mainClass) . '">'
            . $body . '</main></div></div>' . self::finder();
    }

    private static function accountMenu(): string
    {
        $name = trim((string)(self::$user['username'] ?? '')) ?: 'Account';
        $role = ucfirst(AdminAccess::role(self::$user));
        $identity = '<span class="bp-account-name">' . self::e($name) . '<small>' . self::e($role) . '</small></span>';
        $security = AdminAccess::canSeeNav(self::$user, '/admin/security')
            ? self::buttonLink('Account security', \bp_url('/admin/security'), 'shield', true) : '';
        $logout = self::$csrf === null ? '' : '<form method="post" action="' . self::e(\bp_url('/admin/logout')) . '" class="bp-topbar-logout">'
            . self::$csrf->field() . self::submitButton('Log Out', 'logout', 'class="bp-button bp-button-secondary bp-button-danger"') . '</form>';
        return '<details class="bp-account" data-bp-account><summary aria-label="Account for ' . self::e($name . ', ' . $role) . '">'
            . '<span class="bp-account-avatar" aria-hidden="true">' . self::e(self::initials($name)) . '</span>'
            . $identity . self::icon('chevron-down') . '</summary><div class="bp-account-panel">'
            . $identity . $security . $logout . '</div></details>';
    }

    private static function finder(): string
    {
        $html = '<dialog class="bp-finder" aria-label="Find in Admin"><div class="bp-finder-head">'
            . self::icon('search') . '<input type="search" maxlength="150" autocomplete="off" aria-label="Find a task or search content" placeholder="Find a task or search content" autofocus>'
            . '<button type="button" class="bp-button bp-button-secondary" data-bp-find-close>Close</button></div>'
            . '<div class="bp-finder-results"><nav aria-label="Tasks">';
        $tasks = [
            '/admin/pages/new' => ['Create Page', 'file-plus'], '/admin/posts/new' => ['Create Post', 'edit'],
            '/admin/media?upload=1' => ['Upload Media', 'upload'], '/admin/posts/archive-layouts' => ['Post archive layouts', 'archive'],
            '/admin/themes/customize?theme=' . rawurlencode((string)(self::$site['theme'] ?? 'default')) => ['Customize active theme', 'paintbrush'],
            '/admin/settings#settings-appearance' => ['Appearance and fonts', 'settings'],
            '/admin/settings#settings-branding' => ['Logo and favicon', 'image'],
            '/admin/settings#settings-localization' => ['Date, time and language', 'clock'],
            '/admin/settings#settings-mail-and-integrations' => ['Mail and integrations', 'mail'],
        ];
        foreach ($tasks as $href => [$label, $icon]) {
            if (AdminAccess::canSeeNav(self::$user, (string)parse_url($href, PHP_URL_PATH))) {
                $html .= '<a href="' . self::e(\bp_url($href)) . '">' . self::icon($icon) . self::e($label) . '</a>';
            }
        }
        $html .= '</nav><nav data-bp-find-sections aria-label="Admin sections"></nav><nav aria-label="Search content">';
        foreach (['pages' => 'Pages', 'posts' => 'Posts', 'media' => 'Media'] as $id => $name) {
            $href = '/admin/' . $id;
            if (AdminAccess::canSeeNav(self::$user, $href)) {
                $html .= '<a hidden data-bp-find-content="' . $name . '" href="' . self::e(\bp_url($href)) . '"></a>';
            }
        }
        return $html . '</nav></div><p role="status"></p></dialog>';
    }

    private static function authShell(string $title, string $body, string $mainClass): string
    {
        return '<main class="bp-admin-auth"><section class="' . self::e($mainClass) . '"><div class="bp-admin-brand bp-admin-auth-brand">' . self::brandMark() . '<div><span>Batoi Press</span><small>' . self::e($title) . '</small></div></div>' . $body . '</section></main>';
    }

    private static function brandMark(): string
    {
        return '<span class="bp-admin-brand-mark"><img src="' . self::e(self::assetUrl('/assets/img/batoi-press/press-color.svg')) . '" alt="" aria-hidden="true"></span>';
    }

    private static function navigation(): string
    {
        $html = '<nav class="bp-admin-sidebar-nav" aria-label="Admin navigation">';
        foreach (self::navGroups() as $group => $items) {
            $links = '';
            foreach ($items as $href => [$label, $icon]) {
                if (!AdminAccess::canSeeNav(self::$user, $href)) {
                    continue;
                }
                $active = self::isActive($href) ? ' aria-current="page" class="is-active"' : '';
                $links .= '<a href="' . self::e(\bp_url($href)) . '"' . $active . '><span class="bp-nav-icon">'
                    . self::icon($icon) . '</span><span class="bp-nav-label">' . self::e($label) . '</span></a>';
            }
            if ($links !== '') {
                $html .= $group === '' ? $links : '<section><h2>' . self::e($group) . '</h2>' . $links . '</section>';
            }
        }
        return $html . '</nav>';
    }

    private static function navGroups(): array
    {
        $commerce = ['/admin/products' => ['Products', 'package']];
        if (self::$commerce) $commerce['/admin/orders'] = ['Orders', 'cart'];
        $commerce['/admin/commerce'] = ['Commerce', 'store'];

        return [
            '' => ['/admin' => ['Dashboard', 'layout-dashboard']],
            'Content' => [
                '/admin/pages' => ['Pages', 'web-page'],
                '/admin/posts' => ['Posts', 'edit'],
                '/admin/media' => ['Media', 'media-library'],
                '/admin/collections' => ['Collections', 'collection'],
                '/admin/forms' => ['Forms', 'form-template'],
                '/admin/comments' => ['Comments', 'message-square'],
                '/admin/proposals' => ['Proposed changes', 'review-changes'],
            ],
            'Appearance' => [
                '/admin/themes' => ['Themes', 'paintbrush'],
                '/admin/menus' => ['Menus', 'list'],
                '/admin/widgets' => ['Widgets', 'grid'],
            ],
            'Store' => $commerce,
            'Site' => [
                '/admin/settings' => ['Settings', 'settings'],
                '/admin/plugins' => ['Plugins', 'puzzle'],
                '/admin/connections' => ['Connections', 'link'],
                '/admin/social-publishing' => ['Social Publishing', 'share-2'],
                '/admin/aif' => ['Batoi AIF', 'spark'],
            ],
            'Administration' => [
                '/admin/users' => ['Users', 'users'],
                '/admin/security' => ['Security', 'shield'],
                '/admin/updates' => ['Updates', 'refresh'],
                '/admin/backups' => ['Backups & Recovery', 'file-archive'],
                '/admin/cache' => ['Cache', 'cache'],
                '/admin/health' => ['Hosting Health', 'activity'],
                '/admin/export-static' => ['Static Export', 'document-export'],
                '/admin/audit' => ['Audit Log', 'audit-log'],
            ],
        ];
    }

    private static function isActive(string $href): bool
    {
        $path = self::currentPath();
        if ($href === '/admin') {
            return $path === '/admin';
        }

        foreach (self::activePaths($href) as $activePath) {
            if ($path === $activePath || str_starts_with($path, $activePath . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function activePaths(string $href): array
    {
        return match ($href) {
            '/admin/themes' => ['/admin/themes', '/admin/theme-templates'],
            default => [$href],
        };
    }

    private static function currentPath(): string
    {
        $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $base = function_exists('bp_base_path') ? \bp_base_path() : '';
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    private static function isAuthRoute(): bool
    {
        return in_array(self::currentPath(), ['/admin/login', '/admin/login/mfa', '/admin/forgot-password'], true);
    }

    private static function siteName(): string
    {
        return trim((string)(self::$site['name'] ?? '')) ?: 'Batoi Press';
    }

    private static function initials(string $label): string
    {
        preg_match_all('/(?:^|[\s._@-])([\p{L}\p{N}])/u', $label, $matches);
        $initials = implode('', array_slice($matches[1], 0, 2));
        return $initials !== '' ? strtoupper($initials) : 'BP';
    }

    public static function icon(string $name): string
    {
        if ($name === 'arrow-right') $name = 'next';
        // UIF mounts these decorative icons alongside visible text. Critical controls
        // and dynamically loaded table rows use the inline SVGs below.
        if (in_array($name, [
            'layout-dashboard', 'web-page', 'media-library', 'collection', 'form-template', 'message-square',
            'review-changes', 'paintbrush', 'list', 'grid', 'package', 'cart', 'store', 'puzzle', 'share-2',
            'key', 'power', 'ban', 'history', 'panel-top', 'send', 'clock', 'timer', 'folder', 'server',
            'check-circle', 'briefcase', 'git-branch', 'map', 'file-archive', 'clipboard-check',
            'cache', 'activity', 'document-export', 'audit-log', 'file-plus', 'archive', 'mail', 'draft',
        ], true)) {
            return '<span class="bp-uif-icon" data-uif-icon="' . self::e($name) . '" aria-hidden="true"></span>';
        }
        $paths = [
            'up' => '<path d="M12 20V4m-7 7 7-7 7 7"></path>',
            'down' => '<path d="M12 4v16m-7-7 7 7 7-7"></path>',
            'grip' => '<path d="M9 5h.01M15 5h.01M9 12h.01M15 12h.01M9 19h.01M15 19h.01" stroke-width="3"></path>',
            'sidebar-collapse' => '<rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M9 4v16m8-11-3 3 3 3"></path>',
            'sidebar-expand' => '<rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M9 4v16m5-11 3 3-3 3"></path>',
            'close' => '<path d="M6 6l12 12M6 18 18 6"></path>',
            'chevron-down' => '<path d="m6 9 6 6 6-6"></path>',
            'external-link' => '<path d="M14 4h6v6m0-6L10 14M10 5H5a1 1 0 0 0-1 1v13a1 1 0 0 0 1 1h13a1 1 0 0 0 1-1v-5"></path>',
            'eye' => '<path d="M2 12q10-16 20 0-10 16-20 0z"></path><circle cx="12" cy="12" r="3"></circle>',
            'filter' => '<path d="M3 5h18l-7 8v6l-4 2v-8z"></path>',
            'next' => '<path d="M5 12h14M12 5l7 7-7 7"></path>',
            'search' => '<circle cx="10.5" cy="10.5" r="6.5"></circle><path d="m16 16 5 5"></path>',
            'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1.5"></rect><rect x="14" y="3" width="7" height="7" rx="1.5"></rect><rect x="3" y="14" width="7" height="7" rx="1.5"></rect><rect x="14" y="14" width="7" height="7" rx="1.5"></rect>',
            'file' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path><path d="M8 13h8"></path><path d="M8 17h5"></path>',
            'edit' => '<path d="M4 20h4l11-11a2.8 2.8 0 0 0-4-4L4 16z"></path><path d="M13.5 6.5l4 4"></path>',
            'image' => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><circle cx="8" cy="10" r="1.5"></circle><path d="M21 16l-5-5L5 19"></path>',
            'menu' => '<path d="M4 6h16"></path><path d="M4 12h16"></path><path d="M4 18h16"></path>',
            'settings' => '<circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.1 2.1-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6V21h-3v-.7a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L6.6 17l.1-.1A1.7 1.7 0 0 0 7 15a1.7 1.7 0 0 0-1.6-1H5v-3h.4A1.7 1.7 0 0 0 7 10a1.7 1.7 0 0 0-.3-1.9l-.1-.1 2.1-2.1.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.6V4h3v.7a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 8l-.1.1A1.7 1.7 0 0 0 19.4 10a1.7 1.7 0 0 0 1.6 1h.4v3H21a1.7 1.7 0 0 0-1.6 1z"></path>',
            'download' => '<path d="M12 3v12"></path><path d="M7 10l5 5 5-5"></path><path d="M5 21h14"></path>',
            'play' => '<circle cx="12" cy="12" r="9"></circle><path d="M10 8l6 4-6 4z"></path>',
            'database' => '<ellipse cx="12" cy="5" rx="7" ry="3"></ellipse><path d="M5 5v6c0 1.7 3.1 3 7 3s7-1.3 7-3V5"></path><path d="M5 11v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6"></path>',
            'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"></path><circle cx="9.5" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.9"></path><path d="M16 3.1a4 4 0 0 1 0 7.8"></path>',
            'refresh' => '<path d="M20 12a8 8 0 0 1-13.7 5.7"></path><path d="M4 12A8 8 0 0 1 17.7 6.3"></path><path d="M7 18H4v3"></path><path d="M17 6h3V3"></path>',
            'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><path d="M9 12l2 2 4-5"></path>',
            'spark' => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"></path><path d="M19 16l.8 2.2L22 19l-2.2.8L19 22l-.8-2.2L16 19l2.2-.8z"></path>',
            'chart' => '<path d="M4 19V5"></path><path d="M4 19h16"></path><rect x="7" y="12" width="2.8" height="4"></rect><rect x="11" y="8" width="2.8" height="8"></rect><rect x="15" y="10" width="2.8" height="6"></rect>',
            'site' => '<circle cx="12" cy="12" r="9"></circle><path d="M3 12h18"></path><path d="M12 3c2.4 2.6 3.5 5.6 3.5 9S14.4 18.4 12 21c-2.4-2.6-3.5-5.6-3.5-9S9.6 5.6 12 3z"></path>',
            'plus' => '<path d="M12 5v14"></path><path d="M5 12h14"></path>',
            'back' => '<path d="M19 12H5"></path><path d="M12 19l-7-7 7-7"></path>',
            'save' => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><path d="M17 21v-8H7v8"></path><path d="M7 3v5h8"></path>',
            'logout' => '<path d="M10 17l5-5-5-5"></path><path d="M15 12H3"></path><path d="M21 3v18"></path>',
            'upload' => '<path d="M12 16V4"></path><path d="M7 9l5-5 5 5"></path><path d="M5 20h14"></path>',
            'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"></rect><path d="M15 9V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h3"></path>',
            'link' => '<path d="M10 13a5 5 0 0 0 7.1.1l2-2a5 5 0 0 0-7.1-7.1l-1.1 1.1"></path><path d="M14 11a5 5 0 0 0-7.1-.1l-2 2A5 5 0 0 0 12 20l1.1-1.1"></path>',
            'delete' => '<path d="M4 7h16"></path><path d="M10 11v6"></path><path d="M14 11v6"></path><path d="M6 7l1 14h10l1-14"></path><path d="M9 7V4h6v3"></path>',
            'check' => '<path d="M20 6L9 17l-5-5"></path>',
            'code' => '<path d="M8 9l-4 3 4 3"></path><path d="M16 9l4 3-4 3"></path><path d="M14 5l-4 14"></path>',
        ];
        $body = $paths[$name] ?? $paths['dashboard'];
        return '<svg class="uif-icon bp-svg-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $body . '</svg>';
    }

    private static function buttonIcon(string $name): string
    {
        return '<span class="bp-button-icon">' . self::icon($name) . '</span>';
    }

    private static function iconForLabel(string $label): string
    {
        return match (strtolower($label)) {
            'home page', 'published pages' => 'web-page',
            'published posts', 'my published posts' => 'edit',
            'drafts' => 'draft',
            'awaiting review' => 'review-changes',
            'items' => 'list',
            'parents' => 'git-branch',
            'mega menus' => 'grid',
            'eligible for cleanup', 'revision', 'retention minimum' => 'history',
            'unexpired tokens', 'two-factor authentication' => 'key',
            'revoked or expired', 'non-success outcomes' => 'ban',
            'oauth provider' => 'link',
            'write tools' => 'settings',
            'enabled' => 'power',
            'free space', 'provider' => 'server',
            'available' => 'check-circle',
            'workspace required' => 'briefcase',
            'idle timeout' => 'timer',
            'absolute timeout' => 'clock',
            'csp mode', 'runtime blockers' => 'shield',
            'current version', 'latest version' => 'refresh',
            'stable manifest', 'stable manifest version' => 'file',
            'cache entries' => 'cache',
            'directory status' => 'folder',
            'backup storage', 'storage path', 'export storage' => 'database',
            'content coverage' => 'clipboard-check',
            'public response checks' => 'activity',
            'local sitemap' => 'map',
            'structured data' => 'code',
            'media files' => 'media-library',
            'backups', 'zip support', 'package' => 'file-archive',
            'size' => 'database',
            'matching events' => 'audit-log',
            'actors' => 'users',
            default => 'chart',
        };
    }
}
