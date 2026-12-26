<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

final class AdminAccess
{
    public const ROLES = ['owner', 'admin', 'editor', 'author', 'viewer'];

    public static function canAccess(array $user, string $path, string $method = 'GET'): bool
    {
        $role = self::role($user);
        $path = self::normalizePath($path);
        if ($path === '/admin/social-publishing') return $role === 'owner';
        if ($path === '/admin/comments') return in_array($role, ['owner', 'admin', 'editor'], true);
        if ($path === '/admin/social-publishing/publish') return in_array($role, ['owner', 'admin'], true);
        if ($path === '/admin/editor-recovery' || str_starts_with($path,'/admin/editor-recovery/')) return in_array($role,['owner','admin','editor','author'],true);
        if (in_array($path, ['/admin/themes/uif-kit','/admin/themes/delivery'],true)) return $role === 'owner';
        if (str_starts_with($path, '/admin/themes/deployments/')) return $role === 'owner';
        if ($path === '/admin/commerce' || str_starts_with($path, '/admin/commerce/')) return $role === 'owner';
        if ($path === '/admin/orders' || str_starts_with($path, '/admin/orders/')) return in_array($role, ['owner','admin'], true);
        if (($user['_commerce_active'] ?? false) && ($path === '/admin/products' || str_starts_with($path, '/admin/products/'))) return in_array($role, ['owner','admin'], true);
        if ($path === '/admin/plugins' || str_starts_with($path, '/admin/plugins/')) return $role === 'owner';
        if ($path === '/admin/security/csp') return $role === 'owner';
        if ($path === '/admin/security' || str_starts_with($path, '/admin/security/')) {
            return in_array($role, self::ROLES, true);
        }
        if ($path === '/admin/connections' || str_starts_with($path, '/admin/connections/')) {
            return $role === 'owner';
        }
        if (in_array($role, ['owner', 'admin'], true)) {
            return true;
        }

        if ($path === '/admin' || $path === '/admin/logout') {
            return true;
        }

        if ($role === 'editor') {
            return self::matches($path, [
                '/admin/pages',
                '/admin/collections',
                '/admin/proposals',
                '/admin/proposals/',
                '/admin/pages/new',
                '/admin/pages/edit/',
                '/admin/pages/save',
                '/admin/pages/preview',
                '/admin/pages/trash',
                '/admin/pages/duplicate',
                '/admin/posts',
                '/admin/posts/new',
                '/admin/posts/edit/',
                '/admin/posts/save',
                '/admin/posts/trash',
                '/admin/posts/duplicate',
                '/admin/products',
                '/admin/products/new',
                '/admin/products/edit/',
                '/admin/products/save',
                '/admin/media',
                '/admin/media/picker',
                '/admin/media/upload',
                '/admin/media/edit',
                '/admin/media/update-text',
                '/admin/media/update-metadata',
                '/admin/media/replace',
                '/admin/media/delete',
                '/admin/menus',
                '/admin/menus/save',
                '/admin/widgets',
                '/admin/widgets/save',
                '/admin/aif',
                '/admin/aif/assist',
            ]);
        }

        if ($role === 'author') {
            return self::matches($path, [
                '/admin/posts',
                '/admin/posts/new',
                '/admin/posts/edit/',
                '/admin/posts/save',
                '/admin/posts/trash',
                '/admin/posts/duplicate',
            ]);
        }

        return false;
    }

    public static function canSeeNav(array $user, string $href): bool
    {
        return self::canAccess($user, $href, 'GET');
    }

    public static function canManagePost(array $user, array $post): bool
    {
        $role = self::role($user);
        if (in_array($role, ['owner', 'admin', 'editor'], true)) {
            return true;
        }

        return $role === 'author' && self::ownsContent($user, $post);
    }

    public static function ownsContent(array $user, array $content): bool
    {
        $username = (string)($user['username'] ?? '');
        $author = (string)($content['author'] ?? '');
        return $username !== '' && $author !== '' && hash_equals($author, $username);
    }

    public static function filterManageablePosts(array $user, array $posts): array
    {
        if (in_array(self::role($user), ['owner', 'admin', 'editor'], true)) {
            return array_values($posts);
        }

        return array_values(array_filter($posts, static fn (array $post): bool => self::canManagePost($user, $post)));
    }

    public static function role(array $user): string
    {
        $role = strtolower((string)($user['role'] ?? 'viewer'));
        return in_array($role, self::ROLES, true) ? $role : 'viewer';
    }

    public static function roleSummary(): array
    {
        return [
            'owner' => 'Full installation governance and recovery access.',
            'admin' => 'Full administration except owner safeguards enforced by user lifecycle controls.',
            'editor' => 'Publishing access for pages, posts, media, menus, and AIF assist.',
            'author' => 'Post workflow access for drafting and maintaining posts.',
            'viewer' => 'Dashboard-only access for review and support.',
        ];
    }

    private static function matches(string $path, array $allowed): bool
    {
        foreach ($allowed as $rule) {
            if (str_ends_with($rule, '/')) {
                if (str_starts_with($path, rtrim($rule, '/') . '/')) {
                    return true;
                }
                continue;
            }
            if ($path === $rule) {
                return true;
            }
        }

        return false;
    }

    private static function normalizePath(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
