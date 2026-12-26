<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\{CollectionRepository, ContentTransaction, MenuRepository, PageRepository, PostRepository, WebsiteDocumentStore};
use Batoi\Press\Core\{AssetManager, BrandAssetManager, Config, FileStore, HtmlContent, Paths, Router, ThemeInstaller, ThemeManager, ThemeStarterPackage};
use Batoi\Press\Security\CspManager;
use Closure;
use RuntimeException;
use Throwable;

/** Install a reviewed, data-only starter through Press's own content repositories. */
final class ThemeStarter
{
    private readonly Paths $paths;
    private readonly WebsiteDocumentStore $settings;

    public function __construct(Config $config, private readonly FileStore $files = new FileStore(), private readonly ?Closure $checkpoint = null)
    {
        $this->paths = $config->paths();
        $this->settings = new WebsiteDocumentStore($this->paths, $files);
    }

    public function review(string $slug): array
    {
        return $this->plan($slug)['review'];
    }

    private function plan(string $slug): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $slug) || str_starts_with($slug, ThemeInstaller::DEPLOYMENT_PREFIX)) {
            throw new RuntimeException('Select a regular installed theme.');
        }
        $directory = $this->paths->themePath($slug);
        $inventory = ThemeInstaller::inventory($directory);
        $package = ThemeStarterPackage::read($directory, $slug, $this->files);
        $manifest = $this->files->readJson($directory . '/theme.json');
        $validation = (new ThemeManager($this->paths, $this->files))->validate($slug);
        if (!$validation['ok']) throw new RuntimeException(implode(' ', $validation['errors']));
        if (isset($manifest['uif']['version'])) {
            $uif = $this->paths->root() . '/radpress/uif/manifest.json';
            if (!is_file($uif) || ($this->files->readJson($uif)['version'] ?? null) !== $manifest['uif']['version']) {
                throw new RuntimeException('This sample site requires a compatible bundled Batoi UIF version.');
            }
            foreach (['uif.css','uif.iife.js','uif.js'] as $file) {
                if (!is_file($this->paths->publicPath('assets/uif/' . $file))) throw new RuntimeException('The bundled UIF assets are incomplete.');
            }
        }
        $site = $this->settings->read('site');
        $integrationPath = $this->paths->configPath('integrations.json');
        if (is_link($integrationPath) || is_link($integrationPath . '.lock')) throw new RuntimeException('Linked integrations storage is unsupported.');
        $integrations = is_file($integrationPath) ? $this->files->readJson($integrationPath) : [];
        $receipt = $this->paths->dataPath('integrations/theme-starters/' . $slug . '.json');
        $review = [
            'pages'=>count($package['pages']), 'posts'=>count($package['posts']),
            'collections'=>count($package['collections']), 'records'=>array_sum(array_map('count', array_column($package['collections'], 'rows'))),
            'media'=>count($package['media']), 'homepage'=>$package['homepage'], 'installed'=>is_file($receipt),
            'revision'=>ContentRevision::for([$inventory, $site, $integrations]),
        ];
        if (!$review['installed']) {
            $this->checkDestinations($package);
            $existingTypes = (new PostRepository($this->paths, $this->files, new HtmlContent($this->paths, $site)))->types();
            $types = array_unique(array_column($package['posts'], 'post_type'));
            foreach ($types as $type) {
                if (in_array($type, $existingTypes, true) || file_exists($this->paths->contentPath('pages/' . $type))
                    || file_exists($this->paths->publicPath($type))) throw new RuntimeException("The archive /$type is already in use.");
            }
            foreach ($package['pages'] as $page) {
                $path = '/' . $page['slug'];
                if (Router::shadowsPage($path, array_merge($existingTypes, $types)) || file_exists($this->paths->publicPath($page['slug']))) {
                    throw new RuntimeException("The page path $path is reserved.");
                }
            }
        }
        return compact('package', 'review', 'site', 'integrations', 'receipt', 'inventory');
    }

    private function checkDestinations(array $data): void
    {
        $targets = ['menus/' . $data['menu']['location'] . '.json'];
        foreach (['pages','posts'] as $kind) {
            foreach ($data[$kind] as $entry) $targets[] = $kind . '/' . $entry['slug'];
        }
        foreach ($data['collections'] as $id => $_) $targets[] = 'collections/' . $id . '.json';
        foreach ($data['media'] as $file => $_) $targets[] = 'assets/images/' . $data['theme'] . '/' . $file;
        foreach ($targets as $relative) {
            $path = $this->paths->contentPath();
            foreach (explode('/', $relative) as $part) {
                $path .= '/' . $part;
                if (is_link($path)) throw new RuntimeException("Linked storage is unsupported for $relative.");
            }
            if (file_exists($path) || is_link($path . '.lock')) {
                throw new RuntimeException("Press found existing content at $relative. It will keep that content unchanged.");
            }
        }
    }

    public function install(string $slug, string $actor, bool $enableMaps, string $revision): array
    {
        return (new ThemeManager($this->paths))->change(fn() => $this->installReviewed($slug, $actor, $enableMaps, $revision));
    }

    private function installReviewed(string $slug, string $actor, bool $enableMaps, string $revision): array
    {
        $lock = fopen($this->paths->dataPath('locks/theme-starter.lock'), 'c+');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock the sample site installer.');
        $tmp = $this->paths->dataPath('tmp/starter-' . bin2hex(random_bytes(12)));
        try {
            $plan = $this->plan($slug);
            if ($plan['review']['installed']) return $plan['review'];
            if (!hash_equals($plan['review']['revision'], $revision)) {
                throw new RuntimeException('The theme or site settings changed. Review the sample site again.');
            }
            if (!mkdir($tmp, 0700, true)) throw new RuntimeException('Cannot prepare temporary content storage.');
            $staged = new Paths($tmp, ['content'=>'content', 'data'=>'data', 'config'=>'config',
                'public_root'=>$this->paths->publicPath(), 'theme'=>$this->paths->themePath()]);
            $this->stage($staged, $plan['package'], $actor);
            $transactions = new ContentTransaction($this->paths, $this->files);
            return $transactions->read('page', fn() => $transactions->read('post',
                fn() => $this->publish($staged, $plan, $enableMaps)));
        } catch (RuntimeException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new RuntimeException('Unable to prepare the sample site. Check the content and storage permissions.', 0, $error);
        } finally {
            if (is_dir($tmp)) {
                $tree = new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($tree, \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
                    else unlink($entry->getPathname());
                }
                rmdir($tmp);
            }
            fclose($lock);
        }
    }

    private function stage(Paths $paths, array $data, string $actor): void
    {
        $slug = $data['theme'];
        $assets = new AssetManager($paths);
        foreach ($data['media'] as $file => $hash) {
            $target = $assets->prepareTarget("images/$slug/$file");
            $bytes = $this->files->read($paths->themePath("$slug/assets/img/$file"));
            if (hash('sha256', $bytes) !== $hash) throw new RuntimeException("The image $file changed during installation.");
            $this->files->write($target, $bytes);
        }
        $collections = new CollectionRepository($paths, $this->files);
        foreach ($data['collections'] as $id => $definition) {
            $draft = $collections->saveSchema($id, '', $definition['title'], $definition['fields'], true);
            $changes = array_map(static fn(array $values): array => ['id'=>null, 'values'=>$values], $definition['rows']);
            $draft = $collections->applyBatch($id, $draft['revision'], $changes);
            $collections->publish($id, $draft['revision']);
        }
        $html = new HtmlContent($paths, ['theme'=>$slug]);
        $pages = new PageRepository($paths, $this->files, $html);
        foreach ($data['pages'] as $page) $pages->save($page + ['status'=>'published', 'body'=>''], $actor);
        $posts = new PostRepository($paths, $this->files, $html);
        foreach ($data['posts'] as $post) $posts->save($post + ['status'=>'published'], $actor);
        $menu = $data['menu'];
        $menu['name'] = (new ThemeManager($paths, $this->files))->menuLocations($slug)[$menu['location']];
        $menu['items'] = array_map(static fn(array $item): array => $item + ['type'=>'link', 'enabled'=>true], $menu['items']);
        (new MenuRepository($paths, $this->files))->save($menu, $actor, 0, $menu['location']);
    }

    /** Publish only new files. Switch the homepage and theme in a single versioned site commit. */
    private function publish(Paths $staged, array $plan, bool $enableMaps): array
    {
        $data = $plan['package'];
        $slug = $data['theme'];
        $this->checkDestinations($data);
        if ($plan['inventory'] !== ThemeInstaller::inventory($this->paths->themePath($slug))) {
            throw new RuntimeException('Theme files changed. Review the sample site again.');
        }
        $written = $locks = $directories = [];
        $maps = $this->paths->configPath('integrations.json');
        $hadSettings = is_file($maps);
        $mapsChanged = false;
        try {
            $files = ThemeInstaller::inventory($staged->contentPath());
            foreach ($files as $path => $hash) {
                if (str_ends_with($path, '.lock')) continue;
                $target = $this->paths->contentPath($path);
                $parent = dirname($target);
                if (!is_dir($parent)) {
                    if (!mkdir($parent, 0775, true)) throw new RuntimeException("Cannot create sample storage for $path.");
                    $directories[$parent] = true;
                }
                if (str_starts_with($path, 'collections/') || str_starts_with($path, 'menus/')) {
                    $handle = fopen($target . '.lock', 'c+');
                    if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException("Cannot lock $path.");
                    $locks[] = $handle;
                }
                // Exclusive creation protects files added after the owner opened the review.
                $stream = @fopen($target, 'xb');
                if (!$stream) throw new RuntimeException("Cannot add $path without replacing existing content.");
                try {
                    $bytes = $this->files->read($staged->contentPath($path));
                    if (fwrite($stream, $bytes) !== strlen($bytes)) throw new RuntimeException("Incomplete write for $path.");
                } catch (Throwable $failure) {
                    unlink($target);
                    throw $failure;
                } finally {
                    fclose($stream);
                }
                $written[$target] = $hash;
            }
            if ($enableMaps && ($plan['integrations']['google_maps_embed'] ?? false) !== true) {
                $this->files->mutateJson($maps, static function (array $current) use ($plan): array {
                    if ($current !== $plan['integrations']) throw new RuntimeException('The integrations changed during installation.');
                    return array_replace($current, ['google_maps_embed'=>true]);
                });
                $mapsChanged = true;
            }
            if ($this->checkpoint) ($this->checkpoint)('before-activation');
            (new ThemeManager($this->paths))->requirePolicy($slug);
            $site = $plan['site'];
            $this->files->writeJson($plan['receipt'], [
                'theme'=>$slug, 'version'=>$data['version'], 'at'=>gmdate(DATE_ATOM),
                'previous_theme'=>$site['theme'] ?? 'default', 'previous_homepage'=>$site['homepage'] ?? 'home',
                'revision'=>$plan['review']['revision'],
            ]);
            $written[$plan['receipt']] = hash_file('sha256', $plan['receipt']);
            $next = array_replace($site, ['homepage'=>$data['homepage']]);
            BrandAssetManager::selectTheme($next, $slug);
            $this->settings->commit('site', $next, ContentRevision::for($site));
            (new CspManager($this->paths))->invalidate();
            return array_replace($plan['review'], ['installed'=>true]);
        } catch (Throwable $error) {
            foreach (array_reverse($written, true) as $target => $hash) {
                if (!is_link($target) && is_file($target) && hash_file('sha256', $target) === $hash) unlink($target);
            }
            foreach (array_keys($directories) as $dir) {
                if (is_dir($dir) && !is_link($dir) && scandir($dir) === ['.', '..']) rmdir($dir);
            }
            if ($mapsChanged && $this->files->readJson($maps) === array_replace($plan['integrations'], ['google_maps_embed'=>true])) {
                if ($hadSettings) $this->files->writeJson($maps, $plan['integrations']);
                else unlink($maps);
            }
            throw $error;
        } finally {
            foreach ($locks as $handle) fclose($handle);
        }
    }
}
