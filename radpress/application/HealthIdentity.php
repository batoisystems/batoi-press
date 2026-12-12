<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\{FileStore, Paths, SocialMetadata};
use RuntimeException;

final class HealthIdentity
{
    public const STORAGE = 'integrations/studio-health/identity.json';
    public function __construct(private readonly Paths $paths, private readonly FileStore $files = new FileStore()) {}

    public function current(): ?string
    {
        $path = $this->paths->dataPath(self::STORAGE);
        if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('Linked identity storage is unsupported.');
        if (!is_file($path)) return null;
        $id = $this->files->readJson($path)['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $id)) {
            throw new RuntimeException('Invalid installation identity.');
        }
        return $id;
    }

    public function initialize(bool $rotate = false): string
    {
        if (!$rotate && ($id = $this->current()) !== null) return $id;
        $path = $this->paths->dataPath(self::STORAGE);
        if (is_link($path) || is_link(dirname($path)) || is_link($path . '.lock')) throw new RuntimeException('Linked identity storage is unsupported.');
        return $this->files->mutateJson($path, function (array $existing) use ($rotate): array {
            if (!$rotate && $existing !== []) return ['id' => $this->current()];
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
            $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
            return ['id' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4))];
        })['id'];
    }

    public static function base(array $site): ?string
    {
        $base = SocialMetadata::siteBase((string)($site['base_url'] ?? ''));
        $mount = (string)parse_url($base, PHP_URL_PATH);
        // Return only a usable site-relative mount. Never normalize ambiguous path segments.
        if ($base === '' || preg_match('#(?:^|/)\.{1,2}(?:/|$)|//|%#', $mount)) return null;
        return $base;
    }
}
