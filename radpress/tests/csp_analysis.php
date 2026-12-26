<?php
declare(strict_types=1);

use Batoi\Press\Core\UifThemeKit;
use Batoi\Press\Security\{CspAnalyzer, CspSources};

require dirname(__DIR__) . '/autoload.php';

function analysisCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$scan = new CspAnalyzer();
$default = $scan->analyze(dirname(__DIR__) . '/theme/default');
analysisCheck(!$default['blocked'] && !$default['review'] && !$default['dependencies'], 'Versatile needs no external permissions.');
$kit = new UifThemeKit();
$generated = $scan->analyze('', $kit->files($kit::starter()));
analysisCheck(!$generated['blocked'] && !$generated['dependencies'], 'Generated local UIF code needs no external permission.');
$js = "\r\n  const title = 'Café &amp; News';\r\n  openSlider();\r";
$html = <<<'HTML'
<!-- <script>comment()</script> -->
<textarea><script>textOnly()</script></textarea>
<script type="text/plain">nonExecutable()</script>
<iframe src="/sample"><script>fallback()</script></iframe>
<template><script>example()</script></template>
<?php /* <script> phpComment() </script> */ ?>
<script type="application/ld+json"><?= $metadata ?></script>
<script src="https://cdn.example.org/v1/carousel.js?token=secret">unused()</script>
<link rel=stylesheet href="//fonts.googleapis.com/css2?family=Inter">
<link rel="manifest" href="//example.org/manifest.webmanifest">
<iframe src="https://www.google.com/maps/embed?pb=abc"></iframe>
<iframe src="https://www.youtube-nocookie.com/embed/a"></iframe>
<iframe src="https://player.vimeo.com/video/123"></iframe>
<video src="https://media.example.org/clip.mp4" poster="https://media.example.org/cover.jpg"></video>
<svg><use href="https://media.example.org/icons.svg#search"/></svg>
<form action="https://forms.example.org/send"></form>
<img src="https://images.example.org/avatar.jpg" srcset="//images.example.org/large.webp 2x">
<script>JS_BODY</script>
HTML;
$template = str_replace('JS_BODY', $js, $html);
$result = $scan->analyze('', ['layouts/contact.php'=>$template]);
$rows = array_column($result['dependencies'], null, 'source');
$hash = "'sha256-" . base64_encode(hash('sha256', str_replace(["\r\n","\r"], "\n", $js), true)) . "'";
analysisCheck(!$result['blocked'] && isset($rows[$hash]) && $rows[$hash]['layouts'] === ['contact']
    && $rows[$hash]['component_hash'] === hash('sha256', $template)
    && count(array_filter($rows, fn ($row) => $row['type'] === 'inline-script')) === 1,
    'Only literal executable template code receives normalized hashes.');
analysisCheck(!str_contains(json_encode($result), 'secret'), 'Parameters are excluded.');
foreach ([
    'https://www.google.com/maps/embed'=>'frame-src', 'https://www.youtube-nocookie.com/embed/a'=>'frame-src',
    'https://player.vimeo.com/video/123'=>'frame-src', 'https://fonts.googleapis.com/css2'=>'style-src',
    'https://fonts.gstatic.com/s/'=>'font-src',
] as $url=>$directive) {
    analysisCheck(($rows[$url]['directive'] ?? '') === $directive && $rows[$url]['status'] === 'auto', 'Missing recognised source ' . $url);
}
foreach ([
    'https://cdn.example.org/v1/carousel.js'=>'script-src', 'https://example.org/manifest.webmanifest'=>'manifest-src',
    'https://media.example.org/clip.mp4'=>'media-src', 'https://media.example.org/icons.svg'=>'img-src',
    'https://images.example.org/large.webp'=>'img-src', 'https://forms.example.org/send'=>'form-action',
] as $url=>$directive) {
    analysisCheck(($rows[$url]['directive'] ?? '') === $directive && $rows[$url]['status'] === 'pending', 'Missing approval for ' . $url);
}

$asset = 'import "./shared.mjs"; new Worker("https://assets.example.org/service.js");';
$files = [
    'layouts/base.php'=>'<link rel="stylesheet" href="<?= bp_theme_asset(\'css/root.css\') ?>">',
    'assets/css/root.css'=>'@import "nested/theme.css"; /* url(https://comments.example.org/ignored) */',
    'assets/css/nested/theme.css'=>'@import url("../root.css"); @import "//cdn.example.org/slider.css";'
        . '@font-face{src:url(https://fonts.example.org/v1/woff)} .icon{background:url(https://cdn.example.org/icons.svg#search)}',
    'assets/js/boot.js'=>$asset, 'assets/js/shared.mjs'=>'fetch("https://api.example.org/feed?page=1");',
];
$declaration = ['component'=>'assets/css/nested/theme.css', 'type'=>'style', 'source'=>'https://cdn.example.org/slider.css',
    'required'=>false, 'purpose'=>'Gallery', 'pages'=>['/work'], 'directive'=>'style-src'];
