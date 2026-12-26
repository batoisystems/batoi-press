<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use RuntimeException;

/**
 * Offline inspection of trusted theme sources, never a rendered response.
 * Theme permissions are requests. Only literal script bytes from eligible
 * layout and partial files may contribute automatic executable hashes.
 */
final class CspAnalyzer
{
    private const MAX_FILES = 1000;
    private const MAX_BYTES = 8388608;
    private const DYNAMIC = "\x1a";
    private const HELPER = "\x1b";
    private array $inputs = [];
    private array $dependencies = [];
    private array $blocked = [];
    private array $review = [];
    private array $visited = [];
    private array $declared = [];
    private array $hashes = [];
    private int $entries = 0;
    private int $bytes = 0;
    private int $references = 0;

    /** For signed in-memory packages, pass an empty directory and the verified inventory. */
    public function analyze(string $directory, array $overrides = []): array
    {
        $scan = new self();
        try {
            if ($directory !== '') {
                if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('Select an installed theme directory.');
                $scan->inventory(rtrim($directory, '/'));
            }
            foreach ($overrides as $name => $bytes) {
                if (!is_string($name) || !is_string($bytes) || !self::relative($name)) throw new RuntimeException('Invalid theme file.');
                if ($scan->text($name)) $scan->load($name, $bytes);
                elseif (!str_starts_with($name, '.')) $scan->inputs[$name] = $bytes;
                if (count($scan->inputs) > self::MAX_FILES) throw new RuntimeException('Too many theme files to inspect.');
            }
            ksort($scan->inputs);
            $scan->theme();
        } catch (\UnexpectedValueException) {
            $scan->dependencies = [];
            $scan->block('Review theme folder read permissions.');
        } catch (RuntimeException $error) {
            $scan->dependencies = [];
            $scan->block($error->getMessage());
        }
        return $scan->result();
    }

    /** Approved code fields only. The rendering call site registers the exact script body. */
    public function custom(string $css, string $js, string $component = 'page'): array
    {
        $scan = new self();
        try {
            if (strlen($css) + strlen($js) > 2097152) throw new RuntimeException('Split the custom code into smaller assets.');
            if (preg_match('~</script[\s/>]~i', $js) || preg_match('~</style[\s/>]~i', $css)) throw new RuntimeException('Remove closing HTML tags from custom code.');
            $scan->hashes[$component] = hash('sha256', serialize([$css, $js]));
            $scan->css($css, $component, 0);
            $scan->javascript($js, $component);
        } catch (RuntimeException $error) {
            $scan->dependencies = [];
            $scan->block($error->getMessage());
        }
        return $scan->result();
    }

    private function result(): array
    {
        return ['dependencies'=>array_values($this->dependencies), 'blocked'=>array_keys($this->blocked),
            'review'=>array_keys($this->review), 'files'=>array_keys($this->inputs)];
    }

    private function block(string $message): void
    {
        if (count($this->blocked) < 30) $this->blocked[$message] = true;
    }

    private function warn(string $message): void
    {
        if (count($this->review) < 30) $this->review[$message] = true;
    }

    private static function relative(string $name): bool
    {
        return strlen($name) <= 240 && preg_match('~^(?!/)(?!.*(?:^|/)\.{1,2}(?:/|$))(?!.*//)[a-z0-9_.@ /+-]+$~iD', $name);
    }

    private function inventory(string $root, string $parent = '', int $depth = 0): void
    {
        if ($depth > 12 || !is_readable($root . $parent)) throw new RuntimeException('Check theme folder depth and read permissions.');
        foreach (new \FilesystemIterator($root . $parent) as $entry) {
            if (++$this->entries > 1200) throw new RuntimeException('Too many theme files and folders to inspect.');
            $name = $entry->getFilename();
            if ($entry->isLink()) throw new RuntimeException('Remove linked files and folders before theme validation.');
            if (str_starts_with($name, '.')) continue;
            $file = ltrim($parent . '/' . $name, '/');
            if (!self::relative($file)) throw new RuntimeException('Rename unsupported theme files.');
            if ($entry->isDir()) {
                $this->inventory($root, '/' . $file, $depth + 1);
            } elseif ($entry->isFile() && $this->text($file)) {
                if (count($this->inputs) >= self::MAX_FILES) throw new RuntimeException('Too many theme files to inspect.');
                $bytes = @file_get_contents($entry->getPathname(), false, null, 0, 2097153);
                if (!is_string($bytes)) throw new RuntimeException("Cannot read $file.");
                $this->load($file, $bytes);
            } elseif ($entry->isFile() && str_starts_with($file, 'assets/')) {
                // Only read a binary asset if the security manifest declares an integrity check for it.
                if (count($this->inputs) >= self::MAX_FILES) throw new RuntimeException('Too many theme files to inspect.');
                $this->inputs[$file] = $entry;
            }
        }
    }

