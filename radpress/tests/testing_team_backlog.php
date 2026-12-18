<?php
declare(strict_types=1);

use Batoi\Press\Application\{ContentMutationService, ContentRevision, IdempotencyStore};
use Batoi\Press\Content\{PageRepository, PostRepository};
use Batoi\Press\Core\{Config, FileStore, HtmlContent, AuditLog, SocialMetadata, Appearance, Request};
use Batoi\Press\Admin\{PageController, PostController, UpdateController};
use Batoi\Press\Security\{Session, Csrf, AdminAccess};

require dirname(__DIR__) . '/autoload.php';
require_once dirname(__DIR__) . '/helpers/url.php';
require_once dirname(__DIR__) . '/helpers/esc.php';
$root = sys_get_temp_dir() . '/press-backlog-' . bin2hex(random_bytes(5));
$files = new FileStore();
function backlogCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function backlogDenied(callable $action): void { try { $action(); } catch (RuntimeException) { return; } throw new RuntimeException('Expected refusal.'); }
try {
    foreach (['config', 'content/pages', 'content/posts', 'data/sessions', 'data/log', 'data/tmp'] as $dir) mkdir($root . '/radpress/' . $dir, 0700, true);
    $files->writeJson($root . '/radpress/config/paths.json', ['config'=>'radpress/config','content'=>'radpress/content','data'=>'radpress/data','theme'=>'radpress/theme','public_root'=>'public_html']);
    $files->writeJson($root . '/radpress/config/site.json', ['name'=>'Fixture', 'base_url'=>'https://example.test/sub', 'homepage'=>'home']);
    $files->writeJson($root . '/radpress/config/update.json', ['current_version'=>'3.0.0', 'require_signed_packages'=>true]);
    $config = Config::load($root);
    $pages = new PageRepository($config->paths(), $files, new HtmlContent());
    $posts = new PostRepository($config->paths(), $files, new HtmlContent());
    $audit = new AuditLog($config->paths(), $files);
    $service = new ContentMutationService($config, $pages, $posts, $audit, new IdempotencyStore($config->paths()));
    $owner = ['username'=>'owner','role'=>'owner'];
    $session = new Session('backlog_' . bin2hex(random_bytes(4)), $config->paths()->dataPath('sessions'));
    $csrf = new Csrf($session);
    $pageUi = new PageController($config, $pages, $posts, $csrf, $audit, $owner);
    $postUi = new PostController($config, $pages, $posts, $csrf, $audit, $owner);
    $input = ['title'=>'Example','slug'=>'example','status'=>'published','body'=>'<p>Keep this</p>', 'og_type'=>'article','og_title'=>'Sharing "title"','og_site_name'=>'Fixture Social','og_description'=>'Social description','og_url'=>'https://example.test/example','og_image'=>'https://example.test/image.png','twitter_card'=>'summary_large_image','twitter_title'=>'Twitter title','twitter_description'=>'Twitter description','twitter_image'=>'https://example.test/twitter.png'];
    $pages->save($input, 'owner');
    $record = $pages->findBySlug('example');
    foreach (SocialMetadata::FIELDS as $field) backlogCheck($record[$field] === $input[$field], 'Social field must persist: ' . $field);
    $service->saveFromAdmin('page', ['original_slug'=>'example','slug'=>'example','title'=>'Changed','status'=>'published'], ContentRevision::for($record), 'owner');
    $record = $pages->findBySlug('example');
    backlogCheck($record['og_title'] === $input['og_title'], 'Ordinary edits preserve social metadata.');
    foreach (SocialMetadata::FIELDS as $field) backlogCheck(str_contains($pageUi->edit('example')->content(), 'name="' . $field . '"'), 'SEO editor field missing.');
    foreach (['javascript:alert(1)', 'https://user:secret@example.test/image', '//example.test/a', 'https://example.test/%0aevil'] as $url) backlogDenied(fn()=>SocialMetadata::normalize(['og_image'=>$url]));
    backlogDenied(fn()=>SocialMetadata::normalize(['twitter_card'=>'player']));
    $tags = SocialMetadata::render($record + [], ['name'=>'Fixture'], 'Fallback', 'Description', 'https://example.test/', false);
    backlogCheck(str_contains($tags, 'Sharing &quot;title&quot;') && str_contains($tags, 'name="twitter:card"'), 'Social output must escape attributes and include Twitter.');
    backlogCheck(SocialMetadata::canonical('https://example.test/sub', '/sub/example?tracking=1') === 'https://example.test/sub/example', 'Subdirectory must not duplicate in canonical URL.');
    $name = 'Quotes " & </script><script>unexpected()</script>';
    $block = SocialMetadata::jsonLd(['@type'=>'WebSite', 'name'=>$name]);
    backlogCheck(substr_count($block, '<script') === 1 && substr_count($block, '</script>') === 1, 'Metadata must stay inside one JSON-LD block.');
    $json = json_decode(strip_tags($block), true, 32, JSON_THROW_ON_ERROR);
    backlogCheck($json === ['@context'=>'https://schema.org', '@type'=>'WebSite', 'name'=>$name], 'JSON-LD must preserve published text.');
    backlogCheck(str_contains(Appearance::footerIcon('uif:rss-feed'), 'data-uif-icon="rss-feed"'), 'UIF icon token renders.');
    backlogCheck(!str_contains(Appearance::footerIcon('<img onerror=alert(1)>'), '<img'), 'Footer markup must remain text.');
    backlogCheck(str_contains(Appearance::footerIcon('↗'), '↗'), 'Unicode symbols remain supported.');
    // RADX page 3: Duplicate is private, revision-aware, and does not mutate its source.
    $sourceBefore = $record;
    $badCopy = $pageUi->duplicate(new Request('POST', '/admin/pages/duplicate', [], ['slug'=>'example'], []));
    backlogCheck($badCopy->status() === 400, 'Duplicate requires CSRF.');
    backlogCheck($pageUi->duplicate(new Request('GET', '/admin/pages/duplicate', [], [], []))->status() === 405, 'Duplicate is POST-only.');
    backlogDenied(fn()=> $service->duplicateFromAdmin('page', 'example', 'stale', $owner));
    backlogDenied(fn()=> $service->duplicateFromAdmin('page', 'example', ContentRevision::for($record), ['username'=>'viewer','role'=>'viewer']));
    $copyMeta = $service->duplicateFromAdmin('page', 'example', ContentRevision::for($record), $owner);
    $copy = $pages->findBySlug($copyMeta['slug']);
    $copy2 = $service->duplicateFromAdmin('page', 'example', ContentRevision::for($record), $owner);
    backlogCheck($copy['id'] !== $record['id'] && $copy['slug'] !== $record['slug'] && $copy2['slug'] !== $copy['slug'], 'Copies have distinct identity and routes.');
    backlogCheck($copy['status'] === 'draft' && $copy['publish_at'] === '' && $copy['unpublish_at'] === '' && $copy['parent_slug'] === '', 'Copies must not inherit publication, scheduling, or hierarchy.');
    backlogCheck($copy['body'] === $record['body'] && $copy['og_title'] === $record['og_title'] && empty($copy['og_url']), 'Copy retains content/metadata but clears the source sharing URL.');
    backlogCheck($pages->findBySlug('example') === $sourceBefore, 'Duplicate must not rewrite its source.');
    $createdCopy = $pageUi->duplicate(new Request('POST', '/admin/pages/duplicate', [], ['csrf_token'=>$csrf->token(), 'slug'=>'example', 'expected_revision'=>ContentRevision::for($record)], []));
    backlogCheck($createdCopy->status() === 302 && str_contains($createdCopy->headers()['Location'], '/admin/pages/edit/'), 'Duplicate opens the new draft editor.');
    backlogCheck(AdminAccess::canAccess(['role'=>'editor'], '/admin/pages/duplicate', 'POST') && !AdminAccess::canAccess(['role'=>'author'], '/admin/pages/duplicate', 'POST'), 'Page duplicate role boundary.');
    $pages->save(['title'=>str_repeat('é', 100), 'slug'=>'unicode-copy', 'status'=>'scheduled', 'publish_at'=>'2099-01-01T00:00:00Z', 'custom_css'=>'.fixture{color:red}', 'custom_js'=>'document.documentElement.classList.add("fixture")', 'blocks'=>[['type'=>'html','body'=>'<p>First</p>'], ['type'=>'html','body'=>'<p>Second</p>']]], 'owner');
    $unicodeSource = $pages->findBySlug('unicode-copy');
    $unicodeMeta = $service->duplicateFromAdmin('page', 'unicode-copy', ContentRevision::for($unicodeSource), $owner);
    $unicodeCopy = $pages->findBySlug($unicodeMeta['slug']);
    backlogCheck(strlen($unicodeCopy['title']) <= 200 && preg_match('//u', $unicodeCopy['title']) === 1, 'Long Unicode copy titles remain editable and valid UTF-8.');
    backlogCheck($unicodeCopy['blocks'] === $unicodeSource['blocks'] && $unicodeCopy['custom_css'] === $unicodeSource['custom_css'] && $unicodeCopy['custom_js'] === $unicodeSource['custom_js'] && $unicodeCopy['status'] === 'draft' && $unicodeCopy['publish_at'] === '', 'Page duplication preserves blocks and page assets without copying the schedule.');
    $rev = ContentRevision::for($record);
    backlogDenied(fn()=> $service->trashFromAdmin('page','example','stale',$owner));
    backlogDenied(fn()=> $service->trashFromAdmin('page','example',$rev,['username'=>'reader','role'=>'viewer']));
    $service->trashFromAdmin('page','example',$rev,$owner);
    $trashed = $pages->findBySlug('example');
    backlogCheck($trashed['status'] === 'trashed' && $pages->allPublished() === [], 'Trashed pages must not remain public.');
    backlogCheck($trashed['body'] === $record['body'] && $trashed['og_title'] === $record['og_title'], 'Trash retains body and metadata.');
    backlogCheck(!str_contains($pageUi->index()->content(), '>Changed</strong>'), 'Default list excludes Trash.');
    $_GET['status'] = 'trashed';
    backlogCheck(str_contains($pageUi->index()->content(), 'Restore draft'), 'Trash filter exposes restoration.');
    $_GET = [];
    backlogDenied(fn()=> $service->saveFromAdmin('page', ['original_slug'=>'example','slug'=>'example','title'=>'Bypass','status'=>'published'], ContentRevision::for($trashed), 'owner'));
    $badCsrf = $pageUi->trash(new Request('POST','/admin/pages/trash',[],['slug'=>'example','decision'=>'restore'],[]));
    backlogCheck($badCsrf->status() === 400, 'Trash requires CSRF.');
    $response = $pageUi->trash(new Request('POST','/admin/pages/trash',[],['csrf_token'=>$csrf->token(),'slug'=>'example','decision'=>'restore','expected_revision'=>ContentRevision::for($trashed)],[]));
    backlogCheck($response->status() === 302 && $pages->findBySlug('example')['status'] === 'draft', 'Restore returns content privately to draft.');
    $pages->save(['title'=>'Home','slug'=>'home','body'=>'Home','status'=>'published'], 'owner');
    backlogDenied(fn()=> $service->trashFromAdmin('page','home',ContentRevision::for($pages->findBySlug('home')),$owner));
    $pages->save(['title'=>'Child','slug'=>'child','parent_slug'=>'example','body'=>'Child'], 'owner');
    backlogDenied(fn()=> $service->trashFromAdmin('page','example',ContentRevision::for($pages->findBySlug('example')),$owner));
    $posts->save(['title'=>'Post','slug'=>'post','body'=>'Post','status'=>'published','tags'=>'one,two','og_title'=>'Post social'], 'alice');
    $post = $posts->findBySlug('post');
    backlogDenied(fn()=> $service->trashFromAdmin('post','post',ContentRevision::for($post),['username'=>'bob','role'=>'author']));
    backlogDenied(fn()=> $service->duplicateFromAdmin('post', 'post', ContentRevision::for($post), ['username'=>'bob','role'=>'author']));
    $postCopy = $service->duplicateFromAdmin('post', 'post', ContentRevision::for($post), ['username'=>'alice','role'=>'author']);
    backlogCheck($postCopy['status'] === 'draft' && $postCopy['published_at'] === '' && $postCopy['tags'] === ['one','two'] && $postCopy['author'] === 'alice', 'Own-post duplication retains taxonomy and current authorship without publishing.');
    backlogCheck(AdminAccess::canAccess(['role'=>'author'], '/admin/posts/duplicate', 'POST') && !AdminAccess::canAccess(['role'=>'viewer'], '/admin/posts/duplicate', 'POST'), 'Post duplication route permissions.');
    $service->trashFromAdmin('post','post',ContentRevision::for($post),['username'=>'alice','role'=>'author']);
    backlogCheck($posts->allPublished() === [] && $posts->findBySlug('post')['tags'] === ['one','two'], 'Post deletion retains tags privately.');
    backlogCheck(AdminAccess::canAccess(['role'=>'author'],'/admin/posts/trash','POST') && !AdminAccess::canAccess(['role'=>'viewer'],'/admin/posts/trash','POST'), 'Route permissions remain scoped.');
    foreach (SocialMetadata::FIELDS as $field) backlogCheck(str_contains($postUi->edit()->content(), 'name="' . $field . '"'), 'Post SEO field missing.');
    $updates = new UpdateController($config, $csrf, $audit, $owner, $session);
    backlogCheck(str_contains($updates->index()->content(), 'Optional, but recommended'), 'Checksum remains optional.');
    $oversizedZip = $updates->stage($csrf->token(), ['package' => ['error' => UPLOAD_ERR_INI_SIZE]], '');
    backlogCheck($oversizedZip->status() === 413 && str_contains($oversizedZip->content(), 'upload_max_filesize'), 'Staging must explain the PHP ZIP size limit.');
    $postLimit = ini_parse_quantity((string)ini_get('post_max_size'));
    if ($postLimit > 0 && $postLimit < PHP_INT_MAX) {
        $oversizedRequest = $updates->stage('', [], '', $postLimit + 1);
        backlogCheck($oversizedRequest->status() === 413 && str_contains($oversizedRequest->content(), 'post_max_size'), 'Staging must identify an oversized request even when PHP discards its form token.');
    }
    require_once dirname(__DIR__) . '/helpers/date.php';
    $site = ['name'=>'Fixture'];
    $posts = [['slug'=>'one','title'=>'One','published_at'=>'2026-09-28']];
    $pageCount = 2; $pageNumber = 1;
    ob_start(); require dirname(__DIR__) . '/theme/default/layouts/blog.php'; $archive = ob_get_clean();
    backlogCheck(str_contains($archive, 'data-bp-load-more') && str_contains($archive, 'rel="next"') && str_contains($archive, '>Load More</a>'), 'Default archive retains a non-JavaScript Load More link.');
    $posts[0]['subtitle'] = 'Editorial <subtitle> & summary';
    $posts[0]['seo_description'] = 'Search-only metadata';
    ob_start(); require dirname(__DIR__) . '/theme/default/layouts/blog.php'; $subtitleListing = ob_get_clean();
    backlogCheck(str_contains($subtitleListing, 'Editorial &lt;subtitle&gt; &amp; summary') && !str_contains($subtitleListing, 'Search-only metadata'), 'Blog renders escaped editorial subtitle, not SEO description.');
    $site['posts_load_more'] = false;
    ob_start(); require dirname(__DIR__) . '/theme/default/layouts/blog.php'; $archive = ob_get_clean();
    backlogCheck(!str_contains($archive, 'data-bp-load-more') && str_contains($archive, '>Next</a>'), 'Explicit pagination-only preference remains supported.');
    $session->destroy();
    echo "Testing-team backlog checks passed\n";
} finally {
    $_GET = [];
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($root);
    }
}