$local = ['component'=>'assets/js/boot.js', 'type'=>'script', 'source'=>'assets/js/boot.js', 'required'=>true, 'purpose'=>'Carousel',
    'integrity'=>'sha256-' . base64_encode(hash('sha256', $asset, true))];
$manifest = static fn(array $security): string => json_encode(['security'=>$security], JSON_THROW_ON_ERROR);
$policy = ['schema'=>1, 'dependencies'=>[$declaration, $local], 'integrations'=>['batoi-uif','gtm']];
$review = $scan->analyze('', ['theme.json'=>$manifest($policy)] + $files);
$rows = array_column($review['dependencies'], null, 'source');
analysisCheck(!$review['blocked'] && count($rows) === 7 && $rows[$declaration['source']]['pages'] === ['/work']
    && $rows[$declaration['source']]['status'] === 'pending' && !$rows[$declaration['source']]['required']
    && $rows['https://fonts.example.org/v1/woff']['directive'] === 'font-src'
    && $rows['https://api.example.org/feed']['directive'] === 'connect-src'
    && $rows['https://assets.example.org/service.js']['directive'] === 'worker-src'
    && $rows['https://www.googletagmanager.com/gtm.js']['status'] === 'pending',
    'Local imports terminate on cycles, preserve scopes, and never approve external code or data access.');
foreach ([['status'=>'auto'], ['directive'=>'script-src'], ['component'=>'absent.php'], ['source'=>'*'], ['source'=>'assets/missing.css'],
    ['pages'=>['/../bad']], ['layouts'=>['missing']], ['source'=>'https://cdn.example.org/path?key=secret']] as $change) {
    $invalid = ['theme.json'=>$manifest(['schema'=>1, 'dependencies'=>[$change + $declaration]])] + $files;
    analysisCheck((bool)$scan->analyze('', $invalid)['blocked'], 'Reject malformed or self-authorizing declarations.');
}
$invalid = $scan->analyze('', ['theme.json'=>$manifest($policy),'assets/js/boot.js'=>'changed()'] + $files);
analysisCheck((bool)$invalid['blocked'] && !$invalid['dependencies'], 'Integrity failure must discard partial grants.');
$legacy = $scan->analyze('', ['layouts/base.php'=>'<button onclick="legacy()">Button</button><script>ok()</script><script>eval(code)</script>']);
analysisCheck((bool)$legacy['blocked'] && array_column($legacy['dependencies'], 'source') === ["'sha256-" . base64_encode(hash('sha256','ok()',true)) . "'"],
    'A separate static script still works during migration, while unsafe handlers and eval do not receive hashes.');
foreach (['<script><?= $query ?></script>', '<div onclick="run()"></div>', '<a href="java&#x73;cript:run()">',
    '<iframe srcdoc="test"></iframe>', '<script>eval(code)</script>', '<object data="data:text/html,test">'] as $unsafe) {
    $result = $scan->analyze('', ['layouts/base.php'=>$unsafe]);
    analysisCheck((bool)$result['blocked'], 'Reject unsafe template requirement');
}
foreach (['*', "'unsafe-inline'", 'http://example.org', 'https://localhost', 'https://192.168.1.9/admin',
    'https://[::1]', 'https://name:secret@cdn.example.org/a', 'https://cdn.example.org/a;script-src',
    'https://cdn.example.org/a,b', 'https://cdn.example.org/../b', 'https://example.org/*', 'file:///etc/passwd'] as $bad) {
    analysisCheck(CspSources::external($bad) === null, 'Only bounded, external HTTPS sources.');
}
$custom = $scan->custom('@import "//cdn.example.org/theme.css";', 'fetch(url); navigator.sendBeacon("https://stats.example.org/api",data);');
analysisCheck(count($custom['dependencies']) === 2 && $custom['review'] && !in_array('auto', array_column($custom['dependencies'],'status'), true),
    'Dynamic JS never adds a destination.');
$limits = ['theme.json'=>json_encode(['assets'=>['styles'=>['0.css']]], JSON_THROW_ON_ERROR)];
for ($i = 0; $i <= 10; $i++) $limits['assets/' . $i . '.css'] = '@import "' . ($i+1) . '.css";';
analysisCheck((bool)$scan->analyze('', $limits)['blocked'], 'Limit nested imports.');
analysisCheck((bool)$scan->analyze('', ['layout.php'=>str_repeat(' ', 524289)])['blocked'], 'Limit template bytes.');
analysisCheck((bool)$scan->analyze('', ['../theme.json'=>'{}'])['blocked'], 'Keep virtual paths relative to the theme.');
analysisCheck(CspSources::automatic('script-src', 'https://www.google.com/maps/embed') === null
    && CspSources::automatic('frame-src', 'https://www.google.com/maps/embedder') === null
    && CspSources::automatic('script-src', 'https://www.googletagmanager.com/gtm.js') === null,
    'Services cannot expand their resource types or paths.');
echo "Offline CSP analysis, template hashes, integration boundaries, recursive assets and manifest permissions passed.\n";
