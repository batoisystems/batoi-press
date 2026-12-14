<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Core\Config;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;

final class SecurityHeaders
{
    public static function apply(Response $response, Request $request, Config $config): Response
    {
        $settings = is_array($config->security()['headers'] ?? null) ? $config->security()['headers'] : [];
        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', (string)($response->headers()['Referrer-Policy'] ?? $settings['referrer_policy'] ?? 'strict-origin-when-cross-origin'))
            ->withHeader('Permissions-Policy', (string)($settings['permissions_policy'] ?? 'camera=(), microphone=(), geolocation=(), payment=()'));

        $mode = strtolower((string)($settings['csp_mode'] ?? 'report-only'));
        $customPolicy = array_key_exists('content_security_policy', $settings);
        $policy = (string)($settings['content_security_policy'] ?? self::defaultPolicy($request, $config, $mode === 'enforce'));
        if (!$customPolicy) {
            // An in-place update can load this class after an older Response was instantiated.
            // Missing hash support must fail closed, not turn a successful update into a fatal error.
            $policy = self::withInlineScriptHashes($policy, method_exists($response, 'inlineScriptHashes') ? $response->inlineScriptHashes() : []);
        }
        if ($policy !== '' && $mode !== 'off') {
            $header = $mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $policy = preg_replace('/[\r\n]+/', ' ', $policy) ?? $policy;
            $existing = (string)($response->headers()[$header] ?? '');
            // Multiple CSP policies are intersected by browsers; never replace a route's sandbox.
            $response = $response->withHeader($header, $existing !== '' ? $existing . ', ' . $policy : $policy);
        }
        if (self::https($request) && ($settings['hsts'] ?? true) === true) {
            $maxAge = max(300, min(63072000, (int)($settings['hsts_max_age'] ?? 31536000)));
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=' . $maxAge);
        }
        return $response;
    }

    public static function configured(Config $config): array
    {
        $settings = (array)($config->security()['headers'] ?? []);
        $mode = strtolower((string)($settings['csp_mode'] ?? 'report-only'));
        if (array_key_exists('content_security_policy', $settings) && trim((string)$settings['content_security_policy']) === '') $mode = 'off';
        $referrer = strtolower((string)($settings['referrer_policy'] ?? 'strict-origin-when-cross-origin'));
        return [
            'state' => 'complete', 'reason' => null,
            'configured_csp_mode' => in_array($mode, ['off', 'report-only', 'enforce'], true) ? $mode : 'unknown',
            'configured_hsts' => ($settings['hsts'] ?? true) === true,
            'configured_hsts_max_age' => max(300, min(63072000, (int)($settings['hsts_max_age'] ?? 31536000))),
            'configured_referrer_policy' => in_array($referrer, ['no-referrer', 'no-referrer-when-downgrade', 'origin',
                'origin-when-cross-origin', 'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url'], true) ? $referrer : 'unknown',
            'configured_mime_policy' => 'nosniff',
        ];
    }

    private static function defaultPolicy(Request $request, Config $config, bool $enforced): string
    {
        $integrations = $config->integrations();
        $scriptSources = ["'self'", 'https://cdn.jsdelivr.net'];
        $connectSources = ["'self'"];
        $frameSources = ['https://www.youtube.com', 'https://youtube.com', 'https://www.youtube-nocookie.com', 'https://youtube-nocookie.com', 'https://player.vimeo.com'];
        if (str_starts_with($request->path, '/admin/')) $frameSources[] = "'self'"; // Sandboxed source-editor previews.
        $styleSources = ["'self'", "'unsafe-inline'"];
        $fontSources = ["'self'", 'data:'];
        if (preg_match('/^G-[A-Z0-9]{4,20}$/', strtoupper((string)($integrations['analytics_measurement_id'] ?? ''))) === 1) {
            $scriptSources[] = 'https://www.googletagmanager.com';
            $connectSources[] = 'https://*.google-analytics.com';
        }
        if (trim((string)($integrations['recaptcha_site_key'] ?? '')) !== '' || ($integrations['recaptcha_custom_theme'] ?? false) === true) {
            $scriptSources[] = 'https://www.google.com/recaptcha/';
            $scriptSources[] = 'https://www.gstatic.com/recaptcha/';
            $connectSources[] = 'https://www.google.com/recaptcha/';
            $frameSources[] = 'https://www.google.com/recaptcha/';
            $frameSources[] = 'https://recaptcha.google.com/recaptcha/';
        }
        if (($integrations['google_maps_embed'] ?? false) === true) {
            // Support shared Maps embeds and Embed API URLs without allowing
            // every Google page or adding Maps JavaScript permissions.
            $frameSources[] = 'https://www.google.com/maps/embed';
            $frameSources[] = 'https://www.google.com/maps/embed/';
        }
        $fontUrl = (string)($config->site()['font_stylesheet_url'] ?? '');
        $fontHost = filter_var($fontUrl, FILTER_VALIDATE_URL) ? parse_url($fontUrl, PHP_URL_HOST) : null;
        if (is_string($fontHost) && $fontHost !== '') {
            $styleSources[] = 'https://' . $fontHost;
            if ($fontHost === 'fonts.googleapis.com') $fontSources[] = 'https://fonts.gstatic.com';
        }
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'" . ((new \Batoi\Press\Commerce\StoreSettings($config))->read()['enabled'] ? ' https://checkout.stripe.com' : ''),
            "img-src 'self' data: https:",
            'font-src ' . implode(' ', array_unique($fontSources)),
            'style-src ' . implode(' ', array_unique($styleSources)),
            'script-src ' . implode(' ', array_unique($scriptSources)),
            'connect-src ' . implode(' ', array_unique($connectSources)),
            "media-src 'self' https:",
            'frame-src ' . implode(' ', array_unique($frameSources)),
        ];
        // Browsers ignore this directive (and warn) in a report-only policy.
        if ($enforced && self::https($request)) {
            $directives[] = 'upgrade-insecure-requests';
        }
        return implode('; ', $directives);
    }

    private static function withInlineScriptHashes(string $policy, array $hashes): string
    {
        if ($hashes === []) return $policy;
        return preg_replace('/\bscript-src\s+([^;]*)/i', 'script-src $1 ' . implode(' ', array_unique($hashes)), $policy, 1) ?? $policy;
    }

    private static function https(Request $request): bool
    {
        $https = strtolower((string)($request->server['HTTPS'] ?? ''));
        $forwarded = strtolower((string)($request->server['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($https !== '' && $https !== 'off') || $forwarded === 'https';
    }
}
