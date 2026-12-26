<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Commerce\StoreSettings;
use Batoi\Press\Core\{Appearance, BasePath, Config, Request, Response, ThemeManager};

/** Build from a closed directive set. Rendered bytes may narrow an existing grant, never supply one. */
final class CspPolicy
{
    private const LIMIT = 7168;
    private const BASELINE = [
        'default-src'=>["'self'"], 'base-uri'=>["'self'"], 'object-src'=>["'none'"],
        'frame-ancestors'=>["'none'"], 'form-action'=>["'self'"], 'script-src'=>["'self'"],
        'script-src-attr'=>["'none'"], 'style-src'=>["'self'"], 'img-src'=>["'self'",'data:'],
        'font-src'=>["'self'",'data:'], 'connect-src'=>["'self'"], 'media-src'=>["'self'"],
        'frame-src'=>[], 'worker-src'=>["'self'"], 'manifest-src'=>["'self'"],
    ];
    private array $sources = self::BASELINE;
    private string $revision = '';
    private string $category = 'public';

    public static function preview(Request $request): bool
    {
        return str_starts_with($request->path, '/theme-preview/') || str_starts_with($request->path, '/admin/themes/preview/')
            || $request->path === '/admin/pages/preview'
            || ($request->path === '/admin/themes/customize' && $request->method === 'POST' && $request->input('action') === 'preview');
    }

    public function build(Config $config, Request $request, Response $response, bool $upgrade): string
    {
        $this->sources = self::BASELINE;
        $this->revision = '';
        $context = method_exists($response, 'cspContext') ? $response->cspContext() : [];
        $body = method_exists($response, 'content') ? $response->content() : '';
        $preview = self::preview($request);
        $sensitive = preg_match('~^/(?:admin|api|mcp|install|\.well-known|csp-report)(?:[/\.]|$)~i', $request->path);
        $html = str_starts_with($response->headers()['Content-Type'] ?? '', 'text/html');
        $this->category = $preview ? 'preview' : ($sensitive ? 'admin' : 'public');
        if ($preview) $this->sources['sandbox'] = ['allow-scripts', 'allow-same-origin'];
        if ($this->category === 'admin') $this->sources['frame-src'][] = "'self'";
        if ($html && (!$sensitive || $preview)) {
            $this->integrations($config, $body, $request->path, $context);
            if ($context) {
                try {
                    $paths = $preview ? ($response->previewPaths() ?? $config->paths()) : $config->paths();
                    $slug = $context['theme'];
                    if ($preview || (new ThemeManager($paths))->activeSlug($config->site()) === $slug) {
                        $manager = new CspManager($config->paths());
                        $report = $preview ? $manager->preview($slug, $paths) : $manager->resolve($config, $slug);
                        $this->revision = $report['revision'];
                        $this->apply($report['approved'], $context, $request->path, $body);
                    }
                } catch (\Throwable) {
                    // Never relax the baseline when a private cache or a candidate is unreadable.
                    error_log('Press could not load CSP metadata. Check Security in Press Admin.');
                }
            }
        }
        // Hash the core palette and typography on ordinary pages. Isolate legacy CSS exceptions
        // from script execution and from pages without dynamic styles.
        if ($html && stripos($body, '<style') !== false) {
            $known = [Appearance::css($config->site()), Appearance::typographyCss($config->site())];
            $hashes = [];
            $legacy = !$context || !empty($context['math']) || in_array('https://www.google.com/recaptcha/', $this->sources['script-src'], true);
            if (!$legacy && preg_match_all('~<style\b[^>]*>(.*?)</style\s*>~is', $body, $styles)) {
                foreach ($styles[1] as $css) {
                    if (!in_array($css, $known, true)) { $legacy = true; break; }
                    $hashes[] = CspManager::hash($css);
                }
            }
            if ($legacy) $this->sources['style-src-elem'] = [...$this->sources['style-src'], "'unsafe-inline'"];
            else $this->sources['style-src'] = [...$this->sources['style-src'], ...$hashes];
        }
        if ($html && (preg_match('/\sstyle\s*=/i', $body) || $this->category === 'admin')) $this->sources['style-src-attr'] = ["'unsafe-inline'"];
        if (!$context || ($this->category !== 'admin' && $this->revision !== '')) {
            $hashes = method_exists($response, 'inlineScriptHashes') ? $response->inlineScriptHashes() : [];
            if ($hashes) {
                $present = self::scriptBodies($body);
                foreach ($hashes as $hash) {
                    if (is_string($hash) && isset($present[$hash])) $this->sources['script-src'][] = $hash;
                }
            }
            if (method_exists($response, 'scriptNonce') && ($nonce = $response->scriptNonce()) !== null) {
                $this->sources['script-src'][] = "'nonce-" . $nonce . "'";
            }
        }
        $policy = $this->serialize();
        if ($upgrade) $policy .= '; upgrade-insecure-requests';
        if ($html) {
            $mount = BasePath::detect($request->server);
            if (preg_match('~^(?:/[a-zA-Z0-9_.-]+)*$~D', $mount)) {
                $policy .= '; report-uri ' . $mount . '/csp-report?category=' . $this->category;
                if ($this->revision !== '') $policy .= '&revision=' . $this->revision;
            }
        }
        if (strlen($policy) > self::LIMIT) {
            error_log('Press CSP exceeds the response header limit. Reduce external permissions and inline scripts in Security.');
            $this->sources = self::BASELINE;
            if ($preview) $this->sources['sandbox'] = ['allow-scripts', 'allow-same-origin'];
            return $this->serialize() . ($upgrade ? '; upgrade-insecure-requests' : '');
        }
        return $policy;
    }

