<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\WebsiteDocumentStore;
use RuntimeException;

final class PageRegions
{
    public const FIELDS = ['header' => 'header_variant', 'footer' => 'footer_variant'];
    private const MAX_TEMPLATE_BYTES = 65536;

    private readonly HtmlContent $html;

    public function __construct(private readonly Paths $paths, ?array $site = null)
    {
        $this->html = new HtmlContent($paths, $site);
    }

    public function library(): array
    {
        return (new WebsiteDocumentStore($this->paths))->read('page-regions');
    }

    public function save(array $input, string $revision): string
    {
        $store = new WebsiteDocumentStore($this->paths);
        $library = $store->read('page-regions');
        if (!hash_equals(ContentRevision::for($library), $revision)) {
            throw new RuntimeException('The library changed. Reload before saving.');
        }

        $kind = $input['kind'] ?? '';
        $id = $input['id'] ?? '';
        if (!is_string($kind) || !isset(self::FIELDS[$kind]) || !is_string($id)
            || ($id !== '' && !isset($library[$kind][$id]))) {
            throw new RuntimeException('Choose a valid header or footer.');
        }

        $name = $this->text($input, 'name', 100);
        $existing = $library[$kind][$id] ?? [];
        $templateSource = $this->text($input + ['template_html' => $existing['template_html'] ?? ''], 'template_html', self::MAX_TEMPLATE_BYTES);
        $templateHtml = $this->template($kind, $templateSource);
        $title = $this->text($input, 'title', 150);
        $description = $this->text($input, 'description', 1000);
        $links = [];
        $linkText = $this->text($input, 'links', 6000);
        foreach (preg_split('/\R/u', $linkText) ?: [] as $line) {
            if (trim($line) === '') continue;
            [$label, $url] = array_map('trim', array_pad(explode('|', $line, 2), 2, ''));
            if ($label === '' || strlen($label) > 100 || !self::validUrl($url) || count($links) >= 12) {
                throw new RuntimeException('Enter up to 12 links in Label | URL format. Use a local path or an HTTP(S) URL.');
            }
            $links[] = ['label' => $label, 'url' => $url];
        }
        if ($name === '' || ($title === '' && $description === '' && $links === [] && $templateHtml === '')) {
            throw new RuntimeException('Enter a name and add a title, text, a link, or a custom HTML template.');
        }
        $id = $id !== '' ? $id : 'region-' . bin2hex(random_bytes(8));
        $library[$kind][$id] = compact('name', 'title', 'description', 'links');
        if ($templateHtml !== '') $library[$kind][$id]['template_html'] = $templateHtml;
        $store->commit('page-regions', $library, $revision);
        return $id;
    }

    private function template(string $kind, string $source): string
    {
        if ($source === '') return '';
        if (str_contains($source, '<?')) throw new RuntimeException('Enter HTML markup in the template field.');
        $html = $this->html->sanitize($source);
        if ($html === '') throw new RuntimeException('Add supported HTML to the template.');
        if (strlen($html) > self::MAX_TEMPLATE_BYTES) throw new RuntimeException('Shorten the HTML template to 64 KiB or less.');
        $other = $kind === 'header' ? 'footer' : 'header';
        if (preg_match('~<(?:main|' . $other . ')\b~i', $html)
            || (preg_match('~<' . $kind . '\b~i', $html) && $this->landmark($html, $kind) !== [0, strlen($html)])) {
            throw new RuntimeException('Use a single outer <' . $kind . '> element or enter its inner markup.');
        }
        return $html;
    }

    public function selections(array $input, array $existing = []): array
    {
        $values = [];
        $library = null;
        foreach (self::FIELDS as $kind => $field) {
            $value = $input[$field] ?? $existing[$field] ?? 'default';
            if ($value === 'default' || $value === 'hidden') {
                $values[$field] = $value;
                continue;
            }
            $library ??= $this->library();
            if (!is_string($value) || !isset($library[$kind][$value])) {
                throw new RuntimeException('Choose an available page ' . $kind . ' or use the site default.');
            }
            $values[$field] = $value;
        }
        return $values;
    }

    private static function themeKey(string $slug): string
    {
        $family = DeliveryPackage::EXCHANGE_THEMES[$slug]['slug'] ?? null;
        return $family === null ? $slug : 'exchange:' . $family;
    }

    public function themeDefaults(string $slug): array
    {
        if (!is_file($this->paths->contentPath('layout/theme-layouts.json'))) return [];
        return (new WebsiteDocumentStore($this->paths))->read('theme-layouts')[self::themeKey($slug)]['current'] ?? [];
    }

    public function themeLayout(string $slug): array
    {
        $layouts = (new WebsiteDocumentStore($this->paths))->read('theme-layouts');
        return ['revision' => ContentRevision::for($layouts)] + ($layouts[self::themeKey($slug)] ?? [])
            + ['current' => $this->selections([]), 'history' => []];
    }

