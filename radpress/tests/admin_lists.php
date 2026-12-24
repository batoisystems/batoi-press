<?php
declare(strict_types=1);

use Batoi\Press\Admin\{MediaController, PageController, PostController};
use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\{PageRepository, PostRepository};
use Batoi\Press\Core\{AuditLog, Config, FileStore, HtmlContent, Request};
use Batoi\Press\Security\{Csrf, Session};

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/url.php';
require dirname(__DIR__) . '/helpers/esc.php';

function listCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-lists-' . bin2hex(random_bytes(6));
$files = new FileStore();
try {
    $_SERVER['DOCUMENT_ROOT'] = '';
    $_SERVER['SCRIPT_NAME'] = '/sub/index.php';
    $files->writeJson($root . '/radpress/config/site.json', ['name' => 'Fixture', 'homepage' => 'home']);
    $config = Config::load($root);
    $paths = $config->paths();
    $pages = new PageRepository($paths, $files, new HtmlContent());
    $posts = new PostRepository($paths, $files, new HtmlContent());
    $audit = new AuditLog($paths, $files);
    $session = new Session('press_list_test', $paths->dataPath('sessions'));
    $csrf = new Csrf($session);
    $owner = ['username' => 'owner', 'role' => 'owner'];
    $author = ['username' => 'writer', 'role' => 'author'];
    $pageUi = new PageController($config, $pages, $posts, $csrf, $audit, $owner);
    $postUi = new PostController($config, $pages, $posts, $csrf, $audit, $author);
    $mediaUi = new MediaController($config, $csrf, $audit, $owner);
    listCheck(str_contains($mediaUi->index()->content(), 'id="bp-media-upload" open'), 'Empty media starts with upload.');

    for ($i = 1; $i <= 201; ++$i) {
        $slug = sprintf('entry-%03d', $i);
        $files->write($paths->contentPath("assets/documents/$slug.txt"), 'Sample');
        if ($i > 102) continue;
        foreach (['pages', 'posts'] as $type) {
            $files->writeJson($paths->contentPath("$type/$slug/meta.json"), [
                'slug' => $slug, 'title' => $slug . ' <Test>', 'author' => $i === 102 ? 'other' : 'writer',
                'status' => $i === 102 && $type === 'pages' ? 'trashed' : 'draft',
                'parent_slug' => $i === 101 ? 'entry-050' : '',
            ]);
            $files->write($paths->contentPath("$type/$slug/body.html"), '<p>Body</p>');
        }
    }
    $files->write($paths->contentPath('assets/images/entry-000.png'), 'Excluded');

    foreach (['pages' => $pageUi, 'posts' => $postUi, 'media' => $mediaUi] as $type => $ui) {
        $media = $type === 'media';
        $size = $media ? 100 : 50;
        $query = ['q' => 'entry'] + ($media ? ['type' => 'documents', 'sort' => 'name'] : ['status' => 'draft']);
        $load = static fn(int $page, string $snapshot = '') =>
            $ui->index(new Request('GET', '/admin/' . $type, $query + ['page' => $page], [], ['HTTP_X_PRESS_LIST' => $snapshot]));
        $html = $load(1)->content();
        preg_match('/<tbody id="bp-list-rows">(.*?)<\/tbody>/s', $html, $first);
        listCheck(substr_count($first[1] ?? '', '<tr>') === $size, "$type initial batch");
        listCheck(str_contains($html, '/sub/admin/' . $type . '?' . htmlspecialchars(http_build_query($query)) . '&amp;page=2'), "$type mounted filters");
        listCheck((bool)preg_match('/data-bp-list="([a-f0-9]{64})"/', $html, $match), "$type list state");
        $snapshot = $match[1];
        $fallback = $load(2)->content();
        listCheck(str_contains($fallback, 'rel="prev"') && str_contains($fallback, 'rel="next"'), "$type non-JavaScript navigation");
        $response = $load(2, $snapshot);
        listCheck($response->status() === 200 && $response->headers()['Cache-Control'] === 'private, no-store', "$type private response");
        $second = json_decode($response->content(), true, flags: JSON_THROW_ON_ERROR);
        $third = json_decode($load(3, $snapshot)->content(), true, flags: JSON_THROW_ON_ERROR);
        listCheck(substr_count($second['rows'], '<tr>') === $size && $second['start'] === $size && $second['end'] === 2 * $size, "$type second batch");
        listCheck(str_ends_with($second['next'], 'page=3') && $third['next'] === null && substr_count($third['rows'], '<tr>') === 1, "$type final batch");
        listCheck(str_contains($second['rows'], 'action="/sub/admin/' . $type . '/') && str_contains($second['rows'], $csrf->field()), "$type localized action with CSRF");
        if ($media) {
            $emptySort = $ui->index(new Request('GET', '/admin/media', ['sort' => ''], [], []))->content();
            listCheck(str_contains($emptySort, '?sort=newest&amp;page=2'), 'Empty sort must retain a consistent default between batches.');
            listCheck(str_contains($third['rows'], 'entry-201.txt') && str_contains($third['rows'], 'data-confirm="Delete') && str_contains($third['rows'], 'data-copy-target='), 'Loaded media actions');
            $files->write($paths->contentPath('assets/documents/entry-000.txt'), 'New file');
            listCheck($load(2, $snapshot)->status() === 409, 'Changed inventory requires refresh.');
            listCheck((bool)preg_match('/name="file_stamp" value="([a-f0-9]{64})"/', $third['rows'], $stamp), 'Appended row needs a file stamp');
            $file = 'documents/entry-201.txt';
            $path = $paths->contentPath('assets/' . $file);
            $delete = static fn(string $stamp) => $mediaUi->delete(new Request('POST', '/admin/media/delete', [], [
                'csrf_token'=>$csrf->token(), 'storage'=>'assets', 'file'=>$file, 'file_stamp'=>$stamp,
            ], []));
            $files->write($path . '.tmp', 'New123');
            rename($path . '.tmp', $path);
            listCheck($delete($stamp[1])->status() === 409 && $delete('')->status() === 409 && file_get_contents($path) === 'New123',
                'A stale or missing stamp must not remove a same-size replacement.');
            listCheck($delete(\Batoi\Press\Core\AssetManager::fileStamp($path))->status() < 400 && !is_file($path), 'Fresh media deletion');
        } else {
            $rows = $first[1] . $second['rows'] . $third['rows'];
            listCheck(!str_contains($rows, 'entry-102') && str_contains($rows, '&lt;Test&gt;'), "$type visible records only, titles escaped");
            $record = ($type === 'pages' ? $pages : $posts)->findBySlug('entry-101');
            listCheck(str_contains($rows, ContentRevision::for($record)), "$type body-aware action revision");
            if ($type === 'pages') listCheck(str_starts_with(strip_tags($second['rows']), 'entry-101') && str_contains($second['rows'], '/entry-050/entry-101'), 'Page tree order and nested route cross a batch boundary.');
        }
    }
    $session->destroy();
    echo "Admin list checks passed\n";
} finally {
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($root);
    }
}
