<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Content\PublicationState;

/** Short-lived, private disk copies of explicitly public, visitor-independent HTML. */
final class PublicPageCache
{
    private const MAX_BYTES = 524288;
    private const TTL = 60;
    private const SLOTS = 128;
    // Responsive image variants add filesystem entries without adding source bytes.
    private const MAX_ENTRIES = 8192;

    private function __construct(
        private readonly Config $config,
        private readonly string $key,
        private readonly string $file,
        private readonly string $revision,
        private readonly int $started,
        private readonly bool $readOnly
    ) {}

    public static function begin(Config $config, Request $request): ?self
    {
        $site = $config->site();
        $paths = $site['public_page_cache_paths'] ?? null;
        if ($paths !== null && (!is_array($paths) || !in_array($request->path, $paths, true))) return null;
        if (($site['public_page_cache'] ?? false) !== true || !empty($site['maintenance_enabled'])
            || $request->method !== 'GET' || !PublicDelivery::isPublicRead($request)
            || $request->query || $request->post || $request->rawBody !== '' || $request->header('Range') !== ''
            || preg_match('~\b(?:no-cache|no-store|max-age\s*=\s*0)\b~i', $request->header('Cache-Control'))
            || strcasecmp($request->header('Pragma'), 'no-cache') === 0
            || !self::stateless()
            || !preg_match('~^/(?:[a-z0-9-]+(?:/[a-z0-9-]+)*)?$~D', $request->path)
            || preg_match('~^/(?:assets|media|theme-assets|theme-preview|search|shop|product|preview)(?:/|$)~', $request->path)) return null;

        // Only an anonymous render can populate a shared entry. Analytics requests
        // may consume that entry on sites that explicitly opt in to identical HTML.
        $readOnly = !PublicDelivery::anonymous($request);
        if ($readOnly) {
            if (($site['public_page_cache_analytics'] ?? false) !== true
                || !PublicDelivery::analyticsOnly($request) || $request->header('Authorization') !== ''
                || isset($request->server['PHP_AUTH_USER']) || isset($request->server['REMOTE_USER'])
                || isset($request->server['REDIRECT_HTTP_AUTHORIZATION'])) return null;
            foreach ($_COOKIE as $name => $value) {
                if (!is_string($value) || !preg_match('/^_ga(?:_[A-Z0-9]+)?$/D', (string)$name)) return null;
            }
        }
        $base = SocialMetadata::siteBase((string)($site['base_url'] ?? ''));
        $scheme = in_array(strtolower((string)($request->server['HTTPS'] ?? '')), ['on', '1'], true) ? 'https' : 'http';
        if ($base === '' || $base . $request->path !== $scheme . '://' . $request->header('Host') . ($request->server['REQUEST_URI'] ?? '')
            || (string)parse_url($base, PHP_URL_PATH) !== BasePath::detect($request->server)) return null;

        $dir = $config->paths()->dataPath('cache');
        if (is_link($dir) || !is_dir($dir) || !is_writable($dir)) return null;
        $private = realpath($dir);
        $public = realpath($config->paths()->publicPath());
        if ($private === false || ($public !== false && str_starts_with($private . '/', $public . '/'))) return null;
        $key = hash('sha256', $base . $request->path);
        $slot = $request->path === '/' ? 'home' : hexdec(substr($key, 0, 4)) % self::SLOTS;
        $file = $dir . '/public-page-' . $slot . '.json';
        if (is_link($file)) return null;
        clearstatcache();
        $now = time();
        $revision = self::revision($config, $now);
        return $revision === null ? null : new self($config, $key, $file, $revision, $now, $readOnly);
    }

