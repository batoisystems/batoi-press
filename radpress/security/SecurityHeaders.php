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
        $preview = CspPolicy::preview($request);
        $policy = $customPolicy ? (string)$settings['content_security_policy'] : ($mode === 'off' || $preview ? ''
            : (new CspPolicy())->build($config, $request, $response, $mode === 'enforce' && self::https($request)));
        if ($preview) {
            $candidate = (new CspPolicy())->build($config, $request, $response, self::https($request));
            $policy = $customPolicy && $policy !== '' && $mode === 'enforce' ? $policy . ', ' . $candidate : $candidate;
            $mode = 'enforce';
        }
        if ($policy !== '' && $mode !== 'off') {
            $header = $mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $policy = preg_replace('/[\r\n]+/', ' ', $policy) ?? $policy;
            $existing = '';
            foreach ($response->headers() as $name => $value) {
                if (strcasecmp($name, $header) === 0) { $existing = (string)$value; $header = $name; }
            }
            // Multiple CSP policies are intersected by browsers; never replace a route's sandbox.
            if ($existing !== $policy && !str_ends_with($existing, ', ' . $policy)) {
                $response = $response->withHeader($header, $existing !== '' ? $existing . ', ' . $policy : $policy);
            }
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

    private static function https(Request $request): bool
    {
        $https = strtolower((string)($request->server['HTTPS'] ?? ''));
        $forwarded = strtolower((string)($request->server['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return ($https !== '' && $https !== 'off') || $forwarded === 'https';
    }
}
