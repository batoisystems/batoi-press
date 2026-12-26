<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Core\{AssetLibraryManager, Config, FileStore, Paths, ThemeManager};
use RuntimeException;

/** Installation-local decisions. A derived policy is never the authority for activating a theme. */
final class CspManager
{
    private const FORMAT = 2;
    private const BUDGET = 5120;
    private readonly FileStore $files;

    public function __construct(private readonly Paths $paths)
    {
        $this->files = new FileStore();
    }

    private function storage(string $name): string
    {
        $dir = $this->paths->dataPath('security');
        $path = $dir . '/csp-' . $name . '.json';
        if (!CspMigration::privateData($this->paths) || is_link($this->paths->dataPath()) || is_link($dir) || is_link($path) || is_link($path . '.lock')
            || (is_file($path) && (@lstat($path)['nlink'] ?? 0) !== 1)) throw new RuntimeException('Check private CSP storage.');
        return $path;
    }

    private function read(string $name): array
    {
        $path = $this->storage($name);
        if (!is_file($path)) return [];
        if (filesize($path) > 2097152) throw new RuntimeException('Check the CSP storage limit.');
        return $this->files->readJson($path);
    }

    private function mutate(string $name, callable $change): array
    {
        return $this->files->mutateJson($this->storage($name), static function (array $previous) use ($change): array {
            $next = $change($previous);
            if (strlen(json_encode($next, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)) > 2097000) {
                throw new RuntimeException('Reduce the number of permissions or dependencies.');
            }
            return $next;
        });
    }

    public static function permissionStamp(Paths $paths): string
    {
        $path = $paths->dataPath('security/csp-permissions.json');
        return !is_link($path) && is_file($path) ? (string)hash_file('sha256', $path) : '';
    }