    private function text(string $name): bool
    {
        return $name === 'theme.json' || preg_match('~\.(?:php|html?|m?js|css|svg)$~iD', $name);
    }

    private function load(string $name, string $bytes): void
    {
        $limit = preg_match('~\.(?:php|json)$~iD', $name) ? 524288 : 2097152;
        $this->bytes += strlen($bytes) - strlen($this->inputs[$name] ?? '');
        if (strlen($bytes) > $limit || $this->bytes > self::MAX_BYTES) throw new RuntimeException("Reduce the size of $name before inspection.");
        $this->inputs[$name] = $bytes;
    }

    private function theme(): void
    {
        $theme = json_decode($this->inputs['theme.json'] ?? '{}', true, 32);
        if (!is_array($theme)) throw new RuntimeException('Supply a valid theme.json.');
        if (array_key_exists('security', $theme)) $this->manifest($theme['security']);
        foreach (['styles'=>'css','scripts'=>'js'] as $group => $type) {
            foreach ((array)($theme['assets'][$group] ?? []) as $entry) {
                $file = is_array($entry) ? ($entry['file'] ?? '') : $entry;
                if (!is_string($file) || !self::relative($file) || !isset($this->inputs['assets/' . $file])
                    || !preg_match($type === 'css' ? '/\.css$/iD' : '/\.m?js$/iD', $file)) {
                    throw new RuntimeException("Check the $group inventory in theme.json.");
                }
                $this->asset('assets/' . $file, 0);
            }
        }
        foreach ($this->inputs as $name => $bytes) {
            if (preg_match('~^(layouts|partials)/.+\.(?:php|html?)$~iD', $name)) $this->template($name, $bytes);
            elseif (preg_match('~^assets/.*\.svg$~iD', $name)) $this->template($name, $bytes, true);
        }
    }

    private function asset(string $name, int $depth): void
    {
        if (isset($this->visited[$name])) return;
        if ($depth > 8) throw new RuntimeException('Reduce nested imports to eight levels or fewer.');
        $this->visited[$name] = true;
        if (str_ends_with(strtolower($name), '.css')) $this->css($this->inputs[$name], $name, $depth);
        elseif (preg_match('/\.m?js$/iD', $name)) $this->javascript($this->inputs[$name], $name, $depth);
    }

