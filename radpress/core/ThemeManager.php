<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Security\CspManager;
use RuntimeException;

final class ThemeManager
{
    private const REQUIRED_LAYOUTS = [
        'layouts/base.php',
        'layouts/page.php',
        'layouts/post.php',
        'layouts/blog.php',
        'layouts/archive.php',
        'layouts/404.php',
    ];

    public function __construct(
        private readonly Paths $paths,
        private readonly FileStore $files = new FileStore()
    ) {
    }

    public function activeSlug(array $site): string
    {
        $slug = $this->sanitizeSlug((string)($site['theme'] ?? 'default'));
        return $slug !== '' && $this->exists($slug) ? $slug : 'default';
    }

    /** An installed, inactive candidate can wait for consent. Live changes cannot. */
    public function requirePolicy(string $slug, ?string $directory = null, array $overrides = [], bool $inactive = false): void
    {
        if ($slug === '' || $this->sanitizeSlug($slug) !== $slug) throw new RuntimeException('Invalid theme selection.');
        $report = (new CspManager($this->paths))->preflight($slug, $directory, $overrides);
        if ($report['blocked']) {
            throw new RuntimeException('Theme security check failed. ' . implode(' ', array_slice($report['blocked'], 0, 3)), 409);
        }
        if (!$report['ok'] && (!$inactive || !$report['pending'])) {
            throw new RuntimeException('Review this theme in Security before continuing. ' . implode(' ', array_slice($report['errors'], 0, 3)), 409);
        }
    }

