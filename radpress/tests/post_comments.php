<?php
declare(strict_types=1);

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\{CommentRepository, PostRepository};
use Batoi\Press\Core\{FileStore, HtmlContent, Paths};
use Batoi\Press\Security\AdminAccess;

require dirname(__DIR__) . '/autoload.php';

$root = sys_get_temp_dir() . '/press-comments-' . bin2hex(random_bytes(5));
$paths = new Paths($root);
$files = new FileStore();
$posts = new PostRepository($paths, $files, new HtmlContent());
$comments = new CommentRepository($paths, $files);

try {
    $post = $posts->save(['title' => 'Original', 'slug' => 'original', 'status' => 'published'], 'owner');
    $key = CommentRepository::postKey($post);
    $id = str_repeat('a', 32);
    $comments->submit($post, $id, 'Reader', 'First comment');
    $comments->submit($post, $id, 'Another name', 'Duplicate request');
    checkComment(count($comments->queue('pending')) === 1 && $comments->approved($post) === [], 'Deduplicate submissions and keep pending comments private.');
    $revision = static fn(string $status): string => ContentRevision::for($comments->queue($status)[0]);
    $initial = $revision('pending');
    $comments->moderate($key, $id, $initial, 'approved', 'editor');
    checkComment($comments->approved($post)[0]['body'] === 'First comment', 'Publish only the original approved comment.');
    try {
        $comments->moderate($key, $id, $initial, 'spam', 'owner');
        throw new RuntimeException('Stale moderation should fail.');
    } catch (RuntimeException $error) {
        checkComment(str_contains($error->getMessage(), 'Reload'), 'Reject moderation from a stale queue.');
    }
    $renamed = $posts->save(['title' => 'Renamed', 'slug' => 'renamed', 'original_slug' => 'original', 'status' => 'published'], 'owner');
    checkComment(CommentRepository::postKey($renamed) === $key && count($comments->approved($renamed)) === 1, 'Preserve the discussion after a post rename.');
    $other = $posts->save(['title' => 'New post', 'slug' => 'original', 'status' => 'published'], 'owner');
    checkComment($comments->approved($other) === [], 'Do not expose comments on a new post that reuses an old slug.');
    $comments->moderate($key, $id, $revision('approved'), 'pending', 'editor');
    try {
        $comments->moderate($key, $id, $initial, 'spam', 'owner');
        throw new RuntimeException('Stale moderation should fail even after returning to the prior status.');
    } catch (RuntimeException $error) {
        checkComment(str_contains($error->getMessage(), 'Reload'), 'Reject an obsolete revision after a status round trip.');
    }
    $comments->moderate($key, $id, $revision('pending'), 'hidden', 'admin');
    checkComment($comments->approved($renamed) === [] && count($comments->queue('hidden')) === 1, 'Hide comments while retaining them in moderation.');
    checkComment((fileperms($paths->contentPath('comments/' . $key . '.json')) & 0777) === 0600, 'Keep private comment files owner-readable and writable.');

    foreach (AdminAccess::ROLES as $role) {
        $canModerate = in_array($role, ['owner', 'admin', 'editor'], true);
        foreach (['GET', 'POST'] as $method) {
            checkComment(AdminAccess::canAccess(['role' => $role], '/admin/comments', $method) === $canModerate, 'Enforce moderation roles for reading and writing.');
        }
    }
    echo "Post comment checks passed\n";
} finally {
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) rmdir($item->getPathname());
            else unlink($item->getPathname());
        }
        rmdir($root);
    }
}

function checkComment(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