    private function manifest(mixed $security): void
    {
        if (!is_array($security) || ($security['schema'] ?? null) !== 1 || array_diff(array_keys($security), ['schema','dependencies','integrations'])) {
            throw new RuntimeException('Use security schema 1 in theme.json. Security declarations may only request dependencies and integrations.');
        }
        foreach (['dependencies','integrations'] as $key) {
            $list = array_key_exists($key, $security) ? $security[$key] : [];
            if (!is_array($list) || !array_is_list($list) || count($list) > 64) throw new RuntimeException("Supply a list of up to 64 $key.");
        }
        foreach ($security['dependencies'] ?? [] as $n => $request) {
            $invalid = new RuntimeException('Check security dependency ' . ($n + 1) . ' in theme.json. Use a valid resource type, component, source, purpose and scope.');
            if (!is_array($request) || array_diff(array_keys($request), ['type','source','component','purpose','required','integrity','layouts','pages','directive'])) throw $invalid;
            foreach (['type','source','component','purpose'] as $key) {
                if (!is_string($request[$key] ?? null) || trim($request[$key]) === '' || preg_match('/[\x00-\x1f\x7f]/', $request[$key])) throw $invalid;
            }
            $component = $request['component'];
            $type = $request['type'];
            $source = $request['source'];
            $directive = CspSources::DIRECTIVES[$type] ?? '';
            if (!$this->text($component) || !isset($this->inputs[$component]) || !$directive || !is_bool($request['required'] ?? null)
                || strlen($request['purpose']) > 180 || (array_key_exists('directive', $request) && $request['directive'] !== $directive)) throw $invalid;
            foreach (['pages','layouts'] as $key) {
                if (!array_key_exists($key, $request)) continue;
                if (!is_array($request[$key]) || !array_is_list($request[$key]) || count($request[$key]) > 32) throw $invalid;
                foreach ($request[$key] as $scope) {
                    if (!is_string($scope) || strlen($scope) > 180 || ($key === 'pages'
                        ? !preg_match('~^/(?:[a-z0-9_-]+/)*[a-z0-9_-]*$~iD', $scope)
                        : !preg_match('~^[a-z0-9_-]+$~iD', $scope) || !isset($this->inputs["layouts/$scope.php"]))) throw $invalid;
                }
            }
            if (array_key_exists('integrity', $request) && (!is_string($request['integrity'])
                || !preg_match('~^sha256-[a-zA-Z0-9+/]{43}=$~D', $request['integrity']))) throw $invalid;
            if (str_starts_with($source, 'assets/')) {
                if (!isset($this->inputs[$source]) || !self::relative($source) || !match ($type) {
                    'script','worker'=>preg_match('/\.m?js$/iD', $source),
                    'style'=>preg_match('/\.css$/iD', $source),
                    'font'=>preg_match('/\.(woff2?|ttf|otf|eot)$/iD', $source),
                    'image'=>preg_match('/\.(png|jpe?g|gif|svg|avif|webp)$/iD', $source),
                    'media'=>preg_match('/\.(mp3|wav|ogg|m4a|mp4|webm|mov)$/iD', $source),
                    default=>false,
                }) throw $invalid;
                if (isset($request['integrity'])) {
                    $bytes = $this->inputs[$source];
                    $hash = is_string($bytes) ? hash('sha256', $bytes, true) :
                        (!$bytes->isLink() && $bytes->isFile() && $bytes->getSize() <= 5242880 ? hash_file('sha256', $bytes->getPathname(), true) : false);
                    if (!$hash || 'sha256-' . base64_encode($hash) !== $request['integrity']) throw new RuntimeException("Integrity check failed for $source.");
                }
                $this->asset($source, 0);
                continue;
            }
            $source = CspSources::external($source);
            if (!$source || $source !== $request['source']) throw $invalid;
            $key = $component . '|' . $directive . '|' . $source;
            if (isset($this->declared[$key])) throw $invalid;
            $this->declared[$key] = $request;
            $this->dependency($type, $source, $component, 'manifest');
        }
        foreach ($security['integrations'] ?? [] as $service) {
            if (!is_string($service) || !CspSources::supported($service)) throw new RuntimeException('Choose a supported integration or declare its exact source.');
            foreach (CspSources::integration($service) as $directive => $sources) {
                $type = array_search($directive, CspSources::DIRECTIVES, true);
                foreach ($sources as $url) $this->dependency($type, $url, 'theme.json', 'integration', ['purpose'=>$service]);
            }
        }
    }

    private function dependency(string $type, string $source, string $component, string $provenance, array $details = []): void
    {
        $inline = $type === 'inline-script';
        $directive = $inline ? 'script-src' : CspSources::DIRECTIVES[$type];
        $key = $component . '|' . $directive . '|' . $source;
        $request = $this->declared[$key] ?? $details;
        $this->hashes[$component] ??= hash('sha256', $this->inputs[$component] ?? '');
        $service = CspSources::automatic($directive, $source);
        $scope = preg_match('~^layouts/([a-z0-9_-]+)\.php$~iD', $component, $match) && $match[1] !== 'base' ? [$match[1]] : [];
        $this->dependencies[$key] = [
            'type'=>$type, 'source'=>$source, 'directive'=>$directive, 'component'=>$component,
            'component_hash'=>$this->hashes[$component],
            'purpose'=>$request['purpose'] ?? ($inline ? 'Static theme script' : ($service ?: 'External ' . $type)),
            'required'=>$request['required'] ?? true, 'layouts'=>$request['layouts'] ?? $scope,
            'pages'=>$request['pages'] ?? [], 'integrity'=>$request['integrity'] ?? '',
            'status'=>($inline || $service) ? 'auto' : 'pending',
            'provenance'=>isset($this->declared[$key]) ? 'manifest' : $provenance,
        ];
        if (count($this->dependencies) > 192) throw new RuntimeException('Reduce the number of external resources or host them locally.');
        if ($type === 'style' && $service === 'fonts') {
            foreach (CspSources::integration('fonts')['font-src'] as $font) {
                $this->dependency('font', $font, $component, 'integration', $request);
            }
        }
    }