    public static function configuredServices(Config $config): array
    {
        $settings = $config->integrations();
        $names = [];
        if (preg_match('/^G-[A-Z0-9]{4,20}$/D', strtoupper((string)($settings['analytics_measurement_id'] ?? '')))) $names[] = 'Google Analytics 4';
        if (($settings['recaptcha_custom_theme'] ?? false) === true || trim((string)($settings['recaptcha_site_key'] ?? '')) !== '') $names[] = 'Google reCAPTCHA';
        if (($settings['google_maps_embed'] ?? false) === true) $names[] = 'Google Maps';
        $font = CspSources::external((string)($config->site()['font_stylesheet_url'] ?? ''));
        if ($font) $names[] = 'Fonts from ' . parse_url($font, PHP_URL_HOST);
        if ((new StoreSettings($config))->read()['enabled']) $names[] = 'Stripe Checkout';
        return $names;
    }

    private function integrations(Config $config, string $body, string $path, array $context): void
    {
        $settings = $config->integrations();
        if (preg_match('/^G-[A-Z0-9]{4,20}$/D', strtoupper((string)($settings['analytics_measurement_id'] ?? '')))
            && str_contains($body, 'https://www.googletagmanager.com/gtag/js?id=')) $this->service('analytics');
        if (($settings['recaptcha_custom_theme'] ?? false) === true || (trim((string)($settings['recaptcha_site_key'] ?? '')) !== ''
            && ($path === '/contact' || stripos($body, 'recaptcha') !== false))) $this->service('recaptcha');
        if (($settings['google_maps_embed'] ?? false) === true) $this->service('maps');
        $font = CspSources::external((string)($config->site()['font_stylesheet_url'] ?? ''));
        if ($font) {
            $this->sources['style-src'][] = $font;
            if (CspSources::automatic('style-src', $font) === 'fonts') $this->service('fonts');
            if (str_starts_with($font, 'https://use.typekit.net/')) $this->sources['font-src'][] = 'https://use.typekit.net/af/';
        }
        if ((new StoreSettings($config))->read()['enabled'] && (str_contains($body, 'checkout.stripe.com') || str_starts_with($path, '/checkout'))) {
            $this->service('stripe');
        }
        // These fixed destinations belong to Press's built-in embed and math components.
        if ($context && stripos($body, '<iframe') !== false) {
            foreach (['youtube','vimeo'] as $service) {
                foreach (CspSources::integration($service)['frame-src'] as $url) {
                    if (preg_match('~<iframe\b[^>]*?\ssrc=["\x27]' . preg_quote($url, '~') . '[a-z0-9_-]+/?[?#"\x27]~i', $body)) {
                        $this->sources['frame-src'][] = $url;
                    }
                }
            }
        }
        if (($context['math'] ?? false) === true) $this->service('mathjax');
    }

    private function service(string $service): void
    {
        foreach (CspSources::integration($service) as $directive => $sources) {
            foreach ($sources as $source) $this->sources[$directive][] = $source;
        }
    }

    private function apply(array $items, array $context, string $path, string $body): void
    {
        $present = null;
        foreach ($items as $item) {
            if (($item['layouts'] && !in_array($context['layout'], $item['layouts'], true))
                || ($item['pages'] && !in_array($path, $item['pages'], true))
                || (isset($item['page_slug']) && ($item['page_slug'] !== $context['page']
                    || ($item['component_hash'] ?? null) !== ($context['code'] ?? '')))) continue;
            $source = $item['source'];
            $directive = $item['directive'];
            if ($item['type'] === 'inline-script') {
                if (isset($item['page_slug'])) continue; // The page renderer explicitly registers its own current bytes.
                $present ??= self::scriptBodies($body);
                if ($directive === 'script-src' && isset($present[$source])) $this->sources[$directive][] = $source;
            } elseif ((CspSources::DIRECTIVES[$item['type']] ?? null) === $directive && CspSources::external($source) === $source) {
                $this->sources[$directive][] = $source;
            }
        }
    }

    /** Intersect with trusted registrations. No entry here is a permission on its own. */
    private static function scriptBodies(string $body): array
    {
        $present = [];
        if (preg_match_all('~<script\b[^>]*>(.*?)</script\s*>~is', $body, $scripts)) {
            foreach ($scripts[1] as $bytes) $present[CspManager::hash($bytes)] = true;
        }
        return $present;
    }

    private function serialize(): string
    {
        $directives = [];
        foreach ($this->sources as $name => $values) {
            $directives[] = $name . ' ' . implode(' ', array_unique($values ?: ["'none'"]));
        }
        return implode('; ', $directives);
    }
}