    /** Serialize edits, local package replacements and switches, including the preflight. */
    public function change(callable $operation): mixed
    {
        $lock = $this->publicationLock(LOCK_EX);
        if (!$lock) throw new RuntimeException('Cannot lock the theme. Try again in a moment.');
        try {
            $this->recoverLocked();
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    /** Render and compose the response against one complete publication. */
    public function whilePublished(callable $render): Response
    {
        $lock = $this->publicationLock(LOCK_SH);
        if ($lock) {
            try {
                $journal = $this->paths->dataPath('locks/theme-publication.json');
                if (is_file($journal) || is_link($journal)) {
                    try {
                        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException();
                        $this->recoverLocked();
                        if (!flock($lock, LOCK_SH)) throw new RuntimeException();
                    } catch (RuntimeException) {
                        return self::unavailable();
                    }
                }
                return $render();
            } finally {
                fclose($lock);
            }
        }
        return self::unavailable();
    }

    private static function unavailable(): Response
    {
        return Response::html('Theme update in progress.', 503)->withHeader('Retry-After', '10')->withHeader('Cache-Control', 'no-store');
    }

    private function publicationLock(int $mode): mixed
    {
        $dir = $this->paths->dataPath('locks');
        $path = $dir . '/theme-publication.lock';
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($path)) {
            return false;
        }
        $lock = @fopen($path, 'c');
        if (!$lock) return false;
        // Never wait indefinitely while another request holds a PHP session lock.
        for ($i = 0; $i < 50; $i++) {
            if (flock($lock, $mode | LOCK_NB)) return $lock;
            usleep(20000);
        }
        fclose($lock);
        return false;
    }

    public function recoverPublication(): void
    {
        $this->change(static fn() => null);
    }

    /** Same-path replacements may still be compiled in hosts with OPcache timestamp checks disabled. */
    public function refreshPackage(string $slug): void
    {
        if (function_exists('opcache_invalidate')) {
            $directory = $this->paths->themePath($this->sanitizeSlug($slug));
            foreach (['layouts', 'partials', 'partials/blocks'] as $folder) {
                if (is_link($directory . '/' . $folder)) continue;
                foreach (glob($directory . '/' . $folder . '/*.php') ?: [] as $file) {
                    if (!is_link($file) && is_file($file)) @opcache_invalidate($file, true);
                }
            }
        }
        (new CspManager($this->paths))->invalidate();
    }

    /** A process may stop between the two directory renames in a ZIP upgrade.
     * A present target is either the intact original or the preflighted replacement. */
    private function recoverLocked(): void
    {
        $journal = $this->paths->dataPath('locks/theme-publication.json');
        if (is_link($journal)) throw new RuntimeException('Linked theme journal.');
        if (!is_file($journal)) return;
        $record = $this->files->readJson($journal);
        $slug = $record['slug'] ?? null;
        $token = $record['token'] ?? null;
        if (!is_string($slug) || !$slug || $this->sanitizeSlug($slug) !== $slug
            || !is_string($token) || !preg_match('/^[a-f0-9]{16}$/D', $token)) {
            throw new RuntimeException('Invalid theme recovery record.');
        }
        $target = $this->paths->themePath($slug);
        $rollback = $this->paths->themePath('.rollback-' . $slug . '-' . $token);
        if (is_link($target) || is_link($rollback)
            || (!file_exists($target) && (!is_dir($rollback) || !rename($rollback, $target)))
            || !is_file($target . '/theme.json')) {
            throw new RuntimeException('Cannot recover the interrupted theme update.');
        }
        $this->refreshPackage($slug);
        if (!unlink($journal)) throw new RuntimeException('Cannot complete theme recovery.');
    }

    public function exists(string $slug): bool
    {
        $slug = $this->sanitizeSlug($slug);
        return $slug !== ''
            && is_dir($this->paths->themePath($slug))
            && is_file($this->paths->themePath($slug . '/theme.json'));
    }

    public function manifest(string $slug): array
    {
        $slug = $this->sanitizeSlug($slug);
        if ($slug === '' || !$this->exists($slug)) {
            throw new RuntimeException('Theme not found.');
        }

        $raw = $this->files->readJson($this->paths->themePath($slug . '/theme.json'));
        return $this->normalizeManifest($slug, $raw);
    }

    public function normalizeManifest(string $slug, array $raw): array
    {
        $slug = $this->sanitizeSlug((string)($raw['slug'] ?? $slug));
        if ($slug === '') {
            throw new RuntimeException('Theme manifest has an invalid slug.');
        }

        $schema = (int)($raw['schema'] ?? 1);
        if ($schema !== 1) {
            throw new RuntimeException('Unsupported theme manifest schema.');
        }

        $name = trim((string)($raw['name'] ?? ''));
        $version = trim((string)($raw['version'] ?? ''));
        $author = trim((string)($raw['author'] ?? ''));
        if ($name === '' || $version === '' || $author === '') {
            throw new RuntimeException('Theme manifest requires name, version, and author.');
        }
        if (preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][0-9A-Za-z.-]+)?$/', $version) !== 1) {
            throw new RuntimeException('Theme manifest version must use semantic version syntax.');
        }

        $supports = array_values(array_unique(array_filter(array_map(
            static fn(mixed $value): string => strtolower(trim((string)$value)),
            (array)($raw['supports'] ?? [])
        ), static fn(string $value): bool => preg_match('/^[a-z][a-z0-9_-]*$/', $value) === 1)));

