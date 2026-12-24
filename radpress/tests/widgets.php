<?php
declare(strict_types=1);

use Batoi\Press\Admin\WidgetController;
use Batoi\Press\Content\WidgetRepository;
use Batoi\Press\Core\App;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\WidgetRenderer;
use Batoi\Press\Security\Csrf;
use Batoi\Press\Security\Session;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';
require dirname(__DIR__) . '/helpers/date.php';
require dirname(__DIR__) . '/helpers/esc.php';

$root = sys_get_temp_dir() . '/batoi-press-widgets-' . bin2hex(random_bytes(4));
try {
    mkdir($root . '/radpress/config', 0775, true);
    mkdir($root . '/radpress/content', 0775, true);
    mkdir($root . '/radpress/data', 0775, true);
    file_put_contents($root . '/radpress/config/paths.json', json_encode([
        'config' => 'radpress/config',
        'content' => 'radpress/content',
        'data' => 'radpress/data',
        'theme' => dirname(__DIR__) . '/theme',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

    $config = Config::load($root);
    $files = new FileStore();
    $session = new Session('batoi_press_widget_test', $config->paths()->dataPath('sessions'));
    $csrf = new Csrf($session);
    $controller = new WidgetController($config, $files, $csrf, new AuditLog($config->paths(), $files), ['username' => 'editor', 'role' => 'editor']);
    $response = $controller->save(new Request('POST', '/admin/widgets/save', [], [
        'csrf_token' => $csrf->token(),
        'expected_revision' => (new \Batoi\Press\Content\WidgetRepository($config->paths()))->load()['revision'],
        'widget_type' => ['html', 'recent_posts', 'tag_cloud', 'image_gallery', 'html'],
        'widget_target' => ['right_sidebar', 'all_sidebars', 'left_sidebar', 'all_sidebars', 'all_sidebars'],
        'widget_title' => ['Second', 'Recent posts', 'Topics', 'Gallery', 'Unused'],
        'widget_body' => ['<p>Second body</p>', '', '', '<img src="/media/example.jpg" alt="Example">', ''],
    ], ['REMOTE_ADDR' => '127.0.0.1']));

    assertWidgets($response->status() === 302, 'widget save should redirect after success');
    $saved = $files->readJson($config->paths()->contentPath('widgets/sidebar.json'))['widgets'] ?? [];
    assertWidgets(array_column($saved, 'title') === ['Second', 'Recent posts', 'Topics', 'Gallery'], 'widget save should preserve custom and built-in widget order while omitting unused rows');
    assertWidgets(($saved[1]['type'] ?? '') === 'recent_posts', 'recent posts should persist as a sortable built-in widget');
    assertWidgets(($saved[0]['target'] ?? '') === 'right_sidebar' && ($saved[2]['target'] ?? '') === 'left_sidebar', 'widget target sections should persist');
    assertWidgets(($saved[2]['type'] ?? '') === 'tag_cloud' && ($saved[3]['type'] ?? '') === 'image_gallery', 'additional built-in widget types should persist');
    assertWidgets(str_contains($controller->edit()->content(), 'Second body'), 'saved widgets should load back into the editor');
    $libraryHtml = $controller->edit()->content();
    assertWidgets(str_contains($libraryHtml, 'data-bp-widget-label>Recent posts</span>') && str_contains($libraryHtml, 'data-bp-move="up"'), 'Recent posts should load as a visible sortable row');
    assertWidgets(str_contains($controller->edit()->content(), 'name="expected_revision"'), 'widget forms carry a revision precondition');
    $stale = $controller->save(new Request('POST', '/admin/widgets/save', [], ['csrf_token' => $csrf->token(), 'expected_revision' => \Batoi\Press\Application\ContentRevision::for([]), 'widget_type' => ['tag_cloud'], 'widget_title' => ['Stale edit']], []));
    assertWidgets($stale->status() === 409 && $files->readJson($config->paths()->contentPath('widgets/sidebar.json'))['widgets'] === $saved, 'stale browser widget forms cannot overwrite newer content');
    $posts = new \Batoi\Press\Content\PostRepository($config->paths(), $files, new \Batoi\Press\Core\HtmlContent());
    $posts->save(['title'=>'Widget article','slug'=>'widget-article','status'=>'published','tags'=>'Testing','body'=>'Article'], 'owner');
    $renderer = new \Batoi\Press\Core\PageBlockRenderer($config->paths(), $posts, new \Batoi\Press\Content\ProductRepository($config->paths(), $files, new \Batoi\Press\Core\HtmlContent()));
    $blocks = $renderer->render([['type'=>'widget','widget'=>'Recent posts'], ['type'=>'widget','widget'=>'Topics']]);
    assertWidgets(str_contains($blocks, 'Widget article') && str_contains($blocks, '/blog/widget-article') && str_contains($blocks, 'Testing'), 'page widget blocks must render dynamic recent posts and tag counts');

    $gallery = \Batoi\Press\Core\WidgetRenderer::render(['type'=>'image_gallery','gallery_images'=>"/media/a.jpg | A & B\njavascript:alert(1) | Bad"], [], []);
    assertWidgets(substr_count($gallery, '<img ') === 1 && str_contains($gallery, 'A &amp; B'), 'gallery should escape alt text and reject executable URLs');
    $recent = \Batoi\Press\Core\WidgetRenderer::render(['type'=>'recent_posts', 'post_image'=>'1'],
        [['slug'=>'sample', 'featured_image'=>'/assets/images/photo.jpg']], []);
    assertWidgets(str_contains($recent, 'loading="lazy" decoding="async" sizes="auto, 100vw"'), 'recent post images use their rendered width');
    $configured = \Batoi\Press\Core\WidgetRenderer::normalizeList([
        ['type' => 'recent_posts', 'title' => 'News cards', 'target' => 'custom', 'post_category' => 'News', 'post_columns' => '2', 'post_layout' => 'cards'],
        ['type' => 'recent_posts', 'title' => 'Recent links'],
        ['type' => 'image_gallery', 'title' => 'Gallery slider', 'gallery_images' => "/media/a.jpg | A\n/media/b.jpg | B\n/media/c.jpg | C",
            'gallery_layout' => 'slider', 'gallery_limit' => '2', 'gallery_order' => 'reverse',
            'gallery_lightbox' => '1', 'gallery_autoplay' => '1', 'gallery_interval' => '1'],
    ], true);
    assertWidgets($configured[0]['target'] === 'custom' && $configured[0]['post_category'] === 'News' && $configured[1]['type'] === 'recent_posts', 'Named post widgets should keep their individual settings');
    $slider = \Batoi\Press\Core\WidgetRenderer::render($configured[2], [], []);
    assertWidgets(str_contains($slider, 'data-uif="carousel"') && str_contains($slider, 'data-uif="lightbox"')
        && str_contains($slider, 'data-uif-interval="1000"') && str_contains($slider, 'toggle-autoplay'), 'Gallery formats must render together with bounded autoplay and pause controls');
    assertWidgets(substr_count($slider, 'data-uif-role="slide"') === 2 && !str_contains($slider, '/media/a.jpg')
        && strpos($slider, '/media/c.jpg') < strpos($slider, '/media/b.jpg'), 'Gallery applies the selected order before limiting visible items');

    $calendar = \Batoi\Press\Core\WidgetRenderer::render(['type'=>'activity_calendar'], [['title'=>'Today <event>','slug'=>'today','published_at'=>date(DATE_ATOM)]], ['today'=>'/news/today']);
    assertWidgets(str_contains($calendar, '<caption>' . date('F Y')) && substr_count($calendar, '<th scope=') === 7 && str_contains($calendar,'Today &lt;event&gt;'), 'calendar should render a real month grid with escaped dated post links');
    $signup = \Batoi\Press\Core\WidgetRenderer::render(['type'=>'subscribe','subscribe_url'=>'https://example.org/subscribe'], [], []);
    assertWidgets(str_contains($signup,'Subscribe to newsletter') && !str_contains($signup,'<form'), 'newsletter widget must link to configured signup without collecting personal data');
    $strict = \Batoi\Press\Core\WidgetRenderer::normalizeList([['type' => 'html', 'title' => 'Safe preview', 'body' => '<p>Body</p><script>alert(1)</script>']], true);
    assertWidgets($strict[0]['type'] === 'recent_posts' && $strict[1]['body'] === '<p>Body</p>', 'machine preparation shares sanitization and the existing required Recent Posts behavior');
    foreach ([
        [['type' => 'html', 'title' => 'Bad', 'body' => 'Body', 'custom_js' => 'alert(1)']],
        [['type' => 'html', 'title' => ['invalid'], 'body' => 'Body']],
        [['type' => 'unknown', 'title' => 'Bad']],
        [['type' => 'image_gallery', 'title' => 'Bad', 'gallery_images' => 'javascript:alert(1) | Bad']],
        [['type' => 'image_gallery', 'title' => 'Bad', 'gallery_images' => '/%2fevil.example/image.png | Bad']],
        [['type' => 'subscribe', 'title' => 'Bad', 'subscribe_url' => 'https://user:secret@example.test/signup']],
        [['type' => 'recent_posts'], ['type' => 'recent_posts']],
        array_fill(0, 50, ['type' => 'tag_cloud', 'title' => 'Tags']),
    ] as $invalidWidgets) {
        try { \Batoi\Press\Core\WidgetRenderer::normalizeList($invalidWidgets, true); throw new LogicException('Invalid widget preparation accepted'); }
        catch (RuntimeException $exception) { assertWidgets($exception->getMessage() !== '', 'invalid machine widgets produce a validation message'); }
    }
    assertWidgets(($files->readJson($config->paths()->contentPath('widgets/sidebar.json'))['widgets'] ?? []) === $saved, 'widget preparation never changes stored sidebar content');

    $repository = new WidgetRepository($config->paths());
    $fields = [
        'csrf_token' => $csrf->token(), 'expected_revision' => $repository->load()['revision'], 'widget_complete' => '1',
        'widget_row_id' => ['7', '1', '2', '4', '0', '6'],
        'widget_type' => ['recent_posts', 'tag_cloud', 'tag_cloud', 'tag_cloud', 'recent_posts', 'recent_posts'],
        'widget_target' => ['right_sidebar', 'custom', 'custom', 'custom', 'left_sidebar', 'custom'],
        'widget_title' => ['News & views', 'Topics', 'Tags 2', 'Tags 3', 'Simple', 'Hidden'],
        'widget_body' => array_fill(0, 6, ''), 'widget_gallery_images' => array_fill(0, 6, ''), 'widget_subscribe_url' => array_fill(0, 6, ''),
        'widget_settings' => [
            7 => ['post_category'=>'News', 'post_order'=>'oldest', 'post_limit'=>'1', 'post_layout'=>'cards', 'post_date'=>'1', 'post_image'=>'1'],
            0 => ['post_limit'=>'2', 'post_date'=>'0'],
        ],
    ];
    $submit = static fn (array $changes = []) => $controller->save(new Request('POST', '/admin/widgets/save', [], $changes + $fields, []));
    assertWidgets($submit(['csrf_token'=>'invalid'])->status() === 400, 'Widget updates require CSRF verification');
    foreach ([
        ['widget_complete'=>''], ['widget_title'=>[]], ['widget_body'=>['missing rows']],
        ['widget_title'=>['News & views', '', 'Tags 2', 'Tags 3', 'Simple', 'Hidden']],
        ['widget_type'=>['recent_posts','html','tag_cloud','tag_cloud','recent_posts','recent_posts']],
        ['widget_row_id'=>['7','7','2','4','0','6']], ['widget_settings'=>[7=>['post_date'=>['yes']]]],
    ] as $invalid) {
        assertWidgets($submit($invalid)->status() === 422 && $repository->load()['widgets'] === $saved, 'Partial or malformed rows cannot replace saved widgets');
    }
    assertWidgets($submit()->status() === 302, 'Adding and reordering more than four widgets must work in one save');
    $library = $repository->load()['widgets'];
    assertWidgets(count($library) === 6 && $library[0]['post_date'] === '1' && $library[4]['post_date'] === '0', 'Date settings stay with their row after reordering');
    $editor = $controller->edit()->content();
    assertWidgets(str_contains($editor, 'data-bp-add-widget') && str_contains($editor, 'Show publish date')
        && str_contains($editor, 'name="widget_settings[0][post_date]"><option value="0">No</option><option value="1" selected>Yes'), 'The widget library offers new rows and restores date preferences');
    $files->writeJson($config->paths()->configPath('site.json'), ['theme'=>'default', 'date_format'=>'d.m.Y', 'timezone'=>'Asia/Kolkata']);
    foreach (['right'=>'sidebar-right', 'left'=>'sidebar-left', 'plain'=>'full'] as $slug=>$layout) {
        $posts->save(['title'=>$slug, 'slug'=>$slug, 'category'=>'News', 'status'=>'published', 'layout'=>$layout,
            'published_at'=>'2000-01-01T00:00:00+00:00', 'body'=>'Article'], 'owner');
    }
    $posts->save(['title'=>'Older news', 'slug'=>'older-news', 'category'=>'News', 'status'=>'published',
        'published_at'=>'1999-12-31T21:00:00+00:00', 'featured_image'=>'/assets/images/photo.jpg', 'body'=>'News'], 'owner');
    $posts->save(['title'=>'Other category', 'slug'=>'other', 'category'=>'Other', 'status'=>'published',
        'published_at'=>'1998-12-31T00:00:00+00:00', 'body'=>'Other'], 'owner');
    $sidebar = static function (string $slug) use ($root): string {
        $response = (new App($root))->handle(new Request('GET', '/blog/' . $slug, [], [], []));
        assertWidgets($response->status() === 200, 'Post detail must be reachable');
        preg_match('/<aside class="bp-post-sidebar".*?<\/aside>/s', $response->content(), $match);
        return $match[0] ?? '';
    };
    $right = $sidebar('right');
    assertWidgets(str_contains($right, 'News &amp; views') && str_contains($right, 'bp-widget-post-cards')
        && str_contains($right, '/assets/images/photo.jpg') && str_contains($right, '01.01.2000') && str_contains($right, '/blog/older-news')
        && substr_count($right, '<article ') === 1 && !str_contains($right, 'Hidden'), 'Public posts use sidebar category, date, ordering, layout, image, placement and limit');
    $left = $sidebar('left');
    assertWidgets(str_contains($left, '<h2>Simple</h2>') && substr_count($left, '<li>') === 2 && !str_contains($left, '<time')
        && !str_contains($left, '/blog/left') && !str_contains($left, 'Hidden'), 'Left sidebar uses its own recent links without dates or the current article');
    assertWidgets($sidebar('plain') === '', 'Full-width posts omit sidebars');
    $previewConfig = Config::load($root);
    $owner = ['username'=>'owner','role'=>'owner'];
    $preview = new \Batoi\Press\Admin\ThemeTemplateController($previewConfig, $files, $csrf, new AuditLog($config->paths(), $files), $owner);
    $before = $posts->allPublished(false);
    $shown = $preview->preview('default', 'sidebar-right')->content();
    assertWidgets(str_contains($shown, 'News &amp; views') && str_contains($shown, '01.01.2000')
        && str_contains($shown, 'layout=sidebar-left') && !str_contains($shown, '<h2>Simple</h2>'), 'Versatile preview must use saved right sidebar settings');
    assertWidgets(str_contains($preview->preview('default', 'sidebar-left')->content(), '<h2>Simple</h2>') && $posts->allPublished(false) === $before,
        'Preview layout changes must leave posts untouched');
    assertWidgets(!str_contains($editor, 'Preview saved widgets'), 'Restricted editors must not see theme preview actions');
    $dates = WidgetRenderer::render(['type'=>'recent_posts','post_date'=>'1'], [['slug'=>'first','published_at'=>'2025-12-31T12:00:00Z'], ['slug'=>'missing']], []);
    assertWidgets(substr_count($dates, '<time') === 1 && str_contains($dates, 'Dec 31, 2025'), 'Simple links can display publish dates and omit missing values');
    assertWidgets(!str_contains(WidgetRenderer::render(['type'=>'recent_posts'], [['published_at'=>'2025-12-31']], []), '<time'), 'Legacy widgets keep dates off');
    $maximum = array_map(static fn (int $index) => ['title'=>'Stories ' . $index, 'type'=>'recent_posts'], range(1, WidgetRenderer::LIMIT));
    assertWidgets(count(WidgetRenderer::normalizeList($maximum)) === WidgetRenderer::LIMIT, 'Admin accepts the shared widget limit');
    try { WidgetRenderer::normalizeList([...$maximum, ['type'=>'recent_posts']]); throw new LogicException('Extra widget accepted'); }
    catch (RuntimeException $e) { assertWidgets(str_contains($e->getMessage(), 'limit'), 'Admin must enforce the widget limit'); }
    echo "Widget checks passed\n";
} finally {
    removeWidgetFixture($root);
}

function assertWidgets(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeWidgetFixture(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir((string)$item) : unlink((string)$item);
    }
    rmdir($path);
}
