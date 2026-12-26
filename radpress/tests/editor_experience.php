<?php
declare(strict_types=1);

use Batoi\Press\Admin\ContentEditor;
use Batoi\Press\Admin\PageController;
use Batoi\Press\Admin\ThemeTemplateController;
use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\{PageRepository, PostRepository, ProductRepository};
use Batoi\Press\Core\{AuditLog, Config, FileStore, HtmlContent, PageBlockRenderer, Request, ThemeManager};
use Batoi\Press\Security\{Csrf, Session};

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';

$root = sys_get_temp_dir() . '/batoi-press-editor-experience-' . bin2hex(random_bytes(4));

try {
    $semanticHtml = '<main><header><h1>Title</h1></header><section class="bp-hero"><article><p>Body</p></article></section><aside>Related</aside><footer>Footer</footer></main>';
    $sanitizedSemanticHtml = (new HtmlContent())->sanitize($semanticHtml);
    assertEditor(str_contains($sanitizedSemanticHtml, '<section class="bp-hero">'), 'semantic section wrappers and classes should survive sanitization');
    assertEditor(str_contains($sanitizedSemanticHtml, '<article>'), 'semantic article wrappers should survive sanitization');
    assertEditor(str_contains($sanitizedSemanticHtml, '<header>') && str_contains($sanitizedSemanticHtml, '<footer>'), 'semantic header and footer wrappers should survive sanitization');
    $embeddedHtml = (new HtmlContent())->sanitize('<div style="background:url(/hero.jpg);color:#fff"><iframe src="https://www.youtube.com/embed/demo" allowfullscreen></iframe></div>');
    assertEditor(str_contains($embeddedHtml, 'style="background:url(/hero.jpg);color:#fff"'), 'inline presentation styles should survive sanitization');
    assertEditor(str_contains($embeddedHtml, '<iframe src="https://www.youtube.com/embed/demo"'), 'HTTPS iframe embeds should survive sanitization');
    foreach (['www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'youtube-nocookie.com'] as $host) {
        $videoHtml = (new HtmlContent())->sanitize('<iframe src="https://' . $host . '/embed/tJeXgt54cv4?start=1" sandbox="allow-top-navigation" allow="camera; microphone" srcdoc="untrusted"></iframe>');
        assertEditor(str_contains($videoHtml, 'sandbox="allow-scripts allow-presentation allow-same-origin"'), 'YouTube player endpoints need their own storage origin');
        assertEditor(str_contains($videoHtml, 'allow="encrypted-media; fullscreen; picture-in-picture"'), 'video players should receive only reviewed media permissions');
        assertEditor(!str_contains($videoHtml, 'allow-top-navigation') && !str_contains($videoHtml, 'camera') && !str_contains($videoHtml, 'srcdoc'), 'source markup must not broaden generated iframe permissions');
        assertEditor(str_contains($videoHtml, 'referrerpolicy="strict-origin-when-cross-origin"'), 'YouTube must receive the embedding origin without private paths');
        assertEditor((new HtmlContent())->sanitize($videoHtml) === $videoHtml, 'repeated sanitization should retain the generated video policy');
    }
    foreach (['https://example.com/embed/demo', 'https://nandannair.com/embed/demo', 'https://www.youtube.com.evil.test/embed/demo', 'https://evil.youtube.com/embed/demo', 'https://www.youtube.com/redirect', 'https://www.youtube.com:444/embed/demo', 'https://user@www.youtube.com/embed/demo', 'https://www.youtube.com/embed/%2e%2e/redirect'] as $src) {
        $frame = (new HtmlContent())->sanitize('<iframe src="' . $src . '" sandbox="allow-scripts allow-same-origin" allow="fullscreen"></iframe>');
        assertEditor(str_contains($frame, 'sandbox="allow-scripts allow-presentation"') && !str_contains($frame, 'allow-same-origin'), 'unrecognized origins and non-player endpoints must retain opaque sandboxing');
    }
    $unsafeHtml = (new HtmlContent())->sanitize('<iframe src="javascript:alert(1)"></iframe><div onclick="alert(1)">Safe</div>');
    assertEditor(!str_contains($unsafeHtml, 'javascript:') && !str_contains($unsafeHtml, 'onclick='), 'unsafe iframe URLs and event handlers should be removed');
    $protectedHtml = '<section class="about-layout"><div><h2>About us</h2><p>Mission <strong>first</strong></p><table><tr><td>Protected table</td></tr></table><pre><code class="language-python">print(123)</code></pre></div></section>';
    $htmlContent = new HtmlContent();
    assertEditor($htmlContent->hasComplexStructure($protectedHtml), 'layout-heavy page bodies should be detected for protected editing');
    $segments = $htmlContent->editableTextSegments($protectedHtml);
    $segmentValues = array_column($segments, 'value');
    assertEditor(in_array('About us', $segmentValues, true) && in_array('Mission', $segmentValues, true) && in_array('first', $segmentValues, true), 'simple visible text should be available to the protected editor');
    assertEditor(!in_array('Protected table', $segmentValues, true) && !in_array('print(123)', $segmentValues, true), 'tables and code samples should be excluded from protected text editing');
    $replacements = [];
    foreach ($segments as $segment) {
        if ($segment['value'] === 'About us') {
            $replacements[$segment['id']] = 'About <Batoi>';
        }
    }
    $updatedProtectedHtml = $htmlContent->replaceEditableText($protectedHtml, $replacements);
    assertEditor(str_contains($updatedProtectedHtml, '<h2>About &lt;Batoi&gt;</h2>'), 'protected text replacements should be safely encoded');
    assertEditor(str_contains($updatedProtectedHtml, '<table><tr><td>Protected table</td></tr></table>'), 'protected editing should preserve table markup byte-for-byte');
    assertEditor(str_contains($updatedProtectedHtml, '<pre><code class="language-python">print(123)</code></pre>'), 'protected editing should preserve code blocks byte-for-byte');

    mkdir($root . '/radpress/config', 0775, true);
    mkdir($root . '/public_html', 0775, true);
    file_put_contents($root . '/radpress/config/paths.json', json_encode([
        'public_root' => 'public_html',
        'config' => 'radpress/config',
        'content' => 'radpress/content',
        'data' => 'radpress/data',
        'theme' => 'radpress/theme',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    file_put_contents($root . '/radpress/config/editor.json', json_encode([
        'body_editor' => 'rich_html',
        'html_height' => '32rem',
        'html_toolbar' => 'bold image preview source',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

    $html = ContentEditor::render(Config::load($root), '<p>Long article</p>', 'Sanitized before saving.', 'bp-test-body');
    assertEditor(str_contains($html, 'data-bp-content-editor'), 'content editor should expose the enhancement host');
    assertEditor(str_contains($html, 'data-bp-editor-enhance="true"'), 'body field should expose the editor enhancement hook');
    assertEditor(str_contains($html, 'id="bp-test-body"'), 'body field should preserve an explicit accessible id');
    assertEditor(str_contains($html, 'data-uif="editor"'), 'rich HTML mode should initialize Batoi UIF');
    assertEditor(str_contains($html, 'data-uif-editor-height="32rem"'), 'configured editor height should be preserved');
    assertEditor(str_contains($html, '/admin/media?type=images'), 'editor assistance should link directly to image media');
    assertEditor(str_contains($html, 'Upload or locate an image in Media.'), 'editor assistance should explain image discovery');
    assertEditor(str_contains($html, 'Add meaningful alt text'), 'editor assistance should require accessible image text');
    assertEditor(str_contains($html, 'data-bp-editor-insert="inline-math"'), 'editor assistance should provide an inline LaTeX action');
    assertEditor(str_contains($html, 'data-bp-editor-insert="display-math"'), 'editor assistance should provide a display LaTeX action');
    assertEditor(str_contains($html, 'data-bp-editor-insert="code-block"'), 'editor assistance should provide a semantic code-block action');

    $sourceHtml = ContentEditor::render(Config::load($root), '<div style="color:red"><iframe src="https://example.com/embed"></iframe></div>', 'Advanced HTML.', 'bp-source-body', true);
    assertEditor(str_contains($sourceHtml, 'Body HTML source'), 'explicit source mode should be labelled clearly');
    assertEditor(!str_contains($sourceHtml, 'data-uif="editor"'), 'explicit source mode should not round-trip markup through the visual editor');
    assertEditor(!str_contains($sourceHtml, 'data-bp-editor-enhance="true"'), 'explicit source mode should not be replaced by a client-side editor');
    assertEditor(str_contains($sourceHtml, '&lt;iframe src=&quot;https://example.com/embed&quot;&gt;'), 'explicit source mode should retain supported embed markup in the textarea');
    assertEditor(str_contains($sourceHtml, 'UIF and custom data attributes') && str_contains($sourceHtml, 'Theme Manifest'), 'Source mode should show how to declare theme attributes.');
    $blockHtml = ContentEditor::render(Config::load($root), '<p>Block</p>', 'Block HTML.', 'bp-block-body', true, 'block_body[]');
    assertEditor(str_contains($blockHtml, 'name="block_body[]"'), 'the content editor should support aligned page-block field names');

    $tableSource = <<<'HTML'
<article class="custom-layout md:gap-4" data-theme-demo-layout="wide" data-theme-demo-count="-12" data-theme-demo-enabled="true" data-theme-demo-label="Quoted &quot;name&quot; &amp; details" data-uif-table-view aria-labelledby="table-title">
  <h2 id="table-title">Accounts</h2>
  <button type="button" data-uif-table-expand="Restore &amp; close" aria-label="Expand table" disabled>Expand</button>
  <table data-uif="table"><caption>Accounts by amount</caption><thead><tr><th data-uif-align="end" data-uif-sort="amount">Amount</th></tr></thead><tbody><tr><td data-theme-demo-key="amount_1" data-uif-value="42000">$42,000</td></tr></tbody></table>
</article>
<div data-uif-table-view><button type="button" data-uif-table-expand disabled>Expand</button><table data-uif="table"><tr><td>One</td></tr></table></div>
<section data-uif="tabs" data-uif-orientation="vertical" data-uif-activation="manual">
  <div data-uif-role="tablist"><button data-uif-role="tab">Overview</button><button type="button" data-uif-role="tab">Activity</button></div>
  <div data-uif-role="tabpanel">Summary</div><div data-uif-role="tabpanel" hidden>Change history</div>
</section>
<button type="button" data-uif-action="open" data-uif-target="#content-dialog">Open details</button>
<div id="content-dialog" class="uif-modal" data-uif="modal" data-uif-backdrop="static" hidden>
  <div data-uif-role="dialog" aria-label="Details"><button data-uif-action="close">Close details</button></div>
</div>
HTML;
    $files = new FileStore();
    $manifest = ['slug'=>'demo', 'name'=>'Demo', 'version'=>'1.0.0', 'author'=>'Fixture', 'content_data_attributes'=>[
        'data-theme-demo-layout' => ['elements'=>['article'], 'type'=>'enum', 'values'=>['wide', 'compact']],
        'data-theme-demo-count' => ['elements'=>['article'], 'type'=>'integer'],
        'data-theme-demo-enabled' => ['elements'=>['article'], 'type'=>'boolean'],
        'data-theme-demo-label' => ['elements'=>['article'], 'type'=>'text'],
        'data-theme-demo-key' => ['elements'=>['td'], 'type'=>'token'],
    ]];
    $files->writeJson($root . '/radpress/config/site.json', ['theme'=>'demo']);
    $files->writeJson($root . '/radpress/theme/demo/theme.json', $manifest);
    // Saving a replacement manifest validates its layouts before publishing.
    foreach (['base', 'page', 'post', 'blog', 'archive', '404'] as $layout) {
        $files->write($root . "/radpress/theme/demo/layouts/$layout.php", '<main>Demo</main>');
    }
    $config = Config::load($root);
    $paths = $config->paths();
    $pages = new PageRepository($paths, $files, $htmlContent);
    $posts = new PostRepository($paths, $files, $htmlContent);
    $csrf = new Csrf(new Session('batoi_press_editor_experience', $paths->dataPath('sessions')));
    $controller = new PageController($config, $pages, $posts, $csrf, new AuditLog($paths, $files), ['username'=>'owner', 'role'=>'owner']);
    $sourceFields = [
        'csrf_token'=>$csrf->token(), 'title'=>'Expandable Table', 'slug'=>'expandable-table', 'status'=>'draft',
        'block_type'=>['html'], 'block_body'=>[$tableSource],
    ];
    $save = $controller->save(new Request('POST', '/admin/pages/save', [], $sourceFields, []));
    assertEditor($save->status() === 302, 'HTML source form should save the draft through the admin action');
    $stored = $pages->findBySlug('expandable-table')['blocks'][0]['body'] ?? '';
    $previousQuery = $_GET;
    $_GET['editor'] = 'html';
    try {
        $reopened = $controller->edit('expandable-table')->content();
    } finally {
        $_GET = $previousQuery;
    }
    $preserved = ['class="custom-layout md:gap-4"', 'data-theme-demo-layout="wide"', 'data-theme-demo-count="-12"',
        'data-theme-demo-enabled="true"', 'data-theme-demo-label="Quoted &quot;name&quot; &amp; details"', 'data-theme-demo-key="amount_1"',
        'data-uif-table-view=""', 'data-uif-table-expand=""', 'data-uif-table-expand="Restore &amp; close"',
        'data-uif-align="end"', 'data-uif-value="42000"', '<caption>Accounts by amount</caption>',
        'data-uif="tabs"', 'data-uif-orientation="vertical"', 'data-uif-activation="manual"', 'data-uif-role="tablist"',
        'type="button" data-uif-role="tab"', 'data-uif-role="tabpanel" hidden=""', 'data-uif-action="open"',
        'data-uif-target="#content-dialog[data-bp-uif-content-target]"', 'data-uif="modal"',
        'data-uif-backdrop="static"', 'data-uif-role="dialog"', 'type="button" data-uif-action="close"'];
    foreach ($preserved as $markup) {
        assertEditor(str_contains($stored, $markup), 'Saved HTML block lost: ' . $markup);
        assertEditor(str_contains($reopened, htmlspecialchars($markup, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')), 'Reopened source editor lost: ' . $markup);
    }
    $savedPage = $pages->findBySlug('expandable-table');
    $resave = $controller->save(new Request('POST', '/admin/pages/save', [], array_replace($sourceFields, [
        'original_slug'=>'expandable-table', 'expected_revision'=>ContentRevision::for($savedPage), 'block_body'=>[$stored],
    ]), []));
    assertEditor($resave->status() === 302 && $pages->findBySlug('expandable-table')['blocks'][0]['body'] === $stored, 'The same attribute policy must apply to revision checks and repeated saves');

    $renderer = new PageBlockRenderer($paths, $posts, new ProductRepository($paths, $files, $htmlContent), $config->site());
    $legacyVideo = ['type'=>'html', 'body'=>'<iframe src="https://www.youtube.com/embed/tJeXgt54cv4" sandbox="allow-scripts allow-presentation"></iframe>'];
    assertEditor(str_contains($renderer->render([$legacyVideo]), 'allow-presentation allow-same-origin'), 'Previously saved blocks must use the current player policy without being resaved');
    assertEditor(str_contains($renderer->render([['type'=>'grid', 'cells'=>[$legacyVideo]]]), 'allow-presentation allow-same-origin'), 'Nested saved blocks must use the current player policy');
    assertEditor(!str_contains($legacyVideo['body'], 'allow-same-origin'), 'Rendering must leave saved block source unchanged');
    assertEditor(str_contains($renderer->render($savedPage['blocks']), 'data-theme-demo-layout="wide"'), 'Theme-defined attributes must render in HTML blocks');
    $defaultRenderer = new PageBlockRenderer($paths, $posts, new ProductRepository($paths, $files, $htmlContent), ['theme'=>'default']);
    assertEditor(!str_contains($defaultRenderer->render($savedPage['blocks']), 'data-theme-demo-layout'), 'Switching to a theme without a declaration must filter the attribute on output');

    $invalid = (new HtmlContent($paths))->sanitize(<<<'HTML'
<article data-theme-demo-layout="unknown" data-theme-demo-count="1234567" data-theme-demo-enabled="yes" data-theme-demo-label="&lt;strong&gt;" data-theme-demo-unknown="x" data-uif-action="fetch"><span data-theme-demo-layout="wide">Body</span></article>
HTML);
    assertEditor(!preg_match('/data-theme-|data-uif-action/', $invalid), 'HTML must filter values, elements, and attributes outside the policy');
    $themes = new ThemeManager($paths);
    $themeUi = new ThemeTemplateController($config, $files, $csrf, new AuditLog($paths, $files), ['username'=>'owner', 'role'=>'owner']);
    $manifestHelp = $themeUi->edit('demo/manifest')->content();
    assertEditor(str_contains($manifestHelp, 'Declare custom content attributes') && str_contains($manifestHelp, 'data-theme-example-layout'), 'Manifest editor must show a working declaration example.');
    $manifestPost = ['theme'=>'demo', 'template'=>'manifest', 'csrf_token'=>$csrf->token()];
    $invalidManifest = array_replace($manifest, ['content_data_attributes' => ['data-uif-action' => ['elements'=>['button'], 'type'=>'token']]]);
    $rejected = $themeUi->save(new Request('POST', '/admin/theme-templates/save', [], $manifestPost + ['source'=>json_encode($invalidManifest)], []));
    assertEditor($rejected->status() === 400 && $files->readJson($paths->themePath('demo/theme.json')) === $manifest, 'Admin must reject invalid declarations and keep the active manifest.');
    assertEditor($themeUi->save(new Request('POST', '/admin/theme-templates/save', [], $manifestPost + ['source'=>json_encode($manifest)], []))->status() === 303,
        'Admin should accept valid attribute declarations.');
    foreach ([
        ['data-uif-action'=>['elements'=>['button'], 'type'=>'token']],
        ['data-theme-demo-test'=>['elements'=>['script'], 'type'=>'text']],
        ['data-theme-demo-test'=>['elements'=>['div'], 'type'=>'enum', 'values'=>['javascript:']]],
        ['data-theme-demo-test'=>['elements'=>['div'], 'type'=>'url']],
    ] as $rules) {
        try {
            $themes->normalizeManifest('demo', array_replace($manifest, ['content_data_attributes'=>$rules]));
            throw new LogicException('Invalid theme attribute declaration was accepted');
        } catch (RuntimeException $expected) {
        }
    }
    $invalidControls = $htmlContent->sanitize(<<<'HTML'
<button data-uif-action="open" data-uif-target="#missing">Missing target</button>
<button data-uif-action="open" data-uif-target=".content">Invalid selector</button>
<div id="duplicate" data-uif="modal"></div><div id="duplicate"></div>
<button data-uif-action="open" data-uif-target="#duplicate">Duplicate target</button>
<div data-uif="modal" data-uif-backdrop="static" data-uif-keyboard="false"><p>No close button</p></div>
<button data-uif-role="tab" data-uif-event="click">Outside tabs</button>
HTML);
    assertEditor(!preg_match('/data-uif-(?:action|target|backdrop|keyboard|event|role)=/', $invalidControls), 'Unbound actions, ambiguous targets, and misplaced component attributes must be removed.');
    $rejectedTable = $htmlContent->sanitize(<<<'HTML'
<button type="button" data-uif-table-expand="Outside">Outside</button>
<section data-uif-table-view><button type="button" data-uif-table-expand>Plain table</button><table><tr><td>One</td></tr></table></section>
<section data-uif-table-view><button type="button" data-uif-table-expand>Multiple tables</button><table data-uif="table"><tr><td>One</td></tr></table><table><tr><td>Two</td></tr></table></section>
<section data-uif-table-view><button type="submit" data-uif-table-expand="Submit" data-uif-table-action="delete" onclick="bad()">Submit</button><table data-uif="table" data-uif-src="/admin/pages"><tr><td>One</td></tr></table></section>
HTML);
    assertEditor(substr_count($rejectedTable, 'data-uif-table-view=') === 1, 'Only a wrapper for one enhanced table may expand');
    assertEditor(!preg_match('/data-uif-table-expand|data-uif-table-action|data-uif-src|onclick/', $rejectedTable), 'Out-of-scope or unsafe table controls must stay filtered');

    $textOnlyHtml = ContentEditor::renderTextOnly($protectedHtml, $segments, 'bp-protected-body');
    assertEditor(str_contains($textOnlyHtml, 'name="body_edit_mode" value="text_only"'), 'protected editor should identify its save mode');
    assertEditor(str_contains($textOnlyHtml, 'name="body_source_hash"'), 'protected editor should carry a source revision hash');
    assertEditor(str_contains($textOnlyHtml, 'name="body_text[0]"'), 'protected editor should render indexed text fields');
    assertEditor(!str_contains($textOnlyHtml, 'data-uif="editor"'), 'protected editor should not round-trip layout markup through the rich editor');

    $description = ContentEditor::storageDescription();
    assertEditor(str_contains($description, 'stored as sanitized HTML'), 'Settings should explain the stored body format');
    assertEditor(str_contains($description, 'Markdown is not available'), 'Settings should clearly state Markdown availability');
    assertEditor(!str_contains($description, 'migration'), 'Settings should avoid internal migration language');

    $app = (string)file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/js/app.js');
    $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public_html/assets/css/style.css');
    assertEditor(str_contains($app, 'bp-editor-focus-mode'), 'admin JavaScript should implement focus mode');
    assertEditor(str_contains($app, 'Open image media library'), 'admin JavaScript should add a Media toolbar action');
    assertEditor(str_contains($app, 'Insert inline LaTeX') && str_contains($app, 'Insert code block'), 'admin JavaScript should add technical-content toolbar actions');
    assertEditor(str_contains($app, 'mathjax@4.0.0/tex-mml-chtml.js'), 'public JavaScript should conditionally load a pinned MathJax 4 release');
    assertEditor(str_contains($app, 'enhancePublicCodeBlocks'), 'public JavaScript should enhance semantic code blocks');
    assertEditor(str_contains($app, "event.key !== 'Escape'"), 'Escape should close focus mode');
    assertEditor(str_contains($app, '[data-bp-reorder-list]') && str_contains($app, '[data-bp-move]'), 'admin JavaScript should support saved menu and widget ordering');
    assertEditor(str_contains($app, '[data-bp-page-blocks]') && str_contains($app, '[data-bp-add-block]'), 'admin JavaScript should add and manage sortable page content blocks');
    assertEditor(str_contains($css, '.bp-editor-focus-open'), 'admin styles should lock background scrolling in focus mode');
    assertEditor(str_contains($css, '.bp-editor-assistance'), 'admin styles should present image guidance consistently');
    assertEditor(str_contains($css, '.bp-text-only-editor'), 'admin styles should support protected-layout text editing');
    assertEditor(str_contains($css, '.bp-code-block-header'), 'public styles should present code-block controls');
    assertEditor(str_contains($css, 'pre > code'), 'block code should override the inline code treatment');
    assertEditor(str_contains($css, '.bp-admin-action-card button span'), 'theme card button text should retain readable button contrast');

    echo "Editor experience checks passed\n";
} finally {
    removeEditorFixture($root);
}

function assertEditor(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeEditorFixture(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir((string)$item) : unlink((string)$item);
    }
    rmdir($path);
}
