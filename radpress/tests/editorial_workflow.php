<?php
declare(strict_types=1);

use Batoi\Press\Admin\AdminLayout;
use Batoi\Press\Application\SiteReadService;
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\HtmlContent;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';

$root = sys_get_temp_dir() . '/batoi-press-editorial-workflow-' . bin2hex(random_bytes(5));
foreach (['radpress/config', 'radpress/content/pages', 'radpress/content/posts', 'radpress/content/menus', 'radpress/data'] as $directory) {
    mkdir($root . '/' . $directory, 0775, true);
}

try {
    $files = new FileStore();
    $files->writeJson($root . '/radpress/config/paths.json', ['config' => 'radpress/config', 'content' => 'radpress/content', 'data' => 'radpress/data']);
    $files->writeJson($root . '/radpress/config/site.json', ['name' => 'Editorial test', 'base_url' => 'https://press.example.test']);
    $config = Config::load($root);
    $pages = new PageRepository($config->paths(), $files, new HtmlContent());
    $posts = new PostRepository($config->paths(), $files, new HtmlContent());

    $csrf = new \Batoi\Press\Security\Csrf(new \Batoi\Press\Security\Session('editorial_dashboard_fixture', $config->paths()->dataPath('sessions')));
    AdminLayout::setCsrf($csrf);
    $dashboard = static function (string $role) use ($config, $pages, $posts, $csrf): string {
        $user = ['username' => $role, 'role' => $role];
        AdminLayout::setUser($user);
        return (new \Batoi\Press\Admin\DashboardController($config, $pages, $posts, $csrf, $user))->index()->content();
    };
    $empty = $dashboard('owner');
    assertEditorial(str_contains($empty, 'No published content or drafts yet.') && !str_contains($empty, 'data-uif-chart='),
        'Do not graph an empty inventory');

    $review = $pages->save([
        'title' => 'Reviewed Page', 'slug' => 'reviewed', 'status' => 'in_review', 'reviewer' => 'editor',
        'workflow_note' => 'Ready for legal review.', 'body' => '<p>Reviewed</p>',
    ], 'author');
    assertEditorial(($review['status'] ?? '') === 'in_review' && ($review['reviewer'] ?? '') === 'editor', 'review state and reviewer should persist');
    assertEditorial(($review['workflow_history'][0]['note'] ?? '') === 'Ready for legal review.', 'workflow notes should be retained in bounded history');
    assertEditorial(!PublicationState::isPublic($review), 'review content must remain private');

    $future = date(DATE_ATOM, time() + 3600);
    $scheduled = $posts->save([
        'title' => 'Future Post', 'slug' => 'future-post', 'status' => 'scheduled', 'publish_at' => $future,
        'category' => 'News', 'tags' => 'Launch, Product', 'body' => '<p>Future</p>',
    ], 'editor');
    assertEditorial(!PublicationState::isPublic($scheduled), 'future scheduled content must remain private');

    $due = $posts->save([
        'title' => 'Due Post', 'slug' => 'due-post', 'status' => 'scheduled', 'publish_at' => date(DATE_ATOM, time() - 60),
        'unpublish_at' => date(DATE_ATOM, time() + 3600), 'category' => 'News', 'tags' => 'Launch, Update', 'body' => '<p>Due</p>',
    ], 'editor');
    assertEditorial(PublicationState::isPublic($due), 'due scheduled content should become public without a cron transition');
    assertEditorial(count($posts->allPublished()) === 1, 'published queries should include only currently visible content');

    $expired = $pages->save([
        'title' => 'Expired Page', 'slug' => 'expired', 'status' => 'published',
        'unpublish_at' => date(DATE_ATOM, time() - 60), 'body' => '<p>Expired</p>',
    ], 'editor');
    assertEditorial(!PublicationState::isPublic($expired), 'past unpublish dates should remove public visibility');

    $taxonomies = SiteReadService::create($config, $pages, $posts)->taxonomies();
    assertEditorial(($taxonomies['categories'][0]['count'] ?? 0) === 2 && ($taxonomies['categories'][0]['public_count'] ?? 0) === 1, 'category counts should distinguish total and public usage');
    $tagCounts = array_column((array)$taxonomies['tags'], 'count', 'slug');
    assertEditorial(($tagCounts['launch'] ?? 0) === 2 && ($tagCounts['product'] ?? 0) === 1, 'shared tags should aggregate consistently');

    $viewer = $dashboard('viewer');
    assertEditorial(!str_contains($viewer,'Reviewed Page') && !str_contains($viewer,'Future Post') && !str_contains($viewer,'Create Page') && !str_contains($viewer,'/admin/posts/edit/'),'Viewer dashboard exposed private records or unauthorized actions');
    assertEditorial(!str_contains($viewer, 'data-bp-find-content=') && !str_contains($viewer, 'Customize active theme'), 'Viewer finder lists restricted destinations');
    $author = $dashboard('author');
    assertEditorial(!str_contains($author,'Future Post') && !str_contains($author,'Check Updates'),'Author dashboard exposed another author draft or owner operation');
    assertEditorial(str_contains($author, 'data-bp-find-content="Posts"') && !str_contains($author, 'data-bp-find-content="Pages"')
        && !str_contains($author, 'Reviewed Page'), 'Author shortcuts and review queue must be scoped');
    $editor = $dashboard('editor');
    assertEditorial(str_contains($editor, 'Reviewed Page') && str_contains($editor, '/admin/pages?status=in_review')
        && str_contains($editor, 'data-bp-find-content="Pages"') && !str_contains($editor, 'settings-appearance'), 'Editor needs editorial queues only');
    $owner = $dashboard('owner');
    assertEditorial(str_contains($owner, 'settings-appearance') && str_contains($owner, 'data-bp-find-open')
        && str_contains($owner, 'admin-navigation.js'), 'Owner finder must include settings links');
    assertEditorial(str_contains($owner, 'data-bp-sidebar-toggle') && str_contains($owner, 'data-bp-admin-nav-close')
        && str_contains($owner, 'data-uif-icon="paintbrush"') && str_contains($owner, 'data-uif-icon="web-page"'),
        'Admin navigation needs responsive controls and distinct destination icons');
    assertEditorial(!str_contains($viewer, 'data-uif-icon="paintbrush"') && !str_contains($viewer, '/admin/updates')
        && !str_contains($viewer, '<h2>Appearance</h2>'), 'Navigation must hide unavailable actions and empty groups');
    AdminLayout::setUser(['username' => '李 王 <test>', 'role' => 'author']);
    $account = AdminLayout::render('Account', '');
    assertEditorial(str_contains($account, '李王</span>') && str_contains($account, '李 王 &lt;test&gt;')
        && str_contains($account, 'data-bp-account') && str_contains($account, '/admin/security')
        && str_contains($account, 'method="post" action="' . bp_url('/admin/logout') . '"') && str_contains($account, $csrf->field()),
        'Account disclosure needs escaped names, Unicode initials and protected logout');
    foreach ([$viewer, $author, $editor] as $restricted) {
        assertEditorial(!str_contains($restricted, 'data-uif-chart=') && !str_contains($restricted, 'bp-readiness-list'),
            'The operations dashboard must stay restricted');
    }
    assertEditorial(str_contains($owner, 'data-uif-chart="grouped-bar"')
        && preg_match('/data-uif-options="([^"]+)" data-uif-data="([^"]+)"/', $owner, $attributes) === 1,
        'Expected a UIF chart with escaped options and data');
    $options = json_decode(html_entity_decode($attributes[1]), true, flags: JSON_THROW_ON_ERROR);
    $data = json_decode(html_entity_decode($attributes[2]), true, flags: JSON_THROW_ON_ERROR);
    assertEditorial($options['min'] === 0 && $options['max'] === 4 && $data === [
        ['label' => 'Pages', 'values' => ['Published' => 0, 'Drafts' => 0]],
        ['label' => 'Posts', 'values' => ['Published' => 1, 'Drafts' => 0]],
    ], 'Chart must count currently public content and exclude drafts in review');
    assertEditorial(str_contains($owner, '<th scope="row">Posts</th><td>1</td><td>0</td>'),
        'Exact chart counts must be available without JavaScript');
    echo "Editorial workflow checks passed\n";
} finally {
    removeEditorialFixture($root);
}

function assertEditorial(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeEditorialFixture(string $path): void
{
    if (!is_dir($path)) return;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir((string)$item) : unlink((string)$item);
    }
    rmdir($path);
}
