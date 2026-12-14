<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

/** Rebuild an allowlisted tree; never return unparsed source attributes. */
final class SafeHtml
{
    private const TAGS = ['main','header','footer','nav','section','article','aside','p','div','span','br','h1','h2','h3','h4','h5','h6','ul','ol','li','strong','b','em','i','del','mark','small','sub','sup','abbr','a','blockquote','code','pre','img','iframe','figure','figcaption','hr','table','caption','thead','tbody','tfoot','tr','th','td','form','fieldset','legend','label','input','button','select','option','textarea','video','audio','source','track'];
    private const DROP = ['script','style','object','embed','svg','math','template'];
    private const VOID = ['br','hr','img','input','source','track'];
    private const TABLE_VIEW_WRAPPERS = ['article','aside','div','figure','section'];
    private const LOCAL_ACTIONS = [
        'modal' => ['open','close','toggle'], 'drawer' => ['open','close','toggle'], 'offcanvas' => ['open','close','toggle'],
        'popover' => ['open','close','toggle'], 'dropdown' => ['open','close','toggle'], 'collapse' => ['toggle'],
        'alert' => ['close'], 'toast' => ['close'],
    ];
    private const CONTENT_TARGET = '[data-bp-uif-content-target]';

    /** Normalize the optional content_data_attributes section of a trusted theme manifest. */
    public static function normalizeThemeAttributes(mixed $rules): array
    {
        if (!is_array($rules) || count($rules) > 32) {
            throw new \RuntimeException('Theme content data attributes must define at most 32 rules.');
        }
        foreach ($rules as $name => $rule) {
            if (!is_string($name) || strlen($name) > 80 || !preg_match('/^data-theme-[a-z][a-z0-9]*(?:-[a-z0-9]+)+$/D', $name)
                || !is_array($rule) || array_diff(array_keys($rule), ['elements', 'type', 'values']) !== []) {
                throw new \RuntimeException('Invalid theme content data attribute declaration.');
            }
            $elements = $rule['elements'] ?? null;
            if (!is_array($elements) || !array_is_list($elements) || $elements === [] || count($elements) > 16) {
                throw new \RuntimeException('Theme content data attributes must name 1 to 16 supported HTML elements.');
            }
            foreach ($elements as $tag) {
                if (!in_array($tag, self::TAGS, true)) throw new \RuntimeException('Invalid theme content data attribute element.');
            }
            $type = $rule['type'] ?? null;
            if (!in_array($type, ['token', 'integer', 'boolean', 'enum', 'text'], true)) {
                throw new \RuntimeException('Invalid theme content data attribute value type.');
            }
            if ($type === 'enum') {
                $values = $rule['values'] ?? null;
                if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 32) {
                    throw new \RuntimeException('Theme content data attribute enums must define 1 to 32 allowed tokens.');
                }
                foreach ($values as $value) {
                    if (!is_string($value) || !self::themeToken($value)) throw new \RuntimeException('Invalid theme content data attribute enum token.');
                }
            } elseif (array_key_exists('values', $rule)) {
                throw new \RuntimeException('Only theme content data attribute enums may declare allowed values.');
            }
        }
        return $rules;
    }

    public static function sanitize(string $source, array $themeAttributes = []): string
    {
        if (!class_exists(\DOMDocument::class)) {
            return nl2br(htmlspecialchars(strip_tags($source), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        }
        if (strlen($source) > 1048576) throw new \RuntimeException('HTML exceeds the 1 MiB limit.');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8"><!doctype html><html><body>' . $source . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $body = $dom->getElementsByTagName('body')->item(0);
            if ($body === null) return '';
            $targets = [];
            if (stripos($source, 'data-uif-target') !== false) {
                foreach ($body->getElementsByTagName('*') as $element) {
                    $id = $element->getAttribute('id');
                    if ($id === '') continue;
                    $targets[$id] = array_key_exists($id, $targets) ? null : self::presentationRoot($element);
                }
            }
            return trim(self::children($body, 0, $themeAttributes, $targets));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function children(\DOMNode $node, int $depth, array $themeAttributes, array $targets): string
    {
        if ($depth > 80) return '';
        $html = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) { $html .= self::e($child->nodeValue ?? ''); continue; }
            if (!$child instanceof \DOMElement) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP, true)) continue;
            if (!in_array($tag, self::TAGS, true)) { $html .= self::children($child, $depth + 1, $themeAttributes, $targets); continue; }
            $attributes = '';
            foreach ($child->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = $attribute->value;
                if ($tag === 'iframe' && $name === 'loading') continue;
                if (in_array($tag, ['video','audio'], true) && in_array($name, ['controls','preload'], true)) continue;
                if (in_array($name, ['href','src','action','formaction','poster','cite'], true)) {
                    if (!self::url($value, $name === 'href') || ($tag === 'iframe' && !str_starts_with(strtolower($value), 'https://'))) continue;
                } elseif ($name === 'style') {
                    $value = self::css($value);
                    if ($value === '') continue;
                } elseif ($name === 'target') {
                    if (!in_array($value, ['_blank','_self'], true)) continue;
                } elseif (str_starts_with($name, 'data-theme-')) {
                    if (!isset($themeAttributes[$name]) || !self::validThemeAttribute($themeAttributes[$name], $tag, $value)) continue;
                } elseif (!in_array($name, ['class','id','title','alt','width','height','name','type','value','placeholder','for','rows','cols','maxlength','minlength','min','max','step','pattern','autocomplete','method','enctype','role','tabindex','colspan','rowspan','scope','datetime','lang','dir','label','kind','srclang','preload','controls','muted','loop','playsinline','default','required','checked','selected','disabled','multiple','loading','allowfullscreen'], true) && !preg_match('/^aria-[a-z-]+$/D', $name)) {
                    continue;
                }
                if ($tag === 'input' && $name === 'type' && !in_array(strtolower($value), ['text','email','tel','url','number','date','checkbox','radio','hidden','submit'], true)) $value = 'text';
                if ($name === 'method' && !in_array(strtolower($value), ['get','post'], true)) $value = 'post';
                if (strlen($value) > 8192) continue;
                $attributes .= ' ' . $name . '="' . self::e($value) . '"';
            }
            // Rebuild only the native presentation widget contract. Do not pass
            // through arbitrary UIF attributes (requests, routes, actions, etc.).
            $presentation = self::presentationAttributes($child, $targets);
            if ($tag === 'button' && !$child->hasAttribute('type') && (isset($presentation['data-uif-action'])
                || in_array($presentation['data-uif-role'] ?? '', ['tab','trigger'], true))) {
                $attributes .= ' type="button"';
            }
            foreach ($presentation as $name => $value) {
                $attributes .= ' ' . $name . '="' . self::e($value) . '"';
            }
            if ($tag === 'a') $attributes .= ' rel="noopener noreferrer"';
            if ($tag === 'iframe') {
                if (!$child->hasAttribute('src') || !self::url($child->getAttribute('src')) || !str_starts_with(strtolower($child->getAttribute('src')), 'https://')) continue;
                // YouTube needs its own origin for player storage. Never grant this
                // to arbitrary frames, especially content hosted by this installation.
                $youtube = self::youtubeEmbed($child->getAttribute('src'));
                $attributes .= ' sandbox="allow-scripts allow-presentation' . ($youtube ? ' allow-same-origin' : '') . '" referrerpolicy="strict-origin-when-cross-origin" loading="lazy"';
                if ($youtube) $attributes .= ' allow="encrypted-media; fullscreen; picture-in-picture"';
            }
            if (in_array($tag, ['audio','video'], true)) {
                $preload = $child->getAttribute('preload');
                $attributes .= ' controls preload="' . (in_array($preload, ['none','metadata','auto'], true) ? $preload : 'none') . '"';
            }
            $html .= '<' . $tag . $attributes . '>';
            // Libxml's HTML4 parser can nest fallback content below HTML5 void tags.
            $html .= self::children($child, $depth + 1, $themeAttributes, $targets);
            if (!in_array($tag, self::VOID, true)) $html .= '</' . $tag . '>';
        }
        return $html;
    }

    private static function youtubeEmbed(string $src): bool
    {
        $url = parse_url($src);
        return is_array($url)
            && strtolower((string)($url['scheme'] ?? '')) === 'https'
            && !isset($url['user']) && !isset($url['pass'])
            && ($url['port'] ?? 443) === 443
            && in_array(strtolower((string)($url['host'] ?? '')), ['youtube.com', 'www.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)
            && preg_match('~^/embed/[a-zA-Z0-9_-]+/?$~D', (string)($url['path'] ?? '')) === 1;
    }

    private static function themeToken(string $value): bool
    {
        return preg_match('/^[a-z0-9_][a-z0-9_-]{0,63}$/iD', $value) === 1;
    }

    private static function validThemeAttribute(array $rule, string $tag, string $value): bool
    {
        if (!in_array($tag, $rule['elements'], true)) return false;
        return match ($rule['type']) {
            'token' => self::themeToken($value),
            'integer' => preg_match('/^-?(?:0|[1-9]\d{0,5})$/D', $value) === 1,
            'boolean' => in_array($value, ['true', 'false'], true),
            'enum' => in_array($value, $rule['values'], true),
            'text' => strlen($value) <= 256 && preg_match('/[\x00-\x1f\x7f<>]/u', $value) === 0,
        };
    }

    /** Native presentation only: never admit arbitrary UIF actions or configuration. */
    private static function presentationAttributes(\DOMElement $element, array $targets): array
    {
        $attributes = self::galleryAttributes($element);
        $tag = strtolower($element->tagName);
        if (in_array($tag, ['table','th','td'], true)) {
            $attributes += self::tableAttributes($element, $tag);
        }
        if ($element->hasAttribute('data-uif-table-view') || $element->hasAttribute('data-uif-table-expand')) {
            $attributes += self::tableViewAttributes($element, $tag);
        }
        $icon = $element->getAttribute('data-uif-icon');
        if (in_array($tag, ['span', 'i'], true) && preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $icon)) {
            $attributes['data-uif-icon'] = $icon;
            foreach (['title', 'class'] as $suffix) {
                $value = $element->getAttribute('data-uif-icon-' . $suffix);
                if ($value !== '' && strlen($value) <= 512 && ($suffix !== 'class' || preg_match('/^[a-z0-9_ -]+$/iD', $value))) $attributes['data-uif-icon-' . $suffix] = $value;
            }
            $size = $element->getAttribute('data-uif-icon-size');
            if (preg_match('/^[1-9]\d{0,2}$/D', $size) && (int)$size <= 256) $attributes['data-uif-icon-size'] = $size;
            $hidden = $element->getAttribute('data-uif-icon-hidden');
            if (in_array($hidden, ['true', 'false'], true)) $attributes['data-uif-icon-hidden'] = $hidden;
        }
        if ($element->getAttribute('data-uif') === 'typed-text'
            && in_array($tag, ['span','strong','b','em','i','p','div','h1','h2','h3','h4','h5','h6'], true)) {
            return $attributes + self::typedTextAttributes($element);
        }

        if ($tag === 'button' && self::presentationButton($element)) {
            $target = $element->getAttribute('data-uif-target');
            $action = $element->getAttribute('data-uif-action');
            if ($target !== '' && $action !== '') {
                $target = str_ends_with($target, self::CONTENT_TARGET) ? substr($target, 0, -strlen(self::CONTENT_TARGET)) : $target;
                if (preg_match('/^#([a-zA-Z_][a-zA-Z0-9_-]{0,79})$/D', $target, $match)
                    && in_array($action, self::LOCAL_ACTIONS[$targets[$match[1]] ?? ''] ?? [], true)) {
                    $attributes['data-uif-action'] = $action;
                    $attributes['data-uif-target'] = $target . self::CONTENT_TARGET;
                }
            }
        }

        $root = $element;
        while (($kind = self::presentationRoot($root)) === null) {
            if (self::galleryRoot($root)) return $attributes;
            if (!$root->parentNode instanceof \DOMElement) return $attributes;
            $root = $root->parentNode;
        }
        if ($kind === 'tabs' || isset(self::LOCAL_ACTIONS[$kind])) {
            return $attributes + self::localComponentAttributes($element, $root, $kind);
        }
        if ($element === $root) {
            $attributes['data-uif'] = $kind;
            $states = $kind === 'accordion' ? ['expanded', 'collapsed'] : [];
            $state = $root->getAttribute('data-uif-state');
            if (in_array($state, $states, true)) $attributes['data-uif-state'] = $state;
            if ($kind === 'carousel') {
                $autoplay = $root->getAttribute('data-uif-autoplay');
                if (in_array($autoplay, ['true', 'false'], true)) $attributes['data-uif-autoplay'] = $autoplay;
                $interval = $root->getAttribute('data-uif-interval');
                if (preg_match('/^[1-9]\d{2,5}$/D', $interval) && (int)$interval >= 500 && (int)$interval <= 300000) $attributes['data-uif-interval'] = $interval;

                foreach (['data-uif-items-per-slide', 'data-uif-step'] as $name) {
                    $value = $root->getAttribute($name);
                    if (preg_match('/^[1-9]\d{0,2}$/D', $value) && (int)$value <= 100) $attributes[$name] = $value;
                }
            }
            return $attributes;
        }
        $role = $element->getAttribute('data-uif-role');
        if ($kind === 'carousel') {
            if (in_array($tag, ['article', 'div', 'figure', 'li'], true) && ($role === 'slide' || self::hasClass($element, 'uif-carousel-slide'))) {
                $attributes['data-uif-role'] = 'slide';
                $state = $element->getAttribute('data-uif-state');
                if (in_array($state, ['active', 'inactive'], true)) {
                    $attributes['data-uif-state'] = $state;
                    if ($state === 'inactive') $attributes['hidden'] = '';
                }
            }
            if (in_array($tag, ['p', 'span', 'div'], true) && $role === 'status') $attributes['data-uif-role'] = 'status';
            if ($tag === 'button') {
                $index = $element->getAttribute('data-uif-slide-to');
                if (preg_match('/^(?:0|[1-9]\d{0,3})$/D', $index)) $attributes['data-uif-slide-to'] = $index;
                elseif ($element->parentNode instanceof \DOMElement && self::hasClass($element->parentNode, 'uif-carousel-indicators')) {
                    $index = 0;
                    for ($sibling = $element->previousElementSibling; $sibling !== null; $sibling = $sibling->previousElementSibling) if (strtolower($sibling->tagName) === 'button') $index++;
                    $attributes['data-uif-slide-to'] = (string)$index;
                }
                $action = $element->getAttribute('data-uif-action') ?: strtolower(trim($element->textContent));
                if (in_array($action, ['previous', 'next', 'toggle-autoplay'], true)) $attributes['data-uif-action'] = $action;
            }
        } else {
            if ($tag === 'button' && ($role === 'trigger' || self::hasClass($element, 'uif-accordion-trigger') || $element->parentNode === $root)) $attributes['data-uif-role'] = 'trigger';
            $followsTrigger = $element->parentNode === $root && $element->previousElementSibling instanceof \DOMElement && strtolower($element->previousElementSibling->tagName) === 'button';
            if (in_array($tag, ['div', 'section'], true) && ($role === 'panel' || self::hasClass($element, 'uif-accordion-panel') || $followsTrigger)) {
                $attributes['data-uif-role'] = 'panel';
                if ($root->getAttribute('data-uif-state') !== 'expanded') $attributes['hidden'] = '';
            }
        }
        return $attributes;
    }

    private static function presentationButton(\DOMElement $element): bool
    {
        return strtolower($element->tagName) === 'button' && in_array(strtolower($element->getAttribute('type')), ['', 'button'], true);
    }

    private static function localComponentAttributes(\DOMElement $element, \DOMElement $root, string $kind): array
    {
        $role = $element->getAttribute('data-uif-role');
        $button = self::presentationButton($element);
        $tag = strtolower($element->tagName);
        if ($element === $root) {
            $attributes = ['data-uif' => $kind];
            if ($kind === 'tabs') {
                $options = ['orientation' => ['horizontal','vertical'], 'activation' => ['automatic','manual']];
            } else {
                $attributes['data-bp-uif-content-target'] = '';
                if ($element->hasAttribute('hidden')) $attributes['hidden'] = '';
                $options = match ($kind) {
                    'modal' => ['backdrop' => ['true','false'], 'keyboard' => ['true'], 'mode' => ['dismissible']],
                    'drawer', 'offcanvas' => ['mode' => ['left','right','top','bottom']],
                    'collapse' => ['state' => ['expanded','collapsed']],
                    default => [],
                };
                if ($kind === 'modal') {
                    if ($role === 'dialog') $attributes['data-uif-role'] = 'dialog';
                    if ($root->getAttribute('data-uif-backdrop') === 'static' || $root->getAttribute('data-uif-keyboard') === 'false') {
                        foreach ($root->getElementsByTagName('button') as $close) {
                            if (self::presentationButton($close) && !$close->hasAttribute('data-uif-target') && !$close->hasAttribute('disabled')
                                && $close->getAttribute('data-uif-action') === 'close' && self::insideLocalComponent($close, $root)) {
                                $options['backdrop'][] = 'static';
                                $options['keyboard'][] = 'false';
                                break;
                            }
                        }
                    }
                }
            }
            foreach ($options as $key => $allowed) {
                $name = 'data-uif-' . $key;
                $value = $element->getAttribute($name);
                if (in_array($value, $allowed, true)) $attributes[$name] = $value;
            }
            return $attributes;
        }

        $allowedRole = match ($kind) {
            'tabs' => ($button && $role === 'tab') || (in_array($tag, ['div','section','article','nav','ul','ol'], true) && in_array($role, ['tablist','tabpanel'], true)),
            'modal' => in_array($tag, ['div','section','article'], true) && in_array($role, ['dialog','backdrop','modal-body'], true),
            'drawer', 'offcanvas' => in_array($tag, ['div','section','header','footer'], true) && in_array($role, ['header','body','footer'], true),
            'dropdown', 'popover' => ($button && $role === 'trigger') || (in_array($tag, ['div','section','ul','li','a','button'], true) && in_array($role, ['panel','item','separator'], true)),
            default => false,
        };
        $attributes = $allowedRole ? ['data-uif-role' => $role] : [];
        if ($allowedRole && in_array($role, ['panel','tabpanel'], true) && $element->hasAttribute('hidden')) $attributes['hidden'] = '';
        $action = $element->getAttribute('data-uif-action');
        if ($button && !$element->hasAttribute('data-uif-target') && in_array($action, self::LOCAL_ACTIONS[$kind] ?? [], true)) {
            // Dropdown and popover triggers already have their own click handlers.
            if (!($role === 'trigger' && in_array($kind, ['dropdown','popover'], true))) $attributes['data-uif-action'] = $action;
        }
        return $attributes;
    }

    private static function insideLocalComponent(\DOMElement $element, \DOMElement $root): bool
    {
        for ($parent = $element->parentNode; $parent instanceof \DOMElement && $parent !== $root; $parent = $parent->parentNode) {
            if (in_array(strtolower($parent->tagName), self::DROP, true) || self::presentationRoot($parent) !== null || self::galleryRoot($parent)) return false;
        }
        return true;
    }

    private static function typedTextAttributes(\DOMElement $element): array
    {
        $attributes = ['data-uif' => 'typed-text'];
        $strings = $element->getAttribute('data-uif-strings');
        if ($strings !== '' && strlen($strings) <= 8192) {
            $phrases = json_decode($strings, false, 3);
            if (is_array($phrases) && count($phrases) <= 100 && count(array_filter($phrases, 'is_string')) === count($phrases)) {
                $attributes['data-uif-strings'] = $strings;
            }
        }
        foreach (['type-speed', 'delete-speed', 'pause', 'start-delay'] as $option) {
            $name = 'data-uif-' . $option;
            $value = $element->getAttribute($name);
            if (preg_match('/^(?:0|[1-9]\d{0,5})$/D', $value) && (int)$value <= 300000) $attributes[$name] = $value;
        }
        $loop = $element->getAttribute('data-uif-loop');
        if (in_array($loop, ['true', 'false'], true)) $attributes['data-uif-loop'] = $loop;
        return $attributes;
    }

    /** Preserve local table presentation and sorting. Remote and action controls are excluded. */
    private static function tableAttributes(\DOMElement $element, string $tag): array
    {
        $attributes = [];
        if ($tag === 'table') {
            $striped = $element->getAttribute('data-uif-striped');
            if (in_array($striped, ['true', 'false'], true)) $attributes['data-uif-striped'] = $striped;
            if ($element->getAttribute('data-uif') !== 'table') return $attributes;
            $attributes['data-uif'] = 'table';
            $options = [
                'mode' => ['local'],
                'responsive' => ['scroll', 'priority', 'stack'],
                'resizable' => ['true', 'false'],
                'direction' => ['asc', 'desc'],
            ];
        } else {
            $table = $element->parentNode;
            while ($table instanceof \DOMElement && strtolower($table->tagName) !== 'table') $table = $table->parentNode;
            if (!$table instanceof \DOMElement || $table->getAttribute('data-uif') !== 'table') return $attributes;
            $options = ['hide' => ['sm', 'md'], 'align' => ['end']];
            if ($tag === 'td' && $element->hasAttribute('data-uif-value')) {
                $value = $element->getAttribute('data-uif-value');
                if (strlen($value) <= 256) $attributes['data-uif-value'] = $value;
            }
            if ($tag === 'th') {
                $options['type'] = ['text', 'number', 'date', 'currency', 'status'];
                $options['priority'] = ['1', '2', '3', '4', '5'];
                $label = $element->getAttribute('data-uif-label');
                if ($label !== '' && strlen($label) <= 256) $attributes['data-uif-label'] = $label;
            }
        }
        foreach ($options as $option => $allowed) {
            $name = 'data-uif-' . $option;
            $value = $element->getAttribute($name);
            if (in_array($value, $allowed, true)) $attributes[$name] = $value;
        }
        if ($tag !== 'td' && $element->hasAttribute('data-uif-sort')) {
            $sort = $element->getAttribute('data-uif-sort');
            if (preg_match('/^[a-z0-9_-]{0,64}$/iD', $sort)) $attributes['data-uif-sort'] = $sort;
        }
        return $attributes;
    }

    private static function tableViewAttributes(\DOMElement $element, string $tag): array
    {
        $isButton = $tag === 'button';
        if ($isButton && (!$element->hasAttribute('data-uif-table-expand') || strtolower($element->getAttribute('type')) !== 'button')) {
            return [];
        }
        $wrapper = $isButton ? $element->parentNode : $element;
        while ($isButton && $wrapper instanceof \DOMElement && !$wrapper->hasAttribute('data-uif-table-view')) {
            $wrapper = $wrapper->parentNode;
        }
        if (!$wrapper instanceof \DOMElement || !$wrapper->hasAttribute('data-uif-table-view')
            || !in_array(strtolower($wrapper->tagName), self::TABLE_VIEW_WRAPPERS, true)) {
            return [];
        }
        $tables = $wrapper->getElementsByTagName('table');
        if ($tables->length !== 1 || $tables->item(0)->getAttribute('data-uif') !== 'table') return [];
        if (!$isButton) return ['data-uif-table-view' => ''];

        $restoreLabel = $element->getAttribute('data-uif-table-expand');
        return ['data-uif-table-expand' => strlen($restoreLabel) <= 256 ? $restoreLabel : ''];
    }

    private static function presentationRoot(\DOMElement $element): ?string
    {
        $tag = strtolower($element->tagName);
        $kind = $element->getAttribute('data-uif');
        if (in_array($tag, self::TABLE_VIEW_WRAPPERS, true) && ($kind === 'tabs' || isset(self::LOCAL_ACTIONS[$kind]))) return $kind;
        if (!in_array($tag, ['div', 'section', 'article'], true)) return null;
        if (self::hasClass($element, 'uif-carousel') || $element->getAttribute('data-uif') === 'carousel') return 'carousel';
        if (self::hasClass($element, 'uif-accordion') || self::hasClass($element, 'component-accordion') || $element->getAttribute('data-uif') === 'accordion') return 'accordion';
        return null;
    }

    /** Restore legacy galleries, including bodies previously saved without data attributes. */
    private static function galleryAttributes(\DOMElement $element): array
    {
        $root = $element;
        while (!self::galleryRoot($root)) {
            if (!$root->parentNode instanceof \DOMElement) return [];
            $root = $root->parentNode;
        }
        $tag = strtolower($element->tagName);
        if ($element === $root) return ['data-uif' => 'lightbox'];

        $role = strtolower($element->getAttribute('data-uif-role'));
        if ($tag === 'div' && (self::hasClass($element, 'uif-lightbox-dialog') || $role === 'dialog')) {
            return ['data-uif-role' => 'dialog', 'hidden' => ''];
        }
        if ($tag === 'img' && (self::hasClass($element, 'uif-lightbox-image') || $role === 'image')) {
            return ['data-uif-role' => 'image'];
        }
        if (in_array($tag, ['p', 'div', 'span'], true) && ($role === 'caption' || self::hasClass($element, 'uif-lightbox-caption'))) {
            return ['data-uif-role' => 'caption'];
        }
        if ($tag === 'a' && ($role === 'item' || ($element->parentNode instanceof \DOMElement && self::hasClass($element->parentNode, 'uif-masonry-item')))) {
            $attributes = ['data-uif-role' => 'item'];
            foreach (['data-uif-caption', 'data-uif-alt', 'data-uif-src'] as $name) {
                $value = $element->getAttribute($name);
                if ($element->hasAttribute($name) && strlen($value) <= 8192 && ($name !== 'data-uif-src' || self::url($value))) $attributes[$name] = $value;
            }
            return $attributes;
        }
        if ($tag === 'button') {
            $parent = $element->parentNode;
            while ($parent instanceof \DOMElement && $parent !== $root) {
                if (self::hasClass($parent, 'uif-lightbox-dialog') || $parent->getAttribute('data-uif-role') === 'dialog') {
                    $action = strtolower($element->getAttribute('data-uif-action') ?: trim($element->textContent));
                    return in_array($action, ['previous', 'close', 'next'], true) ? ['data-uif-action' => $action] : [];
                }
                $parent = $parent->parentNode;
            }
        }
        return [];
    }

    private static function galleryRoot(\DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), ['div', 'section', 'figure'], true)
            && (self::hasClass($element, 'uif-lightbox') || $element->getAttribute('data-uif') === 'lightbox');
    }

    private static function hasClass(\DOMElement $element, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim($element->getAttribute('class'))) ?: [], true);
    }

    private static function url(string $value, bool $link = false): bool
    {
        if ($value === '' || preg_match('/[\x00-\x20\x7f<>"\\\\]/', $value)) return false;
        if (str_starts_with($value, '//')) return false;
        if (str_starts_with($value, '#') || str_starts_with($value, '/')) return true;
        if (preg_match('#^https?://#i', $value)) return filter_var($value, FILTER_VALIDATE_URL) !== false;
        if ($link && preg_match('/^(mailto|tel):[a-z0-9@+._%?=&-]+$/iD', $value)) return true;
        return !str_contains($value, ':');
    }

    private static function css(string $value): string
    {
        // CSS escapes/comments and active legacy constructs are never accepted.
        if (preg_match('/[\\\\<>\x00-\x1f]|\/\*|expression|javascript|vbscript|@|behavior|-moz-binding/i', $value)) return '';
        $safe = [];
        foreach (explode(';', $value) as $declaration) {
            if (trim($declaration) === '') continue;
            if (preg_match('/^\s*([a-z-]+)\s*:(.*)$/iD', $declaration, $parts) !== 1) continue;
            $property = strtolower($parts[1]);
            if (!preg_match('/^(?:color|background(?:-color|-image|-size|-position|-repeat|-attachment|-origin|-clip)?|position|z-index|font(?:-size|-weight|-style|-family)?|text(?:-align|-decoration|-transform)|line-height|letter-spacing|white-space|display|width|height|max-width|min-height|margin(?:-(?:top|bottom|left|right))?|padding(?:-(?:top|bottom|left|right))?|border(?:-(?:color|width|style|radius|left|right|top|bottom))?|gap|grid-template-columns|align-items|justify-content|flex(?:-direction|-wrap)?|object-fit)$/D', $property)) continue;
            if ($property === 'position' && !in_array(trim(strtolower($parts[2])), ['static', 'relative'], true)) continue;
            if ($property === 'z-index' && !preg_match('/^\s*(?:auto|-?\d{1,2}|100|-100)\s*$/D', $parts[2])) continue;
            $valid = true;
            if (preg_match_all('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', $parts[2], $urls, PREG_SET_ORDER)) {
                foreach ($urls as $url) if (!self::url($url[2])) $valid = false;
            }
            $withoutUrls = preg_replace('/url\([^)]*\)/i', '', $parts[2]) ?? '';
            if (!$valid || !preg_match('/^[a-z0-9\s#.,%()\'"+\/-]*$/iD', $withoutUrls)) continue;
            $safe[] = $declaration;
        }
        return implode(';', $safe);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
