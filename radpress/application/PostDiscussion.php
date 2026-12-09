<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\CommentRepository;
use Batoi\Press\Core\{Config, Request, Response};
use Batoi\Press\Security\{Csrf, RateLimiter, Session};
use RuntimeException;

final class PostDiscussion
{
    private const PAGE_SIZE = 20;
    private const NAME_LIMIT = 80;
    private const BODY_LIMIT = 2000;

    public function __construct(private readonly Config $config)
    {
    }

    public function handle(array $post, string $postPath, Request $request, bool $expanded): array|Response
    {
        $discussionPath = $postPath . '?discussion=1';
        $repository = new CommentRepository($this->config->paths());
        $key = CommentRepository::postKey($post);
        $name = $body = $error = $formId = $csrfField = '';
        $sent = false;
        $status = 200;

        try {
            $approved = $repository->approved($post);
            if ($expanded) {
                [$status, $name, $body, $error, $formId, $csrfField, $sent] = $this->form(
                    $repository, $post, $key, $request
                );
                if ($status === 303) {
                    return Response::redirect($discussionPath . '#bp-comments', 303)
                        ->withHeader('Cache-Control', 'private, no-store');
                }
            }
        } catch (RuntimeException) {
            return [
                'html' => '<section class="bp-post-comments" id="bp-comments"><h2>Comments</h2><p>Comments are temporarily unavailable.</p></section>',
                'status' => $expanded ? 503 : 200,
            ];
        }

        usort($approved, static fn(array $a, array $b): int =>
            strcmp($b['created_at'], $a['created_at']) ?: strcmp($b['id'], $a['id']));
        $count = count($approved);
        $lastPage = max(1, (int)ceil($count / self::PAGE_SIZE));
        $page = $expanded ? max(1, min($lastPage, (int)$request->input('comments_page', '1'))) : 1;
        $visible = array_slice($approved, ($page - 1) * self::PAGE_SIZE, $expanded ? self::PAGE_SIZE : 5);
        $pageUrl = static fn(int $number): string => \bp_url($discussionPath . '&comments_page=' . $number . '#bp-comments');
        $site = $this->config->site();
        $nameLimit = self::NAME_LIMIT;
        $bodyLimit = self::BODY_LIMIT;
        ob_start();
        require __DIR__ . '/../theme/default/partials/comments.php';
        return ['html' => (string)ob_get_clean(), 'status' => $status];
    }

    private function form(CommentRepository $repository, array $post, string $key, Request $request): array
    {
        $paths = $this->config->paths();
        $sessionName = 'bp_comments_' . substr(hash('sha256', $paths->root()), 0, 12);
        if (session_status() === PHP_SESSION_ACTIVE && session_name() !== $sessionName) session_write_close();
        $session = new Session($sessionName, $paths->dataPath('sessions/comments'));
        $csrf = new Csrf($session);
        $forms = array_filter((array)$session->get('comment_forms', []), static fn(array $form): bool => $form['expires'] > time());
        $status = 200;
        $name = $body = $error = '';
        $sent = $session->get('comment_received') === $key;
        if ($sent) $session->remove('comment_received');

        if ($request->method === 'POST') {
            $formId = $request->input('comment_form');
            $name = $request->input('comment_name');
            $body = str_replace(["\r\n", "\r"], "\n", $request->input('comment_body'));
            $validName = preg_match('/^[^\x00-\x1f\x7f]{1,' . self::NAME_LIMIT . '}$/uD', $name) === 1;
            $validBody = preg_match('/^[^\x00-\x08\x0b-\x1f\x7f]{1,' . self::BODY_LIMIT . '}$/uD', $body) === 1;

            if (!$csrf->validate($request->input('csrf_token')) || ($forms[$formId]['post'] ?? null) !== $key) {
                $status = 400;
                $error = 'This form expired. Review your comment and submit again.';
            } elseif (!$validName || !$validBody) {
                $status = 422;
                $error = 'Enter a display name of up to 80 characters and a comment of up to 2,000 characters.';
            } elseif (!(new RateLimiter($paths, 5, 600))->consume('comments:' . ($request->server['REMOTE_ADDR'] ?? 'unknown'))) {
                $status = 429;
                $error = 'Too many comments submitted. Try again in a few minutes.';
            } else {
                if ($request->input('comment_website') === '') {
                    $repository->submit($post, $formId, $name, $body);
                }
                unset($forms[$formId]);
                $session->set('comment_forms', $forms);
                $session->set('comment_received', $key);
                return [303, '', '', '', '', '', false];
            }
            if (!$validName) $name = '';
            if (!$validBody) $body = '';
        }

        $formId = bin2hex(random_bytes(16));
        $forms[$formId] = ['post' => $key, 'expires' => time() + 3600];
        $session->set('comment_forms', array_slice($forms, -20, null, true));
        return [$status, $name, $body, $error, $formId, $csrf->field(), $sent];
    }
}
