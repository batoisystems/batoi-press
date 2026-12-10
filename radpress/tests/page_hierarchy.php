<?php
declare(strict_types=1);

use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Core\App;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\HtmlContent;
use Batoi\Press\Core\Paths;
use Batoi\Press\Core\Request;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/esc.php';
require dirname(__DIR__) . '/helpers/url.php';
require dirname(__DIR__) . '/helpers/date.php';

$root = sys_get_temp_dir() . '/batoi-press-page-hierarchy-' . bin2hex(random_bytes(4));

try {
    createHierarchyFixture($root);
    $paths = new Paths($root, [
        'public_root' => 'public_html',
        'config' => 'radpress/config',
        'content' => 'radpress/content',
        'data' => 'radpress/data',
        'theme' => 'radpress/theme',
    ]);
    $files = new FileStore();
    $html = new HtmlContent();
    $pages = new PageRepository($paths, $files, $html);
    $posts = new PostRepository($paths, $files, $html);

    $tree = PageRepository::hierarchy([
        ['slug' => 'grandchild', 'parent_slug' => 'child'],
        ['slug' => '123', 'parent_slug' => 'missing'],
        ['slug' => 'child', 'parent_slug' => 'parent'],
        ['slug' => 'parent'],
    ]);
    assertHierarchy(array_column(array_column($tree, 'page'), 'slug') === ['123', 'parent', 'child', 'grandchild']
        && array_column($tree, 'depth') === [0, 0, 1, 2], 'Hierarchy should retain nested order and show pages whose parents are absent');

    $parent = $pages->save([
        'title' => 'Company',
        'slug' => 'parent',
        'status' => 'published',
        'body' => '<h1>Company</h1>',
    ], 'owner');
    $child = $pages->save([
        'title' => 'Team',
        'slug' => '',
        'parent_slug' => 'parent',
        'status' => 'published',
        'body' => '<h1>Team page</h1>',
        'blocks' => [
            ['type' => 'html', 'title' => '', 'body' => '<h1>Team page</h1>'],
            ['type' => 'gallery', 'title' => 'Team gallery', 'body' => '<figure><img src="/media/team.jpg" alt="Team"></figure>'],
        ],
        'custom_css' => '.team-page{color:#0E68B0}',
        'custom_js' => 'window.teamPageReady=true;',
    ], 'owner');
    assertHierarchy(($child['slug'] ?? '') === 'team', 'blank page slugs should be generated from the title');
    assertHierarchy($pages->publicPath($child) === '/parent/team', 'child pages should use a nested public path');
    assertHierarchy(($pages->findByPath('/parent/team')['slug'] ?? '') === 'team', 'nested public paths should resolve the intended child page');
    assertHierarchy(($child['custom_css'] ?? '') === '.team-page{color:#0E68B0}' && ($child['custom_js'] ?? '') === 'window.teamPageReady=true;', 'page CSS and JavaScript should persist');
    assertHierarchy(($child['blocks'][0]['type'] ?? '') === 'html' && str_contains((string)($child['blocks'][0]['body'] ?? ''), 'Team page'), 'HTML content blocks should persist with page metadata');
    assertHierarchy(($child['blocks'][1]['type'] ?? '') === 'gallery', 'sortable gallery blocks should persist with page metadata');
    foreach (['</script/x><script>alert(1)</script>', '</script ignored>'] as $payload) {
        $rejected = false;
        try { $pages->save(['title'=>'Unsafe','slug'=>'unsafe','body'=>'safe','custom_js'=>$payload], 'owner'); }
        catch (RuntimeException) { $rejected = true; }
        assertHierarchy($rejected && $pages->findBySlug('unsafe') === null, 'alternate HTML script closing syntax must be rejected before writing');
    }
    $rejected = false;
    try { $pages->save(['title'=>'Team','slug'=>'team','body'=>'Replacement'], 'owner'); }
    catch (RuntimeException) { $rejected = true; }
    assertHierarchy($rejected && count($pages->findBySlug('team')['blocks']) === 2, 'body-only writes must not silently erase or ignore complex block content');

    $renamed = $pages->save([
        'title' => 'Company',
        'slug' => 'company',
        'original_slug' => (string)$parent['slug'],
        'status' => 'published',
        'body' => '<h1>Company</h1>',
    ], 'owner');
    $reloadedChild = $pages->findBySlug('team');
    assertHierarchy(($reloadedChild['parent_slug'] ?? '') === 'company', 'renaming a parent should update direct child references');
    assertHierarchy($pages->publicPath((array)$reloadedChild) === '/company/team', 'renamed parents should update child public paths');

    $cycleRejected = false;
    try {
        $pages->save([
            'title' => 'Company',
            'slug' => (string)$renamed['slug'],
            'original_slug' => (string)$renamed['slug'],
            'parent_slug' => 'team',
            'status' => 'published',
            'body' => '<h1>Company</h1>',
        ], 'owner');
    } catch (RuntimeException $exception) {
        $cycleRejected = str_contains($exception->getMessage(), 'cycle');
    }
    assertHierarchy($cycleRejected, 'page hierarchy cycles should be rejected');

    $pages->save([
        'title' => 'Draft Page',
        'slug' => 'draft-page',
        'status' => 'draft',
        'body' => '<h1>Private draft page</h1>',
    ], 'owner');
    $posts->save([
        'title' => 'Draft Post',
        'slug' => 'draft-post',
        'status' => 'draft',
        'body' => '<h1>Private draft post</h1>',
    ], 'owner');

    $publicChild = (new App($root))->handle(new Request('GET', '/company/team', [], [], []));
    assertHierarchy($publicChild->status() === 200 && str_contains($publicChild->content(), 'Team page'), 'published child pages should render at their nested route');
    assertHierarchy(str_contains($publicChild->content(), 'Team gallery') && str_contains($publicChild->content(), 'bp-content-gallery'), 'gallery blocks should render in saved order');
    assertHierarchy(str_contains($publicChild->content(), '<style data-bp-page-css>.team-page{color:#0E68B0}</style>'), 'page CSS should render only in the page head');
    assertHierarchy(str_contains($publicChild->content(), '<script data-bp-page-js>window.teamPageReady=true;</script>'), 'page JavaScript should render only before the page body closes');
    $draftPage = (new App($root))->handle(new Request('GET', '/draft-page', [], [], []));
    assertHierarchy($draftPage->status() === 404 && !str_contains($draftPage->content(), 'Private draft page'), 'draft pages should not render publicly');
    $draftPost = (new App($root))->handle(new Request('GET', '/blog/draft-post', [], [], []));
    assertHierarchy($draftPost->status() === 404 && !str_contains($draftPost->content(), 'Private draft post'), 'draft posts should not render publicly');

    $news = $posts->save(['title'=>'News parent','slug'=>'news-parent','post_type'=>'news','status'=>'published','body'=>'News parent body'], 'owner');
    $newsChild = $posts->save(['title'=>'News child','slug'=>'news-child','parent_slug'=>'news-parent','status'=>'published','body'=>'News child body'], 'owner');
    assertHierarchy($posts->publicPath($newsChild) === '/news/news-parent/news-child', 'children must inherit their parent post type');
    assertHierarchy((new App($root))->handle(new Request('GET','/news/news-parent/news-child',[],[],[]))->status() === 200, 'custom post detail route should render');
    assertHierarchy((new App($root))->handle(new Request('GET','/blog/news-parent/news-child',[],[],[]))->status() === 404, 'custom posts must not leak into legacy blog routes');
    assertHierarchy((new App($root))->handle(new Request('GET','/news',[],[],[]))->status() === 200, 'custom archive route should render');
    foreach ([['post_type'=>'admin'], ['post_type'=>'company'], ['post_type'=>'blog','parent_slug'=>'news-parent']] as $invalid) {
        $rejected = false;
        try { $posts->save($invalid + ['title'=>'Bad type','slug'=>'bad-type','body'=>''], 'owner'); } catch (RuntimeException) { $rejected = true; }
        assertHierarchy($rejected, 'reserved paths, page collisions, and cross-type parents must be rejected');
    }
    $rejected = false;
    try { $pages->save(['title'=>'News page','slug'=>'news','body'=>''], 'owner'); } catch (RuntimeException) { $rejected = true; }
    assertHierarchy($rejected, 'pages must not hide existing post archives');
    $cards = new \Batoi\Press\Core\PageBlockRenderer($paths, $posts, new \Batoi\Press\Content\ProductRepository($paths,$files,$html));
    $cardPage = $pages->save(['title'=>'Cards','slug'=>'cards','blocks'=>[['type'=>'posts','show_date'=>true,'show_read_more'=>true,'show_image'=>false]]], 'owner');
    $cardHtml = $cards->render($cardPage['blocks']);
    assertHierarchy(str_contains($cardHtml, '<time ') && str_contains($cardHtml, 'Read more') && !str_contains($cardHtml,'<img'), 'post card settings must survive persistence and affect rendering');
    $legacyHtml = $cards->render([['type'=>'posts']]);
    assertHierarchy(!str_contains($legacyHtml, '<time ') && !str_contains($legacyHtml, 'Read more'), 'legacy post blocks should retain their existing appearance');
    echo "Page hierarchy and draft visibility checks passed\n";
} finally {
    removeHierarchyFixture($root);
}