    private function reference(string $type, string $value, string $component, string $via, int $depth = 0): void
    {
        if (++$this->references > 4096) throw new RuntimeException('Reduce the number of theme references.');
        $url = trim($value);
        if ($url === '' || str_starts_with($url, '#')) return;
        if (str_contains($url, self::DYNAMIC) || str_contains($url, '$' . '{') || str_contains($url, '{{')) {
            if (!in_array($type, ['image','media'], true)) $this->warn("Check the generated $type address in $component. It adds no permission.");
            return;
        }
        if (preg_match('~^data:~i', $url) && in_array($type, ['image','font'], true)) return;
        if (str_starts_with($url, '//') || preg_match('~^[a-z][a-z0-9.+-]*:~i', $url)) {
            $source = CspSources::external($url);
            if (!$source) {
                $this->block("Use a public HTTPS or local $type address in $component.");
                return;
            }
            $this->dependency($type, $source, $component, $via);
            return;
        }
        if (!in_array($type, ['script','style','worker'], true)) return;
        // Resolve only from the enumerated package. A relative URL is never a filesystem path.
        $local = preg_split('/[?#]/', $url, 2)[0];
        if (str_starts_with($local, '/theme-assets/')) {
            $local = preg_replace('~^/theme-assets/[^/]+/~', '', $local);
            $parent = ['assets'];
        } else {
            $parent = str_starts_with($component, 'assets/') ? explode('/', dirname($component)) : [];
        }
        if (str_starts_with($local, '/')) return;
        foreach (explode('/', $local) as $part) {
            if ($part === '.' || $part === '') continue;
            if ($part === '..') {
                if (!$parent) return;
                array_pop($parent);
            } else $parent[] = $part;
        }
        $asset = implode('/', $parent);
        if (isset($this->inputs[$asset])) $this->asset($asset, $depth + 1);
        elseif ($via === 'css' && $type === 'style') $this->warn("Check the local stylesheet imported by $component.");
    }

    /** Keep recognised local helper paths for recursive analysis, but never use helper output in a script hash. */
    private function expression(string $code): string
    {
        if (!preg_match('~^<\?(?:php\s+echo\s+|=)\s*(.*?)\s*;?\s*\?>\s*$~sD', $code, $m)) return self::DYNAMIC;
        $value = $m[1];
        if (str_starts_with($value, 'bp_attr(') && str_ends_with($value, ')')) $value = trim(substr($value, 8, -1));
        if (preg_match('~^(bp_url|bp_theme_asset)\(\s*([\'"])([a-zA-Z0-9_./-]+)\2\s*\)$~D', $value, $path)
            && !str_starts_with($path[3], '//')) {
            return self::HELPER . ($path[1] === 'bp_theme_asset' ? 'assets/' : '/') . ltrim($path[3], '/');
        }
        // The font stylesheet comes from site settings. Search and comment forms submit to Press.
        if (in_array($value, ['$fontStylesheet','$searchUrl','bp_url($discussionPath)'], true)) return self::HELPER;
        return self::DYNAMIC;
    }

