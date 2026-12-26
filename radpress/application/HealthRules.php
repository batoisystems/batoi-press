<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\Response;
use Batoi\Press\Core\SocialMetadata;
use DOMDocument;
use DOMXPath;

final class HealthRules
{
    public const RULES = [
        'missing_seo_description' => ['warning', 'Add a concise search description.'],
        'missing_image_alt' => ['error', 'Add an alt attribute. Use empty alt text for decorative images.'],
        'description_duplicate' => ['warning', 'Write a distinct effective description for this record.'],
        'sitemap_missing' => ['warning', 'Check the public route and local sitemap.'],
        'sitemap_noindex' => ['warning', 'Remove the excluded URL from the sitemap or review the exclusion.'],
        'sitemap_canonical' => ['warning', 'Align the sitemap URL with the intended canonical target.'],
        'robots_conflict' => ['warning', 'Resolve contradictory index and noindex directives.'],
        'schema_fields' => ['warning', 'Review incomplete fields on supported structured data types.'],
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

    /** Only fixed categories may cross the authenticated reporting boundary. */
    public static function cspCategory(string $directive): string
    {
        return match ($directive) {
            'script-src','script-src-attr','script-src-elem'=>'script',
            'style-src','style-src-attr','style-src-elem'=>'style',
            'img-src'=>'image', 'frame-src','frame-ancestors','child-src'=>'frame',
            'connect-src'=>'connection', 'font-src'=>'font', 'worker-src'=>'worker',
            'form-action'=>'form', 'media-src'=>'media', default=>'other',
        };
    }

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

    /** Match Studio's bounded public homepage check without making a network request. */
    public static function homepageChecks(Response $response): array
    {
        $html = $response->content();
        if ($response->status() !== 200 || trim($html) === '' || strlen($html) > 2097152
            || !class_exists(DOMDocument::class)) return [];
        $document = new DOMDocument();
        if (!@$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [];
        $xp = new DOMXPath($document);
        $has = static fn(string $query): bool => (bool)$xp->evaluate('boolean(' . $query . ')');
        $headers = array_change_key_case($response->headers());
        return [
            'title' => $has('//title[normalize-space()]'),
            'description' => $has('//meta[@name="description" and normalize-space(@content)]'),
            'canonical' => $has('//link[@rel="canonical" and normalize-space(@href)]'),
            'heading' => $has('count(//h1[normalize-space()]) = 1'),
            'alt' => !$has('//img[not(@alt)]'),
            'schema' => SocialMetadata::hasStructuredData($document),
            'subheadings' => $has('//h2[normalize-space()]'),
            'main' => $has('//main | //*[@role="main"]'),
            'hsts' => (bool)preg_match('/max-age=[1-9]/i', $headers['strict-transport-security'] ?? ''),
            'csp' => !empty($headers['content-security-policy']),
            'nosniff' => strtolower($headers['x-content-type-options'] ?? '') === 'nosniff',
            'referrer' => !empty($headers['referrer-policy']),
            'resources' => !$has('//*[starts-with(@src,"http://")] | //link[starts-with(@href,"http://")]'),
        ];
    }

    public static function inspect(string $html, string $canonical, bool $fragment = false, string $robotsHeader = ''): ?array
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
        $effective = trim($descriptions->item(0)?->getAttribute('content') ?? '');
        $effective = preg_replace('/\s+/u', ' ', $effective) ?? $effective;
        // Agent-specific directives cannot establish global indexing intent.
        $robots = preg_match('/^\s*[a-z0-9_-]+\s*:/i', $robotsHeader) ? '' : $robotsHeader;
        foreach ($xpath->query('//head/meta[@name]') as $tag) {
            if (strtolower(trim($tag->getAttribute('name'))) === 'robots') $robots .= ',' . $tag->getAttribute('content');
        }
        $tokens = preg_split('/[,\s]+/', strtolower($robots));
        $index = (bool)array_intersect(['index','all'], $tokens);
        $exclude = (bool)array_intersect(['noindex','none'], $tokens);
        $tagOutput = false;
        foreach ($xpath->query('//script[@src]') as $script) {
            if (preg_match('~^https://www\.googletagmanager\.com/gtag/js\?id=G-[A-Z0-9]{4,20}$~D', $script->getAttribute('src'))) $tagOutput = true;
        }
        foreach ($descriptions as $node) $description = $description || trim($node->getAttribute('content')) !== '';
        $canonicals = $xpath->query('//link[contains(concat(" ",normalize-space(translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"))," ")," canonical ")]');
        $canonicalMatches = $canonicals->length === 1 && trim($canonicals->item(0)->getAttribute('href')) === $canonical;
        $json = $xpath->query('//script[translate(normalize-space(@type),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="application/ld+json"]');
        $invalid = 0;
        $markup = new HealthMarkup();
        foreach ($json as $node) {
            $value = json_decode($node->textContent, false, 32);
            if (json_last_error() !== JSON_ERROR_NONE || (!is_object($value) && !is_array($value))) {
                ++$invalid;
                continue;
            }
            $markup->visit($value);
        }
        return $markup->facts($xpath, $json->length, $invalid) + [
            '_description_key' => $descriptions->length !== 1 || $effective === '' ? null
                : hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($effective) : strtolower($effective)),
            'robots' => $exclude ? ($index ? 'conflict' : 'noindex') : ($index ? 'index' : 'unspecified'),
            'nofollow' => (bool)array_intersect(['nofollow','none'], $tokens),
            'tag_output' => $tagOutput,
            '_title_key' => $title === '' ? null : hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($title) : strtolower($title)),
            'title_count' => $titles->length, 'title_present' => $title !== '',
            'description_present' => $description, 'canonical_count' => $canonicals->length,
            'canonical_matches' => $canonicalMatches, 'h1_count' => (int)$xpath->evaluate('count(//h1)'),
            'h2_present' => (bool)$xpath->evaluate('boolean(//h2)'), 'main_present' => (bool)$xpath->evaluate('boolean(//main | //*[@role="main"])'),
            'images_missing_alt' => $images, 'json_ld_blocks' => $json->length,
            'json_ld_invalid' => $invalid,
        ];
    }

    public static function renderIssues(array $facts): array
    {
        $incomplete = array_sum(array_column($facts['checks'], 'incomplete'));
        return array_filter([
            'schema_fields' => $incomplete ? [$incomplete, 0] : null,
            'robots_conflict' => $facts['robots'] === 'conflict' ? ['conflict', 'consistent'] : null,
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
