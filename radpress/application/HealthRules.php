<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use DOMDocument;
use DOMXPath;

final class HealthRules
{
    public const RULES = [
        'missing_seo_description' => ['warning', 'Add a concise search description.'],
        'missing_image_alt' => ['error', 'Add an alt attribute. Use empty alt text for decorative images.'],
        'title_missing' => ['warning', 'Review the SEO title and active layout.'],
        'title_duplicate' => ['warning', 'Give this public record a distinct effective title.'],
        'title_multiple' => ['warning', 'Review the active layout for duplicate title elements.'],
        'description_missing' => ['warning', 'Review the SEO description and active layout.'],
        'canonical_missing' => ['warning', 'Review the canonical tag in the active layout.'],
        'canonical_conflict' => ['warning', 'Review the canonical tag and configured Base URL.'],
        'h1_missing' => ['warning', 'Review the page heading and active layout.'],
        'h1_multiple' => ['warning', 'Review the heading hierarchy and keep one main H1.'],
        'h2_missing' => ['info', 'Review whether the content needs section headings.'],
        'main_missing' => ['warning', 'Review the active layout for a main landmark.'],
        'json_ld_missing' => ['info', 'Review whether structured data applies to this content.'],
        'json_ld_invalid' => ['warning', 'Correct invalid JSON-LD in the active layout or content.'],
        'homepage_unavailable' => ['error', 'Review the configured home page and publication settings.'],
        'homepage_render_failed' => ['error', 'Review the home-page layout in the active theme.'],
        'runtime_blocker' => ['error', 'Review Hosting Health for the failed runtime or writable-area checks.'],
        'csp_not_enforced' => ['info', 'Review application CSP configuration and compare with external response headers.'],
    ];

    public static function reportCodes(): array
    {
        return array_keys(self::RULES);
    }

    public static function missingSavedDescription(array $record): bool
    {
        return trim((string)($record['seo_description'] ?? '')) === '';
    }

    public static function missingSavedImageAlt(string $body): bool
    {
        $facts = self::inspect($body, '', true);
        return $facts === null ? preg_match('/<img\b(?![^>]*\balt\s*=)[^>]*>/i', $body) === 1
            : $facts['images_missing_alt'] > 0;
    }

    public static function inspect(string $html, string $canonical, bool $fragment = false): ?array
    {
        if (!class_exists(DOMDocument::class) || strlen($html) > 524288) return null;
        $dom = new DOMDocument();
        if (!$dom->loadHTML('<?xml encoding="UTF-8">' . ($html === '' ? '<html></html>' : $html),
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return null;
        $xpath = new DOMXPath($dom);
        $images = (int)$xpath->evaluate('count(//img[not(@alt)])');
        if ($fragment) return ['images_missing_alt' => $images];
        $titles = $xpath->query('//title');
        $title = trim($titles->item(0)?->textContent ?? '');
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
        $descriptions = $xpath->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]');
        $description = false;
        foreach ($descriptions as $node) $description = $description || trim($node->getAttribute('content')) !== '';
        $canonicals = $xpath->query('//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," canonical ")]');
        $canonicalMatches = $canonicals->length === 1 && trim($canonicals->item(0)->getAttribute('href')) === $canonical;
        $json = $xpath->query('//script[translate(normalize-space(@type),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="application/ld+json"]');
        $invalid = 0;
        $types = [];
        foreach ($json as $node) {
            $value = json_decode($node->textContent, false, 32);
            if (json_last_error() !== JSON_ERROR_NONE || (!is_object($value) && !is_array($value))) {
                ++$invalid;
                continue;
            }
            self::schemaTypes($value, $types);
        }
        ksort($types);
        return [
            '_title_key' => $title === '' ? null : hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($title) : strtolower($title)),
            'title_count' => $titles->length, 'title_present' => $title !== '',
            'description_present' => $description, 'canonical_count' => $canonicals->length,
            'canonical_matches' => $canonicalMatches, 'h1_count' => (int)$xpath->evaluate('count(//h1)'),
            'h2_present' => (bool)$xpath->evaluate('boolean(//h2)'), 'main_present' => (bool)$xpath->evaluate('boolean(//main | //*[@role="main"])'),
            'images_missing_alt' => $images, 'json_ld_blocks' => $json->length,
            'json_ld_invalid' => $invalid, 'json_ld_types' => array_keys($types),
        ];
    }

    private static function schemaTypes(mixed $node, array &$types): void
    {
        if ((!is_array($node) && !is_object($node)) || count($types) >= 50) return;
        foreach ($node as $key => $value) {
            if ($key === '@type') {
                foreach ((array)$value as $type) {
                    if (!is_string($type)) continue;
                    $type = preg_replace('#^https?://schema\.org/#D', '', $type);
                    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $type)) $types[$type] = true;
                    if (count($types) >= 50) return;
                }
            } else {
                self::schemaTypes($value, $types);
            }
        }
    }

    public static function renderIssues(array $facts): array
    {
        return array_filter([
            'title_missing' => $facts['title_present'] ? null : [false, true],
            'title_multiple' => $facts['title_count'] > 1 ? [$facts['title_count'], 1] : null,
            'description_missing' => $facts['description_present'] ? null : [false, true],
            'canonical_missing' => $facts['canonical_count'] === 0 ? [0, 1] : null,
            'canonical_conflict' => $facts['canonical_count'] > 0 && !$facts['canonical_matches'] ? [$facts['canonical_count'] > 1 ? 'multiple' : 'mismatch', 'one_matching'] : null,
            'h1_missing' => $facts['h1_count'] === 0 ? [0, 1] : null,
            'h1_multiple' => $facts['h1_count'] > 1 ? [$facts['h1_count'], 1] : null,
            'h2_missing' => $facts['h2_present'] ? null : [false, true],
            'main_missing' => $facts['main_present'] ? null : [false, true],
            'missing_image_alt' => $facts['images_missing_alt'] > 0 ? [$facts['images_missing_alt'], 0] : null,
            'json_ld_missing' => $facts['json_ld_blocks'] === 0 ? [0, 'review_if_applicable'] : null,
            'json_ld_invalid' => $facts['json_ld_invalid'] > 0 ? [$facts['json_ld_invalid'], 0] : null,
        ]);
    }
}
