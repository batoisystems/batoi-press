<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

/** Browser destinations only. This registry never fetches a resource or resolves DNS. */
final class CspSources
{
    public const DIRECTIVES = [
        'script'=>'script-src', 'style'=>'style-src', 'image'=>'img-src', 'font'=>'font-src',
        'media'=>'media-src', 'frame'=>'frame-src', 'connect'=>'connect-src', 'worker'=>'worker-src',
        'form'=>'form-action', 'manifest'=>'manifest-src',
    ];

    private const SERVICES = [
        'mathjax'=>[
            'script-src'=>['https://cdn.jsdelivr.net/npm/mathjax@4.0.0/tex-mml-chtml.js'],
            'font-src'=>['https://cdn.jsdelivr.net/npm/@mathjax/mathjax-newcm-font@4.0.0/'],
        ],
        'analytics'=>[
            'script-src'=>['https://www.googletagmanager.com/gtag/js'],
            'connect-src'=>['https://www.google-analytics.com/g/collect', 'https://region1.google-analytics.com/g/collect', 'https://analytics.google.com/g/collect'],
            'img-src'=>['https://www.google-analytics.com/g/collect'],
        ],
        // Loading a container does not approve any of its tags.
        'gtm'=>[
            'script-src'=>['https://www.googletagmanager.com/gtm.js'],
            'frame-src'=>['https://www.googletagmanager.com/ns.html'],
        ],
        'recaptcha'=>[
            'script-src'=>['https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/'],
            'connect-src'=>['https://www.google.com/recaptcha/'],
            'frame-src'=>['https://www.google.com/recaptcha/', 'https://recaptcha.google.com/recaptcha/'],
        ],
        'maps'=>['frame-src'=>['https://www.google.com/maps/embed', 'https://www.google.com/maps/embed/']],
        'fonts'=>[
            'style-src'=>['https://fonts.googleapis.com/css', 'https://fonts.googleapis.com/css2'],
            'font-src'=>['https://fonts.gstatic.com/s/'],
        ],
        'adobe-fonts'=>[
            'style-src'=>['https://use.typekit.net', 'https://p.typekit.net/p.css'],
            'font-src'=>['https://use.typekit.net/af/'],
        ],
        'youtube'=>['frame-src'=>[
            'https://www.youtube.com/embed/', 'https://youtube.com/embed/',
            'https://www.youtube-nocookie.com/embed/', 'https://youtube-nocookie.com/embed/',
        ]],
        'vimeo'=>['frame-src'=>['https://player.vimeo.com/video/']],
        'facebook'=>['frame-src'=>['https://www.facebook.com/plugins/']],
        'instagram'=>['frame-src'=>['https://www.instagram.com/p/', 'https://www.instagram.com/reel/']],
        'linkedin'=>['frame-src'=>['https://www.linkedin.com/embed/feed/update/']],
        // Press Store uses hosted checkout. Elements is a separate integration.
        'stripe'=>['form-action'=>['https://checkout.stripe.com']],
        'stripe-elements'=>[
            'script-src'=>['https://js.stripe.com/v3/'],
            'frame-src'=>['https://js.stripe.com/v3/', 'https://hooks.stripe.com/'],
            'connect-src'=>['https://api.stripe.com/v1/'],
        ],
        // UIF is bundled. Server-side Batoi connections need no browser access.
        'batoi-uif'=>[], 'batoi'=>[],
    ];

    public static function integration(string $name): array
    {
        return self::SERVICES[$name] ?? [];
    }

    public static function supported(string $name): bool
    {
        return isset(self::SERVICES[$name]);
    }

    /** Only declarative, bounded embeds and Google Fonts can be inferred without administrator consent. */
    public static function automatic(string $directive, string $source): ?string
    {
        foreach (['maps','fonts','youtube','vimeo','facebook','instagram','linkedin'] as $service) {
            foreach (self::SERVICES[$service][$directive] ?? [] as $allowed) {
                if ($source === $allowed || (str_ends_with($allowed, '/') && str_starts_with($source, $allowed))) return $service;
            }
        }
        return null;
    }

    /** Produce one CSP host source. Never expose credentials, parameters or fragments as policy text. */
    public static function external(string $url): ?string
    {
        $url = trim($url);
        if (str_starts_with($url, '//')) $url = 'https:' . $url;
        if (strlen($url) > 4096 || !preg_match('~^https://~i', $url)
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return null;
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';
        if (isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*$/D', $host)
            || preg_match('/\.(?:local|localhost|internal|lan|home|arpa)$/D', $host)
            || strlen($path) > 512 || !preg_match('~^[/a-z0-9_@.+:=!-]*$~iD', $path)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) return null;
        return 'https://' . $host . $path;
    }
}
