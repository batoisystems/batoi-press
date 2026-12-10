<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

final class Recaptcha
{
    public static function accepts(mixed $result, string $version, string $action, string $baseUrl): bool
    {
        if (!is_array($result) || ($result['success'] ?? false) !== true) return false;
        if ($version !== 'v3') return true;

        $hostname = parse_url($baseUrl, PHP_URL_HOST);
        $score = $result['score'] ?? null;
        return ($result['action'] ?? null) === $action
            && (is_float($score) || is_int($score)) && $score >= 0.5 && $score <= 1
            && is_string($hostname) && is_string($result['hostname'] ?? null)
            && strcasecmp($hostname, $result['hostname']) === 0;
    }

    public static function markup(array $settings, string $action): string
    {
        $key = trim((string)($settings['recaptcha_site_key'] ?? ''));
        if ($key === '') return '';
        $script = 'https://www.google.com/recaptcha/api.js';
        if (($settings['recaptcha_version'] ?? 'v2') !== 'v3') {
            return '<div class="g-recaptcha" data-sitekey="' . \bp_attr($key) . '"></div><script src="' . $script . '" async defer></script>';
        }

        return '<div data-bp-recaptcha-key="' . \bp_attr($key) . '" data-bp-recaptcha-action="' . \bp_attr($action) . '">'
            . '<input type="hidden" name="g-recaptcha-response"><p role="alert" hidden></p>'
            . '<noscript><p>Enable JavaScript to complete verification and submit this form.</p></noscript></div>'
            . '<script src="' . $script . '?render=' . rawurlencode($key) . '" defer></script>'
            . '<script src="' . \bp_attr(\bp_url('/assets/js/recaptcha.js')) . '" defer></script>';
    }
}