    /** History restores selections. Shared library entries remain independently editable. */
    public function saveLayout(string $slug, array $input, string $revision, string $actor): void
    {
        $store = new WebsiteDocumentStore($this->paths);
        $layouts = $store->read('theme-layouts');
        $key = self::themeKey($slug);
        $layout = $layouts[$key] ?? ['current' => $this->selections([]), 'history' => []];
        if (!hash_equals(ContentRevision::for($layouts), $revision)) throw new RuntimeException('Theme settings changed. Reload before saving.');
        $next = match ($input['action'] ?? '') {
            'reset' => $this->selections([]),
            'restore' => $this->selections($layout['history'][$input['version'] ?? '']['selection'] ?? throw new RuntimeException('Version unavailable.')),
            'save' => $this->selections($input),
            default => throw new RuntimeException('Unknown theme action.'),
        };
        if ($next === $layout['current']) return;
        $history = [bin2hex(random_bytes(8)) => [
            'selection' => $layout['current'], 'changed_by' => $actor, 'at' => gmdate('Y-m-d H:i:s'),
        ]] + $layout['history'];
        $layouts[$key] = ['current' => $next, 'history' => array_slice($history, 0, 10, true)];
        $store->commit('theme-layouts', $layouts, $revision);
    }

    public function replacements(array $page, array $defaults = []): array
    {
        $replacements = [];
        $library = null;
        foreach (self::FIELDS as $kind => $field) {
            $value = $page[$field] ?? 'default';
            if ($value === 'default') $value = $defaults[$field] ?? 'default';
            if ($value === 'hidden') {
                $replacements[$kind] = '';
            } elseif (is_string($value) && $value !== 'default') {
                $library ??= $this->library();
                $region = $library[$kind][$value] ?? null;
                if (is_array($region)) $replacements[$kind] = $this->markup($kind, $region);
            }
        }
        return $replacements;
    }

    /** Replace only unambiguous landmarks on the corresponding side of the page content. */
    public function apply(string $html, string $start, string $end, array $replacements): array
    {
        $left = strpos($html, $start);
        $right = strpos($html, $end);
        if ($left === false || $right === false || $right < $left
            || substr_count($html, $start) !== 1 || substr_count($html, $end) !== 1) {
            return [str_replace([$start, $end], '', $html), array_keys($replacements)];
        }
        $parts = [
            'header' => substr($html, 0, $left),
            'content' => substr($html, $left + strlen($start), $right - $left - strlen($start)),
            'footer' => substr($html, $right + strlen($end)),
        ];
        $missing = [];
        foreach ($replacements as $kind => $replacement) {
            $range = $this->landmark($parts[$kind], $kind);
            if ($range === null) $missing[] = $kind;
            else $parts[$kind] = substr_replace($parts[$kind], $replacement, $range[0], $range[1]);
        }
        return [implode('', $parts), $missing];
    }

    private function landmark(string $markup, string $kind): ?array
    {
        // Skip comments and raw-text elements. Preserve the bytes of unrelated theme markup.
        $attributes = "(?:[^>\"']++|\"[^\"]*\"|'[^']*')*";
        $pattern = '~<!--.*?-->|<(script|style|textarea|title|template)\b' . $attributes
            . '>.*?</\1\s*>|<(/?)' . $kind . '(?=[\s>])' . $attributes
            . '>|</?[a-z][a-z0-9:-]*(?=[\s/>])' . $attributes . '>~is';
        preg_match_all($pattern, $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $start = null;
        $range = null;
        foreach ($matches as $match) {
            if (!isset($match[2])) continue;
            if ($match[2][0] === '') {
                if ($start !== null || $range !== null) return null;
                $start = $match[0][1];
            } else {
                if ($start === null) return null;
                $range = [$start, $match[0][1] + strlen($match[0][0]) - $start];
                $start = null;
            }
        }
        return $start === null ? $range : null;
    }

    private function markup(string $kind, array $region): string
    {
        $source = $region['template_html'] ?? '';
        if (is_string($source) && $source !== '' && strlen($source) <= self::MAX_TEMPLATE_BYTES) {
            try {
                $template = $this->template($kind, $source);
                $html = $this->landmark($template, $kind) === [0, strlen($template)] ? $template : '<' . $kind . '>' . $template . '</' . $kind . '>';
                return function_exists('bp_localize_markup_urls') ? \bp_localize_markup_urls($html) : $html;
            } catch (RuntimeException) {
                // Older or imported templates can fall back to the structured fields.
            }
        }
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<' . $kind . ' class="bp-page-region bp-page-region-' . $kind . '">';
        if (($region['title'] ?? '') !== '') $html .= '<strong>' . $e($region['title']) . '</strong>';
        if (($region['description'] ?? '') !== '') $html .= '<p>' . nl2br($e($region['description']), false) . '</p>';
        $links = '';
        foreach ($region['links'] ?? [] as $link) {
            if (!self::validUrl($link['url'])) continue;
            $url = str_starts_with($link['url'], '/') ? \bp_url($link['url']) : $link['url'];
            $links .= '<li><a href="' . $e($url) . '">' . $e($link['label']) . '</a></li>';
        }
        if ($links !== '') $html .= '<nav aria-label="Page ' . $kind . ' navigation"><ul>' . $links . '</ul></nav>';
        return $html . '</' . $kind . '>';
    }

    private static function validUrl(string $value): bool
    {
        if ($value === '' || strlen($value) > 500 || preg_match('/[\x00-\x20\x7f]/', $value) || str_contains($value, "\\")) return false;
        if (str_starts_with($value, '/')) return !str_starts_with($value, '//');
        return preg_match('~^https?://~i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false
            && parse_url($value, PHP_URL_USER) === null;
    }

    private function text(array $input, string $field, int $limit): string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || strlen($value) > $limit || preg_match('//u', $value) !== 1) {
            throw new RuntimeException('Check the length and format of the ' . $field . ' field.');
        }
        return trim($value);
    }
}
