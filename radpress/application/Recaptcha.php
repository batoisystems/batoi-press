<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

final class Recaptcha
{
    public const DEFAULT_VERSION = 'v3';

    public static function version(array $settings): string
    {
        if (($settings['recaptcha_version'] ?? null) === 'v2') return 'v2';

        // Installations that shipped only V2 stored configured keys without a version.
        if (!array_key_exists('recaptcha_version', $settings)
            && trim((string)($settings['recaptcha_site_key'] ?? '')) !== ''
            && !empty($settings['recaptcha_secret_key'])) {
            return 'v2';
        }

        return self::DEFAULT_VERSION;
    }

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
        if (self::version($settings) === 'v2') {
            return self::checkboxMarkup($key);
        }

        return '<div data-bp-recaptcha-key="' . \bp_attr($key) . '" data-bp-recaptcha-action="' . \bp_attr($action) . '">'
            . '<input type="hidden" name="g-recaptcha-response"><p role="alert" hidden></p>'
            . '<noscript><p>Enable JavaScript to complete verification and submit this form.</p></noscript></div>'
            . '<script src="' . $script . '?render=' . rawurlencode($key) . '" defer></script>'
            . '<script src="' . \bp_attr(\bp_url('/assets/js/recaptcha.js')) . '" defer></script>';
    }

    public static function upgradeBundledContactMarkup(string $html, array $settings): string
    {
        $key = trim((string)($settings['recaptcha_site_key'] ?? ''));
        if ($key === '' || self::version($settings) === 'v2') return $html;

        // A preserved copy of the bundled Contact layout can still emit this exact V2 widget.
        $legacy = self::checkboxMarkup($key);
        return str_contains($html, $legacy)
            ? str_replace($legacy, self::markup($settings, 'contact'), $html)
            : $html;
    }

    private static function checkboxMarkup(string $key): string
    {
        return '<div class="g-recaptcha" data-sitekey="' . \bp_attr($key) . '"></div>'
            . '<script src="https://www.google.com/recaptcha/api.js" async defer></script>';
    }
}