    /** PHP is tokenized, not run. Mark interpolation so a PHP boundary can never be silently joined into a hash. */
    private function template(string $file, string $bytes, bool $svg = false): void
    {
        $html = str_replace(["\r\n", "\r"], "\n", $bytes);
        if (!$svg && str_contains($html, '<?')) {
            if (!function_exists('token_get_all')) {
                $this->warn("Enable PHP tokenizer to assess dynamic templates such as $file.");
                return;
            }
            $php = $html;
            $html = '';
            $block = '';
            foreach (token_get_all($php) as $token) {
                if (is_array($token) && $token[0] === T_INLINE_HTML) {
                    $html .= $token[1];
                    continue;
                }
                $block .= is_array($token) ? $token[1] : $token;
                if (!is_array($token) || $token[0] !== T_CLOSE_TAG) continue;
                $html .= $this->expression($block);
                $block = '';
            }
            if ($block !== '') $html .= self::DYNAMIC;
        }
        // Parse tags and attributes separately. Keep script raw text, including entities and whitespace, intact.
        $cursor = 0;
        while (($open = strpos($html, '<', $cursor)) !== false) {
            $cursor = $open + 1;
            if (substr($html, $open, 4) === '<!--') {
                $end = strpos($html, '-->', $open + 4);
                if ($end === false) break;
                $cursor = $end + 3;
                continue;
            }
            if (!preg_match('~\G<([a-z][a-z0-9:_-]*)(?=[\s/>])~i', $html, $matches, 0, $open)) continue;
            $tag = strtolower($matches[1]);
            $cursor = $open + strlen($matches[0]);
            $attrs = [];
            while (isset($html[$cursor])) {
                $cursor += strspn($html, " \r\n\t\f/", $cursor);
                if (($html[$cursor] ?? '') === '>') { $cursor++; break; }
                if (!preg_match('~\G([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~', $html, $attr, PREG_UNMATCHED_AS_NULL, $cursor)) {
                    throw new RuntimeException("Review the HTML attributes in $file.");
                }
                $cursor += strlen($attr[0]);
                $key = strtolower($attr[1]);
                $value = html_entity_decode($attr[2] ?? $attr[3] ?? $attr[4] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (str_starts_with($value, self::HELPER)) $value = substr($value, 1);
                if (preg_match('/^on[a-z]+$/D', $key)
                    || preg_match('/^javascript:/i', preg_replace('/[\x00-\x20]/', '', $value))
                    || $key === 'srcdoc') $this->block("Remove event handlers, script URLs and inline frames in $file. Use a local script with addEventListener.");
                $attrs[$key] ??= $value;
                if (count($attrs) > 256) throw new RuntimeException("Too many attributes in $file.");
            }
            if ($tag === 'object' || $tag === 'embed') $this->block("Replace object or embed in $file with a supported frame.");
            if (isset($attrs['style'])) $this->css($attrs['style'], $file, 0);
            if (in_array($tag, ['script','style','textarea','title','xmp','noscript','template'], true)) {
                if ($svg && $tag === 'script') { $this->block("Remove executable code from $file."); return; }
                if (!preg_match('~</' . $tag . '\s*>~i', $html, $close, PREG_OFFSET_CAPTURE, $cursor)) {
                    if ($tag === 'script') $this->block("Close the script element in $file.");
                    return;
                }
                $body = substr($html, $cursor, $close[0][1] - $cursor);
                $cursor = $close[0][1] + strlen($close[0][0]);
                if ($tag === 'style') $this->css($body, $file, 0);
                if ($tag !== 'script') continue;
                $kind = strtolower(trim(explode(';', $attrs['type'] ?? '', 2)[0]));
                if (!in_array($kind, ['', 'module', 'text/javascript','application/javascript','text/ecmascript','application/ecmascript'], true)) {
                    if (!in_array($kind, ['application/ld+json','application/json','text/plain'], true)) $this->warn("Review the script type in $file.");
                    continue;
                }
                if (isset($attrs['src'])) {
                    $this->reference('script', $attrs['src'], $file, 'template');
                } elseif (str_contains($body, self::DYNAMIC) || str_contains($body, '<?') || str_contains($body, "\0")
                    || !preg_match('//u', $body) || strpbrk(substr($html, $open, $close[0][1] - $open), self::DYNAMIC . self::HELPER) !== false) {
                    $this->block("Move generated scripts in $file into local files and pass data through escaped attributes.");
                } elseif (trim($body) !== '' && $this->javascript($body, $file)) {
                    $this->dependency('inline-script', CspManager::hash($body), $file, 'template');
                }
                continue;
            }
            $refs = match ($tag) {
                'img','input'=>['src'=>'image','formaction'=>'form'],
                'image','use'=>['href'=>'image','xlink:href'=>'image'],
                'iframe'=>['src'=>'frame'],
                'audio','video','track'=>['src'=>'media','poster'=>'image'],
                'source'=>['src'=>str_starts_with($attrs['type'] ?? '', 'image/') ? 'image' : 'media'],
                'form'=>['action'=>'form'], 'button'=>['formaction'=>'form'],
                'link'=>['href'=>match (strtolower($attrs['rel'] ?? '')) {
                    'stylesheet'=>'style', 'icon','apple-touch-icon'=>'image', 'manifest'=>'manifest',
                    'modulepreload'=>'script', 'preload'=>($attrs['as'] ?? '') === 'fetch' ? 'connect' : ($attrs['as'] ?? ''),
                    default=>'',
                }],
                default=>[],
            };
            foreach ($refs as $attr => $type) {
                if (isset($attrs[$attr], CspSources::DIRECTIVES[$type])) $this->reference($type, $attrs[$attr], $file, 'template');
            }
            if ($tag === 'iframe') {
                if (!preg_match('~</iframe\s*>~i', $html, $close, PREG_OFFSET_CAPTURE, $cursor)) return;
                $cursor = $close[0][1] + strlen($close[0][0]);
            }
            if (isset($attrs['srcset'])) {
                foreach (explode(',', $attrs['srcset']) as $item) $this->reference('image', preg_split('/\s+/', trim($item), 2)[0], $file, 'template');
            }
        }
    }

    /** Follow CSS imports in the local inventory only. Strings and comments can contain misleading url() examples. */
    private function css(string $bytes, string $component, int $depth): void
    {
        $cursor = 0;
        $fontFace = false;
        $pattern = <<<'CSS'
~(?:/\*[\s\S]*?\*/)|(?:@font-face\s*\{)|\}|(?:(@import\s+)(?:url\(\s*)?|\burl\(\s*)(?:"([^"]*)"|'([^']*)'|([^\s)'";]+))|"[^"]*"|'[^']*'~i
CSS;
        while (preg_match($pattern, $bytes, $match, PREG_UNMATCHED_AS_NULL, $cursor) === 1) {
            $cursor = strpos($bytes, $match[0], $cursor) + strlen($match[0]);
            if ($match[0] === '}') $fontFace = false;
            elseif (str_starts_with(strtolower($match[0]), '@font-face')) $fontFace = true;
            $url = $match[2] ?? $match[3] ?? $match[4] ?? null;
            if ($url === null) continue;
            $type = $match[1] !== null ? 'style' : (($fontFace || preg_match('~\.(?:woff2?|ttf|otf|eot)(?:[?#]|$)~i', $url)) ? 'font' : 'image');
            $this->reference($type, $url, $component, 'css', $depth);
        }
        if (preg_last_error() || preg_match('~(?:@import|url\()[^;\n]*\\\\~i', $bytes)) $this->warn("Review complex CSS URLs in $component.");
    }

    /** Literal JS endpoints only. No evaluation, variable substitution or origin inference from assembled URLs. */
    private function javascript(string $bytes, string $file, int $depth = 0): bool
    {
        $pattern = <<<'JS'
~//[^\r\n]*|/\*[\s\S]*?\*/|"(?:[^"\\]++|\\.)*"|'(?:[^'\\]++|\\.)*'|\x60(?:[^\x60\\]++|\\.)*\x60|\b(eval|Function|fetch|WebSocket|EventSource|sendBeacon|SharedWorker|Worker|importScripts|import|serviceWorker\.register)\s*\(\s*|\b(import|from)\s+(?=["'\x60])|\.open\(\s*["'](?:GET|POST|DELETE|PUT|PATCH|HEAD)["']\s*,\s*~
JS;
        $cursor = 0;
        $safe = true;
        while (preg_match($pattern, $bytes, $match, PREG_UNMATCHED_AS_NULL, $cursor) === 1) {
            $cursor = strpos($bytes, $match[0], $cursor) + strlen($match[0]);
            $method = $match[1] ?? $match[2] ?? (str_starts_with($match[0], '.open') ? 'fetch' : null);
            if ($method === null) continue;
            if (in_array($method, ['eval','Function'], true)) {
                $this->block("Replace dynamic code execution in $file with static functions.");
                $safe = false;
                continue;
            }
            $type = match ($method) {
                'Worker','SharedWorker','serviceWorker.register'=>'worker',
                'import','importScripts','from'=>'script', default=>'connect',
            };
            if (!preg_match('~\G(["\'\x60])([^"\'\x60\\\\\r\n]*)\1(?!\s*\+)~', $bytes, $literal, 0, $cursor)
                || str_contains($literal[2], '$' . '{')) {
                if ($method === 'fetch' && preg_match('~if\s*\(url\.origin\s*!==\s*location\.origin[^)]*\)\s*throw [^;]+;\s*const response\s*=\s*await fetch\($~D', substr($bytes, max(0, $cursor - 256), min($cursor, 256)))
                    && substr($bytes, $cursor, 4) === 'url,') continue;
                $this->warn("Confirm the dynamic $type destination in $file. Press will not grant it automatically.");
                continue;
            }
            $this->reference($type, $literal[2], $file, 'javascript', $depth);
        }
        if (preg_last_error()) throw new RuntimeException("Simplify the JavaScript in $file before validation.");
        return $safe;
    }
}
