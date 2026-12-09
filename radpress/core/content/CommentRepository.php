<?php
declare(strict_types=1);

namespace Batoi\Press\Content;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Core\{FileStore, Paths};
use RuntimeException;

final class CommentRepository
{
    public const STATUSES = ['pending' => 'Pending', 'approved' => 'Approved', 'hidden' => 'Hidden', 'spam' => 'Spam'];

    public function __construct(private readonly Paths $paths, private readonly FileStore $files = new FileStore())
    {
    }

    public static function postKey(array $post): string
    {
        return hash('sha256', PostRepository::identity($post));
    }

    public function submit(array $post, string $id, string $name, string $body): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Invalid comment identifier.');
        $key = self::postKey($post);
        $this->files->mutateJson($this->path($key), static function (array $rows) use ($post, $id, $key, $name, $body): array {
            $rows[$id] ??= [
                'id' => $id,
                'post_key' => $key,
                'post_title' => (string)$post['title'],
                'name' => $name,
                'body' => $body,
                'status' => 'pending',
                'created_at' => gmdate(DATE_ATOM),
            ];
            return $rows;
        });
    }

    public function approved(array $post): array
    {
        $path = $this->path(self::postKey($post));
        return is_file($path) ? $this->matching($path, 'approved') : [];
    }

    public function queue(string $status): array
    {
        $rows = [];
        foreach (glob($this->paths->contentPath('comments/*.json')) ?: [] as $path) {
            array_push($rows, ...$this->matching($path, $status));
        }
        return $rows;
    }

    public function moderate(string $key, string $id, string $revision, string $status, ?string $actor = null): void
    {
        if (!isset(self::STATUSES[$status]) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !preg_match('/^sha256:[a-f0-9]{64}$/D', $revision)) {
            throw new RuntimeException('Invalid moderation action.');
        }
        $path = $this->path($key);
        if (!is_file($path)) throw new RuntimeException('This comment is no longer available.');
        $this->files->mutateJson($path, static function (array $rows) use ($id, $revision, $status, $actor): array {
            if (!is_array($rows[$id] ?? null) || !hash_equals(ContentRevision::for($rows[$id]), $revision)) {
                throw new RuntimeException('This comment changed. Reload the queue before moderating it.');
            }
            $rows[$id]['status'] = $status;
            $rows[$id]['moderation_version'] = (int)($rows[$id]['moderation_version'] ?? 0) + 1;
            $rows[$id]['moderated_at'] = gmdate(DATE_ATOM);
            $rows[$id]['moderated_by'] = $actor;
            return $rows;
        });
    }

    private function matching(string $path, string $status): array
    {
        return array_values(array_filter($this->files->readJson($path), static fn(mixed $row): bool =>
            is_array($row) && ($row['status'] ?? null) === $status));
    }

    private function path(string $key): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) throw new RuntimeException('Invalid comment post.');
        return $this->paths->contentPath('comments/' . $key . '.json');
    }
}