        $assets = (array)($raw['assets'] ?? []);
        $contract = $raw['contract'] ?? '1.0.0';
        if ($contract !== '1.0.0') throw new RuntimeException('Unsupported theme contract version.');
        $compatibility = $raw['compatibility'] ?? [];
        if (!is_array($compatibility) || array_diff(array_keys($compatibility), ['php','press']) !== []) throw new RuntimeException('Invalid theme compatibility declarations.');
        foreach ($compatibility as $range) {
            if (!is_array($range) || !is_string($range['min'] ?? null) || !is_string($range['max_exclusive'] ?? null) || !preg_match('/^\d+\.\d+\.\d+$/D',$range['min']) || !preg_match('/^\d+\.\d+\.\d+$/D',$range['max_exclusive']) || version_compare($range['min'],$range['max_exclusive'],'>=')) throw new RuntimeException('Invalid theme compatibility bounds.');
        }
        $tokens = $raw['tokens'] ?? [];
        if (!is_array($tokens) || array_diff(array_keys($tokens), ['light','dark']) !== []) throw new RuntimeException('Invalid theme token modes.');
        foreach ($tokens as $mode => $palette) {
            if (!is_array($palette) || array_diff(array_keys($palette), array_keys(Appearance::LABELS)) !== []) throw new RuntimeException('Unknown theme color token.');
            foreach ($palette as $color) if (!is_string($color) || !preg_match('/^#[0-9a-f]{6}$/iD',$color)) throw new RuntimeException('Theme colors must use six-digit hex values.');
        }
        $partials = $raw['partials'] ?? [];
        if (!is_array($partials) || !array_is_list($partials) || count(array_filter($partials,'is_string')) !== count($partials) || array_diff($partials,array_keys(ThemePartial::FILES)) !== []) throw new RuntimeException('Unknown theme partial contract.');
        return [
            'schema' => 1,
            'contract'=>$contract, 'compatibility'=>$compatibility, 'tokens'=>$tokens, 'partials'=>$partials,
            'slug' => $slug,
            'name' => $name,
            'version' => $version,
            'author' => $author,
            'supports' => $supports,
            'menu_locations' => $this->normalizeMenuLocations((array)($raw['menu_locations'] ?? [])),
            'page_templates' => $this->normalizePageTemplates((array)($raw['page_templates'] ?? [])),
            'collection_layouts' => $this->normalizeCollectionLayouts($raw['collection_layouts'] ?? []),
            'content_data_attributes' => SafeHtml::normalizeThemeAttributes(
                array_key_exists('content_data_attributes', $raw) ? $raw['content_data_attributes'] : []
            ),
            'assets' => [
                'styles' => $this->normalizeEntries((array)($assets['styles'] ?? []), 'style'),
                'scripts' => $this->normalizeEntries((array)($assets['scripts'] ?? []), 'script'),
            ],
        ];
    }

    /** Validate a replacement manifest or staged tree using exactly the installed theme checks. */
    public function validate(string $slug, ?string $directory = null, ?array $candidate = null): array
    {
        $errors = [];
        try {
            if ($directory !== null) $candidate ??= $this->files->readJson($directory . '/theme.json');
            $manifest = $candidate === null ? $this->manifest($slug) : $this->normalizeManifest($slug, $candidate);
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'errors' => [$exception->getMessage()], 'manifest' => null];
        }

        $directory ??= $this->paths->themePath($this->sanitizeSlug($slug));
        foreach (self::REQUIRED_LAYOUTS as $layout) {
            if (!is_file($directory . '/' . $layout)) {
                $errors[] = 'Missing required file: ' . $layout;
            }
        }
        $update = $this->paths->configPath('update.json');
        if (!is_file($update)) $update = dirname(__DIR__) . '/config/update.json';
        $press = is_file($update) ? ($this->files->readJson($update)['current_version'] ?? '') : '';
        foreach ($manifest['compatibility'] as $runtime => $range) {
            $version = $runtime === 'php' ? PHP_VERSION : $press;
            if (!is_string($version) || $version === '' || version_compare($version,$range['min'],'<') || version_compare($version,$range['max_exclusive'],'>=')) $errors[] = strtoupper($runtime) . ' requires >= ' . $range['min'] . ' and < ' . $range['max_exclusive'];
        }
        foreach ($manifest['partials'] as $key) if (!is_file($directory . '/' . ThemePartial::FILES[$key])) $errors[] = 'Missing declared theme partial: ' . ThemePartial::FILES[$key];
        foreach (['styles', 'scripts'] as $group) {
            foreach ($manifest['assets'][$group] as $entry) {
                if ($this->assetAt($directory . '/assets', (string)$entry['file']) === null) {
                    $errors[] = 'Missing declared theme asset: assets/' . (string)$entry['file'];
                }
            }
        }
        foreach ((array)$manifest['page_templates'] as $template) {
            $layout = (string)($template['layout'] ?? '');
            if (!is_file($directory . '/layouts/' . $layout . '.php')) {
                $errors[] = 'Missing declared page template: layouts/' . $layout . '.php';
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'manifest' => $manifest];
    }

    public function context(string $slug): array
    {
        $validation = $this->validate($slug);
        $manifest = is_array($validation['manifest'] ?? null) ? $validation['manifest'] : [
            'schema' => 1,
            'slug' => $slug,
            'name' => ucfirst($slug),
            'version' => '0.0.0',
            'author' => 'Unknown',
            'supports' => [],
            'menu_locations' => $this->normalizeMenuLocations([]),
            'page_templates' => $this->normalizePageTemplates([]),
            'assets' => ['styles' => [], 'scripts' => []],
        ];
        return $manifest + ['valid' => (bool)$validation['ok'], 'errors' => (array)$validation['errors']];
    }

    public function pageTemplates(string $slug): array
    {
        try {
            return (array)($this->manifest($slug)['page_templates'] ?? $this->normalizePageTemplates([]));
        } catch (RuntimeException) {
            return $this->normalizePageTemplates([]);
        }
    }

    public function collectionLayouts(string $slug): array
    {
        try { return ($this->manifest($slug)['collection_layouts'] ?? []) + CollectionView::LAYOUTS; }
        catch (RuntimeException) { return CollectionView::LAYOUTS; }
    }

    private function normalizeCollectionLayouts(mixed $layouts): array
    {
        if (!is_array($layouts) || count($layouts) > 24) throw new RuntimeException('Invalid collection layout declarations.');
        foreach ($layouts as $key => $label) {
            if (!is_string($key) || !\Batoi\Press\Content\CollectionSchema::key($key) || !is_string($label) || trim($label) === '' || strlen($label) > 100) {
                throw new RuntimeException('Invalid collection layout declaration.');
            }
        }
        return $layouts;
    }

    public function menuLocations(string $slug): array
    {
        try {
            return (array)($this->manifest($slug)['menu_locations'] ?? $this->normalizeMenuLocations([]));
        } catch (RuntimeException) {
            return $this->normalizeMenuLocations([]);
        }
    }

    private function normalizeMenuLocations(array $locations): array
    {
        $normalized = [];
        foreach ($locations as $key => $label) {
            $key = strtolower(trim((string)$key));
            $label = trim((string)$label);
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $key) === 1 && $label !== '') {
                $normalized[$key] = substr($label, 0, 80);
            }
        }
        return $normalized !== [] ? $normalized : ['primary' => 'Primary navigation'];
    }

    public function resolvePageLayout(string $slug, string $template): string
    {
        $templates = $this->pageTemplates($slug);
        $template = strtolower(trim($template));
        $selected = $templates[$template] ?? $templates['page'];
        $layout = (string)($selected['layout'] ?? 'page');
        return is_file($this->paths->themePath($slug . '/layouts/' . $layout . '.php')) ? $layout : 'page';
    }

    public function resolveAsset(string $slug, string $relative): ?string
    {
        $slug = $this->sanitizeSlug($slug);
        return $slug === '' ? null : $this->assetAt($this->paths->themePath($slug . '/assets'), $relative);
    }

    private function assetAt(string $root, string $relative): ?string
    {
        try {
            $relative = AssetManager::validateRelativePath($relative);
        } catch (RuntimeException) {
            return null;
        }
        $file = $root . '/' . $relative;
        if (!is_file($file)) {
            return null;
        }
        $realRoot = realpath($root);
        $realFile = realpath($file);
        return $realRoot !== false && $realFile !== false && str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR)
            ? $realFile
            : null;
    }

    private function normalizePageTemplates(array $templates): array
    {
        $normalized = [
            'page' => ['label' => 'Standard Page', 'layout' => 'page'],
        ];
        foreach ($templates as $key => $definition) {
            $key = strtolower(trim((string)$key));
            if (preg_match('/^[a-z][a-z0-9_-]*$/', $key) !== 1) {
                continue;
            }
            $definition = is_array($definition) ? $definition : ['label' => (string)$definition];
            $layout = strtolower(trim((string)($definition['layout'] ?? $key)));
            if (preg_match('/^[a-z][a-z0-9_-]*$/', $layout) !== 1) {
                continue;
            }
            $label = trim((string)($definition['label'] ?? ucwords(str_replace(['-', '_'], ' ', $key))));
            $normalized[$key] = [
                'label' => $label !== '' ? $label : ucfirst($key),
                'layout' => $layout,
            ];
        }
        return $normalized;
    }

    public function assetUrl(string $slug, string $relative, bool $localized = true): string
    {
        $relative = AssetManager::validateRelativePath($relative);
        $url = '/theme-assets/' . rawurlencode($this->sanitizeSlug($slug)) . '/'
            . implode('/', array_map('rawurlencode', explode('/', $relative)));
        try {
            $version = (string)($this->manifest($slug)['version'] ?? '');
            if ($version !== '') {
                $url .= '?v=' . rawurlencode($version);
                $file = $this->resolveAsset($slug, $relative);
                if ($file !== null) {
                    $hash = hash_file('sha256', $file);
                    if ($hash !== false) $url .= '&h=' . substr($hash, 0, 16);
                }
            }
        } catch (RuntimeException) {
            // Invalid themes retain an unversioned URL and fail normal validation.
        }
        return $localized && function_exists('bp_url') ? \bp_url($url) : $url;
    }

    public function tags(string $slug, string $position, bool $localized = true): string
    {
        $context = $this->context($slug);
        if (!($context['valid'] ?? false)) {
            return '';
        }

        $html = '';
        if ($position === 'head') {
            foreach ((array)$context['assets']['styles'] as $entry) {
                $media = (string)($entry['media'] ?? '');
                $html .= '<link rel="stylesheet" href="' . htmlspecialchars($this->assetUrl($slug, (string)$entry['file'], $localized), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'
                    . ($media !== '' ? ' media="' . htmlspecialchars($media, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '') . '>' . "\n";
            }
            return $html;
        }

        foreach ((array)$context['assets']['scripts'] as $entry) {
            $html .= '<script src="' . htmlspecialchars($this->assetUrl($slug, (string)$entry['file'], $localized), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"'
                . (($entry['module'] ?? false) ? ' type="module"' : '')
                . (($entry['defer'] ?? false) ? ' defer' : '')
                . (($entry['async'] ?? false) ? ' async' : '') . '></script>' . "\n";
        }
        return $html;
    }

    public function assetFiles(string $slug): array
    {
        $root = $this->paths->themePath($this->sanitizeSlug($slug) . '/assets');
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $relative = ltrim(substr($file->getPathname(), strlen($root)), '/');
            $files[$relative] = $file->getPathname();
        }
        ksort($files, SORT_NATURAL | SORT_FLAG_CASE);
        return $files;
    }

    public function sanitizeSlug(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug) ?: '';
        return trim($slug, '-_');
    }

    private function normalizeEntries(array $entries, string $type): array
    {
        $normalized = [];
        foreach ($entries as $entry) {
            $entry = is_string($entry) ? ['file' => $entry] : (is_array($entry) ? $entry : []);
            $file = AssetManager::validateRelativePath((string)($entry['file'] ?? ''));
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (($type === 'style' && $extension !== 'css') || ($type === 'script' && !in_array($extension, ['js', 'mjs'], true))) {
                throw new RuntimeException('Theme manifest declares an unsupported ' . $type . ' entry.');
            }
            $item = ['file' => $file];
            if ($type === 'style') {
                $media = trim((string)($entry['media'] ?? ''));
                if ($media !== '' && preg_match('/^[a-zA-Z0-9 ():\-.,\/]+$/', $media) !== 1) {
                    throw new RuntimeException('Theme stylesheet media value is invalid.');
                }
                $item['media'] = $media;
            } else {
                $item['module'] = $extension === 'mjs' || (bool)($entry['module'] ?? false);
                $item['defer'] = (bool)($entry['defer'] ?? true);
                $item['async'] = (bool)($entry['async'] ?? false);
            }
            $normalized[] = $item;
        }
        return $normalized;
    }
}