function createHierarchyFixture(string $root): void
{
    foreach ([
        'public_html',
        'radpress/config',
        'radpress/content/pages',
        'radpress/content/posts',
        'radpress/data',
        'radpress/theme/default/layouts',
    ] as $directory) {
        mkdir($root . '/' . $directory, 0775, true);
    }
    file_put_contents($root . '/radpress/config/paths.json', json_encode([
        'public_root' => 'public_html',
        'config' => 'radpress/config',
        'content' => 'radpress/content',
        'data' => 'radpress/data',
        'theme' => 'radpress/theme',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    file_put_contents($root . '/radpress/config/site.json', json_encode([
        'name' => 'Hierarchy Test',
        'theme' => 'default',
        'homepage' => 'company',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/theme.json', json_encode([
        'schema' => 1,
        'slug' => 'default',
        'name' => 'Test Theme',
        'version' => '1.0.0',
        'author' => 'Batoi',
        'assets' => ['styles' => [], 'scripts' => []],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/base.php', '<!doctype html><html><head></head><body><?php echo $content; ?></body></html>', LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/page.php', '<main><?php echo $page["body"] ?? ""; ?></main>', LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/post.php', '<main><?php echo $post["body"] ?? ""; ?></main>', LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/blog.php', '<main>Blog</main>', LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/archive.php', '<main>Archive</main>', LOCK_EX);
    file_put_contents($root . '/radpress/theme/default/layouts/404.php', '<main>Not found</main>', LOCK_EX);
}

function assertHierarchy(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeHierarchyFixture(string $path): void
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