    public function cached(): ?array
    {
        try {
            $cached = $this->read('active');
            return isset($cached['revision']) ? $cached : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function invalidate(): void
    {
        try {
            $this->mutate('active', static fn() => []);
        } catch (\Throwable) {
            // Each lookup checks the generation and inputs independently of this optimisation.
        }
    }

    public function summary(bool $readOnly = false): array
    {
        $config = Config::inspect($this->paths->root());
        $slug = (new ThemeManager($this->paths))->activeSlug($config->site());
        return $this->resolve($config, $slug, false, $readOnly);
    }

    public function rebuild(): array
    {
        return $this->validate();
    }

    public function validate(): array
    {
        $config = Config::inspect($this->paths->root());
        $slug = (new ThemeManager($this->paths))->activeSlug($config->site());
        return $this->resolve($config, $slug, true, false);
    }

    /** Only inspect sources needed by this render. Preview metadata cannot replace active metadata. */
    public function resolve(Config $config, string $slug, bool $force = false, bool $readOnly = false): array
    {
        $active = (new ThemeManager($this->paths))->activeSlug($config->site()) === $slug;
        $dir = $this->theme($slug);
        $state = $this->read('permissions');
        $key = hash('sha256', serialize([self::FORMAT, $slug, $config->update()['current_version'] ?? '',
            $config->integrations(), $config->site()['font_stylesheet_url'] ?? '', $config->security()['headers'] ?? [],
            (bool)(new \Batoi\Press\Commerce\StoreSettings($config))->read()['enabled'],
            $state['approved'][$slug] ?? [], $this->libraryStamp()]));
        $old = $active && !$force ? $this->cached() : null;
        if (!$force && ($old['key'] ?? '') === $key && $this->unchanged($dir, $old['inputs'] ?? [])
            && (empty($old['page_inputs']) || $this->unchanged($this->paths->contentPath('pages'), $old['page_inputs']))) return $old;

        $scan = $this->analyze($dir);
        $inputs = $this->fingerprint($dir, $scan['files']);
        $this->addLibraries($scan);
        $this->addPages($scan);
        $result = $this->evaluate($slug, $scan, $state, $dir);
        $result['key'] = $key;
        $result['inputs'] = $inputs;
        $result['page_inputs'] = $scan['page_inputs'] ?? [];
        $result['revision'] = substr(hash('sha256', serialize([$key, array_map(static fn($v) => array_slice($v, 0, 4), $inputs), $result['dependencies']])), 0, 16);
        $result['generated_at'] = gmdate(DATE_ATOM);
        $result['validated_at'] = $result['ok'] ? $result['generated_at'] : null;
        if ($active && !$readOnly && $inputs) {
            try {
                $this->mutate('active', static fn() => $result);
            } catch (\Throwable $error) {
                if ($force) throw $error;
                $result['review'][] = 'Check write access to the private policy cache.';
            }
        }
        return $result;
    }

    private function theme(string $slug): string
    {
        if (!preg_match('/^[a-z0-9](?:[a-z0-9_-]{0,253}[a-z0-9])?$/D', $slug)) throw new RuntimeException('Invalid theme identifier.');
        return $this->paths->themePath($slug);
    }

    private function analyze(string $dir, array $overrides = []): array
    {
        if ($dir !== '' && !is_file($dir . '/theme.json') && !isset($overrides['theme.json'])) {
            return ['dependencies'=>[], 'files'=>[], 'blocked'=>['Select an installed theme with a valid manifest.'], 'review'=>[]];
        }
        return (new CspAnalyzer())->analyze($dir, $overrides);
    }

    /** Check the bounded index, never recursively parse a theme on a cache hit.
     * Include directory metadata for added files and exact digests for same-second replacements. */
    private function fingerprint(string $dir, array $files): array
    {
        $out = [];
        foreach ($files as $name) {
            $path = $dir . '/' . $name;
            if (!is_file($path) || is_link($path)) return [];
            $out[$name] = $this->stamp($path);
            do {
                $name = dirname($name);
                $out[$name] ??= $this->stamp($dir . '/' . $name);
            } while ($name !== '.' && $name !== '/');
        }
        return $out;
    }

    private function stamp(string $path): array
    {
        $stat = @lstat($path);
        if (!$stat || is_link($path)) return [];
        $recent = max($stat['ctime'], $stat['mtime']) >= time() - 1;
        $hash = $recent && is_file($path) && $stat['size'] <= 2097152 ? hash_file('sha256', $path) : null;
        return [$stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], $hash];
    }

    private function unchanged(string $dir, array $inputs): bool
    {
        if (!$inputs || is_link($dir) || count($inputs) > 4096) return false;
        clearstatcache();
        foreach ($inputs as $name => $stamp) {
            if (!is_string($name) || str_contains($name, '..') || !$stamp) return false;
            $current = $this->stamp($dir . '/' . $name);
            if ($current !== $stamp && (!$current || $current[4] !== null || array_slice($current, 0, 4) !== array_slice($stamp, 0, 4))) return false;
        }
        return true;
    }

    private function libraryStamp(): array
    {
        $entries = [];
        foreach (glob($this->paths->contentPath('assets/libraries/*/*/library.json')) ?: [] as $file) {
            $entries[hash('sha256', $file)] = hash_file('sha256', $file);
        }
        return $entries;
    }

    private function addLibraries(array &$scan): void
    {
        foreach ((new AssetLibraryManager($this->paths))->all() as $library) {
            if (!$library['enabled'] || $library['scope'] !== 'global') continue;
            $manifest = ['assets'=>['styles'=>$library['styles'], 'scripts'=>$library['scripts']]];
            $assets = ['theme.json'=>json_encode($manifest, JSON_THROW_ON_ERROR)];
            $dir = $library['path'];
            $total = 0;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isLink() || !$file->isFile() || !preg_match('/\.(?:css|m?js)$/iD', $file->getFilename())) continue;
                if (($total += $file->getSize()) > 8388608 || count($assets) > 1000) {
                    $scan['blocked'][] = 'Reduce the size of the enabled asset libraries.';
                    break;
                }
                $assets['assets/' . substr($file->getPathname(), strlen($dir) + 1)] = $this->files->read($file->getPathname());
            }
            $extra = (new CspAnalyzer())->analyze('', $assets);
            foreach ($extra['dependencies'] as &$item) $item['component'] = 'Library ' . $library['name'] . '/' . $item['component'];
            unset($item);
            self::merge($scan, $extra);
        }
    }

    private static function merge(array &$scan, array $extra): void
    {
        foreach (['dependencies','review','blocked'] as $field) $scan[$field] = array_merge($scan[$field], $extra[$field]);
    }

    /** Only saved custom code fields are trusted inputs. Page bodies are never scanned for grants. */
    private function addPages(array &$scan): void
    {
        $bytes = 0;
        foreach (glob($this->paths->contentPath('pages/*/meta.json')) ?: [] as $index => $file) {
            if (is_link($file) || is_link(dirname($file)) || !is_file($file)) continue;
            if ($index >= 2048 || ($bytes += (int)filesize($file)) > 16777216) {
                $scan['review'][] = 'Page inventory limit reached. Check page-specific code before migration.';
                break;
            }
            $page = json_decode((string)@file_get_contents($file), true);
            if (empty($page['custom_css']) && empty($page['custom_js'])) continue;
            $slug = basename(dirname($file));
            if (($page['slug'] ?? '') !== $slug || \Batoi\Press\Core\Slug::normalize($slug) !== $slug) continue;
            $scan['page_inputs'][$slug . '/meta.json'] = $this->stamp($file);
            $js = (string)($page['custom_js'] ?? '');
            $extra = (new CspAnalyzer())->custom((string)($page['custom_css'] ?? ''), $js, 'Page ' . $slug);
            if ($js !== '') {
                $extra['dependencies'][] = ['directive'=>'script-src', 'source'=>self::hash($js), 'component'=>'Page ' . $slug,
                    'purpose'=>'Saved page script', 'type'=>'inline-script','required'=>true, 'layouts'=>[], 'pages'=>[],
                    'status'=>'auto', 'provenance'=>'page'];
            }
            foreach ($extra['dependencies'] as &$item) $item['page_slug'] = $slug;
            unset($item);
            self::merge($scan, $extra);
        }
    }

    public static function hash(string $script): string
    {
        return "'sha256-" . base64_encode(hash('sha256', str_replace(["\r\n","\r"], "\n", $script), true)) . "'";
    }

    public function preflight(string $slug, ?string $directory = null, array $overrides = []): array
    {
        $root = $this->theme($slug);
        $scan = $this->analyze($directory ?? $root, $overrides);
        $this->addLibraries($scan);
        $this->addPages($scan);
        $result = $this->evaluate($slug, $scan, $this->read('permissions'), $directory ?? $root, $overrides);
        if (($overrides || $directory !== null) && $result['pending'] && !$result['blocked']) $this->remember($slug, $result);
        return $result;
    }

    private function remember(string $slug, array $result, ?string $page = null): void
    {
        $this->mutate('requests', static function (array $requests) use ($slug, $result, $page): array {
            unset($requests[$slug]);
            $requests[$slug] = ['at'=>time(), 'dependencies'=>$result['dependencies'], 'page'=>$page];
            return array_slice($requests, -16, null, true);
        });
    }

    public function preview(string $slug, Paths $source): array
    {
        $this->theme($slug);
        $dir = $source->themePath($slug);
        $scan = $this->analyze($dir);
        $this->addLibraries($scan);
        $this->addPages($scan);
        $report = $this->evaluate($slug, $scan, $this->read('permissions'), $dir);
        $report['revision'] = substr(hash('sha256', serialize([$slug, $report['dependencies']])), 0, 16);
        return $report;
    }

    public function checkPage(string $slug, string $css, string $js): void
    {
        if ($css === '' && $js === '') return;
        $config = Config::inspect($this->paths->root());
        $theme = (new ThemeManager($this->paths))->activeSlug($config->site());
        $scan = (new CspAnalyzer())->custom($css, $js, 'Page ' . $slug);
        foreach ($scan['dependencies'] as &$item) $item['page_slug'] = $slug;
        unset($item);
        $report = $this->evaluate($theme, $scan, $this->read('permissions'), $this->theme($theme));
        if ($report['blocked']) throw new RuntimeException(implode(' ', $report['blocked']));
        if ($report['pending']) $this->remember($theme, $report, $slug);
        if (!$report['ok']) throw new RuntimeException('Review the requested page sources in Security, then retry saving.');
    }

    private function evaluate(string $slug, array $scan, array $state, string $dir, array $overrides = []): array
    {
        $raw = $overrides['theme.json'] ?? ($dir !== '' && is_file($dir . '/theme.json') && !is_link($dir . '/theme.json')
            ? @file_get_contents($dir . '/theme.json', false, null, 0, 524289) : '');
        $version = json_decode((string)$raw, true)['version'] ?? '';
        $version = is_string($version) && preg_match('/^[A-Za-z0-9._+-]{1,64}$/D', $version) ? $version : '';
        $approved = $pending = $errors = $dependencies = [];
        $size = 0;
        foreach ($scan['dependencies'] as $item) {
            $id = hash('sha256', serialize([$slug, $item['component'], $item['component_hash'] ?? '', $item['directive'], $item['source'],
                $item['purpose'], $item['integrity'] ?? '', $item['pages'], $item['layouts'], $item['page_slug'] ?? '', $item['required']]));
            $item['id'] = $id;
            if ($item['status'] === 'pending' && isset($state['approved'][$slug][$id])) $item['status'] = 'approved';
            $dependencies[] = $item;
            if ($item['status'] === 'pending') {
                $pending[] = $item;
                if ($item['required']) $errors[] = 'Approve the requested ' . $item['type'] . ' for ' . $item['component'] . ' or remove the dependency.';
            } else {
                $approved[] = $item;
                if (!isset($item['page_slug'])) $size += strlen($item['source']) + 1;
            }
        }
        $blocked = $scan['blocked'];
        if ($size > self::BUDGET) $blocked[] = 'Policy exceeds the header budget. Reduce third-party sources and move inline scripts to local assets.';
        $errors = array_merge($blocked, $errors);
        $status = match (true) {
            (bool)$blocked=>'Blocked', (bool)$pending=>'Approval required', (bool)$scan['review']=>'Review required',
            (bool)$approved=>'Automatically resolved', default=>'Compatible',
        };
        return ['ok'=>!$errors, 'theme'=>$slug, 'version'=>$version, 'status'=>$status, 'errors'=>$errors,
            'dependencies'=>$dependencies, 'approved'=>$approved, 'pending'=>$pending, 'approved_count'=>count($approved),
            'pending_count'=>count($pending), 'blocked'=>$blocked, 'review'=>array_values(array_unique($scan['review']))];
    }

    public function candidates(): array
    {
        return array_keys(array_filter($this->read('requests'), static fn($r) => $r['at'] > time() - 86400));
    }

    public function review(string $slug): array
    {
        $config = Config::inspect($this->paths->root());
        $result = $this->resolve($config, $slug, false, true);
        $request = $this->read('requests')[$slug] ?? [];
        $state = $this->read('permissions');
        $result['candidate'] = [];
        if (($request['at'] ?? 0) > time() - 86400) {
            $ids = array_column($result['dependencies'], 'id');
            if (!is_dir($this->theme($slug))) {
                $result['blocked'] = [];
                $result['review'][] = 'Proposed installation. Run the installer again after reviewing permissions.';
            }
            foreach ($request['dependencies'] as $item) {
                if ($item['status'] === 'auto' || in_array($item['id'], $ids, true)) continue;
                $item['candidate'] = true;
                if (isset($state['approved'][$slug][$item['id']])) {
                    $item['status'] = 'approved';
                    $result['approved'][] = $item;
                } else {
                    $result['pending'][] = $item;
                }
                $result['candidate'][] = $item;
            }
            if ($result['candidate']) {
                $result['proposed'] = $request['dependencies'];
                $page = $request['page'] ?? null;
                if ($page !== null) {
                    foreach ($result['dependencies'] as $existing) {
                        if (($existing['page_slug'] ?? null) !== $page) $result['proposed'][] = $existing;
                    }
                }
            }
        }
        $result['restorable'] = isset($state['previous']);
        return $result;
    }

    public function decide(string $slug, string $id, bool $allow): bool
    {
        return (new ThemeManager($this->paths))->change(fn() => $this->recordDecision($slug, $id, $allow));
    }

    private function recordDecision(string $slug, string $id, bool $allow): bool
    {
        $report = $this->review($slug);
        $items = array_column($allow ? $report['pending'] : $report['approved'], null, 'id');
        if (!isset($items[$id]) || (!$allow && $items[$id]['status'] !== 'approved')) return false;
        $this->mutate('permissions', static function (array $state) use ($slug, $id, $allow): array {
            $state['previous'] = $state['approved'] ?? [];
            if ($allow) $state['approved'][$slug][$id] = true;
            else unset($state['approved'][$slug][$id]);
            return $state;
        });
        $this->invalidate();
        return true;
    }

    public function restore(): bool
    {
        return (new ThemeManager($this->paths))->change(function (): bool {
            if (!isset($this->read('permissions')['previous'])) return false;
            $this->mutate('permissions', static fn(array $state) => ['approved'=>$state['previous']]);
            $this->invalidate();
            return true;
        });
    }
}
