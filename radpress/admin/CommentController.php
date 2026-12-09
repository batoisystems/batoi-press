<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\{CommentRepository, PostRepository, PublicationState};
use Batoi\Press\Core\{AuditLog, Request, Response};
use Batoi\Press\Security\Csrf;
use RuntimeException;

final class CommentController
{
    private const ROUTE = '/admin/comments';
    private const ACTIONS = ['approved' => 'Approve', 'hidden' => 'Hide', 'spam' => 'Mark spam', 'pending' => 'Return to pending'];
    private const PAGE_SIZE = 25;

    public function __construct(
        private readonly CommentRepository $comments,
        private readonly PostRepository $posts,
        private readonly Csrf $csrf,
        private readonly AuditLog $audit,
        private readonly string $actor
    ) {
    }

    public function handle(Request $request): Response
    {
        $status = $request->input('status', 'pending');
        if (!isset(CommentRepository::STATUSES[$status])) $status = 'pending';
        if ($request->method === 'POST') return $this->moderate($request, $status);
        if ($request->method !== 'GET') {
            return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, POST');
        }

        try {
            $rows = $this->comments->queue($status);
        } catch (RuntimeException) {
            return Response::html(AdminLayout::message('Comments unavailable', 'The comment queue could not be read.', true), 503);
        }
        usort($rows, static fn(array $a, array $b): int =>
            strcmp($b['created_at'], $a['created_at']) ?: strcmp($b['id'], $a['id']));
        $lastPage = max(1, (int)ceil(count($rows) / self::PAGE_SIZE));
        $page = max(1, min($lastPage, (int)$request->input('page', '1')));
        $posts = [];
        foreach ($this->posts->metadata() as $post) {
            $posts[CommentRepository::postKey($post)] = $post;
        }
        $body = AdminLayout::pageHeader('Comments', 'Review and moderate comments on your posts.');
        if ($request->input('updated') === '1') $body .= '<p class="bp-notice" role="status">Comment updated.</p>';
        $body .= '<nav class="bp-admin-tabs" aria-label="Comment status">';
        foreach (CommentRepository::STATUSES as $key => $label) {
            $body .= '<a class="bp-admin-tab' . ($key === $status ? ' is-active' : '') . '" href="'
                . self::ROUTE . '?status=' . $key . '"' . ($key === $status ? ' aria-current="page"' : '') . '>' . $label . '</a>';
        }
        $body .= '</nav>';
        if ($rows === []) {
            $body .= '<p>No ' . strtolower(CommentRepository::STATUSES[$status]) . ' comments.</p>';
        }
        foreach (array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE) as $row) {
            $body .= $this->row($row, $posts[$row['post_key']] ?? null, $status, $page);
        }
        if ($lastPage > 1) {
            $base = self::ROUTE . '?status=' . $status . '&amp;page=';
            $body .= '<nav class="bp-comment-pagination" aria-label="Comment queue pages">';
            if ($page > 1) $body .= '<a href="' . $base . ($page - 1) . '">Previous</a>';
            $body .= '<span>Page ' . $page . ' of ' . $lastPage . '</span>';
            if ($page < $lastPage) $body .= '<a href="' . $base . ($page + 1) . '">Next</a>';
            $body .= '</nav>';
        }
        return Response::html(AdminLayout::render('Comments', $body));
    }

    private function row(array $row, ?array $post, string $status, int $page): string
    {
        $escape = AdminLayout::e(...);
        $title = $escape((string)($post['title'] ?? $row['post_title']));
        if ($post !== null && PublicationState::isPublic($post)) {
            $title = '<a href="' . $escape(\bp_url($this->posts->publicPath($post) . '#bp-comments')) . '">' . $title . '</a>';
        }
        $body = '<p>On ' . $title . ' · <time datetime="' . $escape($row['created_at']) . '">'
            . $escape(\bp_date($row['created_at'])) . '</time></p>'
            . '<p class="bp-comment-text">' . $escape($row['body']) . '</p>'
            . '<form class="bp-comment-actions" method="post" action="' . self::ROUTE . '">'
            . $this->csrf->field()
            . '<input type="hidden" name="post_key" value="' . $escape($row['post_key']) . '">'
            . '<input type="hidden" name="comment_id" value="' . $escape($row['id']) . '">'
            . '<input type="hidden" name="revision" value="' . ContentRevision::for($row) . '">'
            . '<input type="hidden" name="status" value="' . $status . '">'
            . '<input type="hidden" name="page" value="' . $page . '">';
        foreach (self::ACTIONS as $key => $label) {
            if ($key === $status) continue;
            $body .= '<button type="submit" name="decision" value="' . $key . '" class="bp-button'
                . ($key !== 'approved' ? ' bp-button-secondary' : '') . '">' . $label . '</button>';
        }
        return AdminLayout::section($row['name'], $body . '</form>');
    }

    private function moderate(Request $request, string $status): Response
    {
        if (!$this->csrf->validate($request->input('csrf_token'))) {
            return Response::html(AdminLayout::message('Comment was not updated', 'Reload the queue and try again.', true), 400);
        }
        $decision = $request->input('decision');
        $id = $request->input('comment_id');
        try {
            $this->comments->moderate($request->input('post_key'), $id, $request->input('revision'), $decision, $this->actor);
        } catch (RuntimeException) {
            return Response::html(AdminLayout::message('Comment was not updated', 'Reload the queue. The comment may have changed or storage may be unavailable.', true), 409);
        }
        $this->audit->record($this->actor, 'comment.' . $decision, $id, (string)($request->server['REMOTE_ADDR'] ?? ''));
        $page = max(1, (int)$request->input('page', '1'));
        return Response::redirect(self::ROUTE . '?status=' . $status . '&page=' . $page . '&updated=1', 303);
    }
}