    private static function stateless(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) return false;
        foreach (headers_list() as $header) {
            if (preg_match('/^(?:Set-Cookie|Cache-Control|Location|Vary):/i', $header)) return false;
        }
        return true;
    }

    /** Validate files by content, including same-size FTP edits within a second.
     * Bound work and skip caching if the site exceeds the validation budget. */
    private static function revision(Config $config, int $now): ?string
    {
        $paths = $config->paths();
        $files = new FileStore();
        $registry = $paths->dataPath('plugins/registry.json');
        // Fast change detection only. No trust or authenticity decision uses this digest.
        $context = hash_init(in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'sha256');
        hash_update($context, serialize([2, \Batoi\Press\Security\CspManager::permissionStamp($paths),
            $config->security()['headers'] ?? [], $config->site(), $config->integrations(), $config->routes(), $config->update()['current_version'] ?? '']));
        $bytes = 0;
        $count = 0;
        try {
            if (is_file($registry) && array_filter($files->readJson($registry)['enabled'] ?? [])) return null;
            foreach (['content', 'website', 'menu'] as $kind) {
                foreach (glob($paths->dataPath('integrations/' . $kind . '-transactions/*.json')) ?: [] as $journal) {
                    if (($files->readJson($journal)['state'] ?? 'pending') === 'pending') return null;
                }
            }
            $slug = (new ThemeManager($paths))->activeSlug($config->site());
            // Records have exactly two inputs. Avoid opening a directory iterator per article.
            foreach (['pages', 'posts'] as $kind) {
                $dir = $paths->contentPath($kind);
                if (is_link($dir)) return null;
                if (!is_dir($dir)) continue;
                $names = scandir($dir);
                if ($names === false || count($names) > 2050) return null;
                foreach ($names as $name) {
                    if ($name[0] === '.') continue;
                    $record = $dir . '/' . $name;
                    if (!is_dir($record)) continue;
                    if (is_link($record)) return null;
                    foreach (['meta.json', 'body.html'] as $source) {
                        $path = $record . '/' . $source;
                        if (++$count > self::MAX_ENTRIES) return null;
                        $stat = @lstat($path);
                        if (!$stat || ($stat['mode'] & 0170000) !== 0100000) return null;
                        $data = self::hashSource($context, $path, $stat['size'], $bytes);
                        if ($data === null) return null;
                        if ($source === 'meta.json') {
                            $metadata = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
                            hash_update($context, PublicationState::isPublic($metadata, $now) ? '1' : '0');
                        }
                    }
                }
            }
            $roots = [$paths->themePath($slug)];
            if ($slug !== 'default') $roots[] = $paths->themePath('default');
            foreach (['menus', 'widgets', 'layout', 'assets/libraries', 'assets/images', 'media'] as $name) {
                $roots[] = $paths->contentPath($name);
            }
            foreach ($roots as $dir) {
                if (is_link($dir)) return null;
                if (!is_dir($dir)) continue;
                $iterator = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($iterator) as $entry) {
                    if (++$count > self::MAX_ENTRIES || $entry->isLink()) return null;
                    $extension = strtolower($entry->getExtension());
                    // New responsive copies change srcset. Avoid reading image payloads on hits.
                    if (in_array($extension, ['jpg','jpeg','png','webp','avif'], true)) {
                        hash_update($context, serialize([$entry->getPathname(), $entry->getSize(), $entry->getInode(), $entry->getMTime()]));
                        continue;
                    }
                    if (!in_array($extension, ['php','html','json','css','js','mjs'], true)) continue;
                    if (!$entry->isFile() || self::hashSource($context, $entry->getPathname(), $entry->getSize(), $bytes) === null) return null;
                }
            }
            return hash_final($context);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function hashSource(\HashContext $context, string $path, int $size, int &$bytes): ?string
    {
        if (($bytes += $size) > 16777216) return null;
        $data = @file_get_contents($path, false, null, 0, $size + 1);
        if ($data === false || strlen($data) !== $size) return null;
        hash_update($context, $path . "\0" . $size . "\0");
        hash_update($context, $data);
        return $data;
    }

    public function read(): ?Response
    {
        if (!is_file($this->file)) return null;
        $raw = @file_get_contents($this->file, false, null, 0, self::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_BYTES) return null;
        $row = json_decode($raw, true, 6);
        if (($row['key'] ?? '') !== $this->key || ($row['revision'] ?? '') !== $this->revision
            || !is_int($row['at'] ?? null) || $row['at'] > $this->started || $row['at'] + self::TTL <= time()
            || !is_string($row['body'] ?? null) || !is_array($row['scripts'] ?? null)) return null;
        foreach ($row['scripts'] as $value) {
            if (!is_string($value) || !preg_match("~^'sha256-[a-zA-Z0-9+/]{43}='$~D", $value)) return null;
        }
        $context = $row['context'] ?? [];
        if (!is_array($context) || ($context && (array_keys($context) !== ['theme','layout','page','code','math']
            || count(array_filter($context, 'is_string')) !== 4 || !is_bool($context['math'])
            || !preg_match('/^(?:[a-f0-9]{64})?$/D', $context['code'])))) return null;
        return new Response($row['body'], 200, ['Content-Type'=>'text/html; charset=UTF-8', 'X-Press-Cache'=>'HIT'],
            $row['scripts'], null, $context);
    }

    public function store(Response $response, string $categoryFilter = ''): Response
    {
        if ($this->readOnly || $response->scriptNonce() !== null || $response->status() !== 200 || $response->headers() !== ['Content-Type'=>'text/html; charset=UTF-8']
            || !self::stateless() || is_link($this->file) || strlen($response->content()) > self::MAX_BYTES
            || preg_match('~\b(?:csrf|nonce)\b|csrf[_-]~i', $response->content()) !== 0) return $response;
        // Exempt only the exact GET filter generated from public category names.
        $inspect = $response->content();
        if ($categoryFilter !== '' && substr_count($inspect, $categoryFilter) === 1) {
            $inspect = str_replace($categoryFilter, '', $inspect);
        }
        if (preg_match('~<form\b~i', $inspect) !== 0) return $response;
        $raw = json_encode(['key'=>$this->key, 'revision'=>$this->revision, 'at'=>$this->started,
            'body'=>$response->content(), 'context'=>$response->cspContext(), 'scripts'=>$response->inlineScriptHashes()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($raw) || strlen($raw) > self::MAX_BYTES) return $response;
        clearstatcache();
        if (self::revision($this->config, time()) !== $this->revision) return $response;
        try {
            // A full or unavailable cache must not send warnings into the HTML response.
            @(new FileStore())->write($this->file, $raw);
            return $response->withHeader('X-Press-Cache', 'MISS');
        } catch (\RuntimeException) {
            return $response;
        }
    }
}
