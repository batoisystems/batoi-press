<?php
declare(strict_types=1);

namespace Batoi\Press\Core;

final class Config
{
    private array $site;
    private array $routes;
    private array $security;
    private array $update;
    private array $aif;
    private array $editor;
    private array $integrations;

    private function __construct(
        private readonly Paths $paths,
        private readonly FileStore $files,
        bool $inspect = false
    ) {
        if ($inspect) {
            $journal = $paths->dataPath('integrations/website-transactions/site.json');
            if (is_link($paths->configPath()) || is_link($paths->configPath('site.json'))
                || is_link($journal) || (is_file($journal) && ($files->readJson($journal)['state'] ?? '') === 'pending')) {
                throw new \RuntimeException('Site configuration requires recovery before inspection.');
            }
            $this->site = $this->readOptionalJson('site.json', []);
        } else {
            $this->site = (new \Batoi\Press\Content\WebsiteDocumentStore($this->paths, $this->files))->read('site');
        }
        $this->routes = $this->readOptionalJson('routes.json', []);
        $this->security = $this->readOptionalJson('security.json', []);
        $this->update = $this->readOptionalJson('update.json', []);
        $this->aif = $this->readOptionalJson('aif.json', []);
        $this->editor = $this->readOptionalJson('editor.json', []);
        $this->integrations = $this->readOptionalJson('integrations.json', []);
    }

    /** Read settings without creating lock files or replaying a pending website transaction. */
    public static function inspect(string $root): self
    {
        return self::load($root, true);
    }

    public static function load(string $root, bool $inspect = false): self
    {
        return new self(self::pathsFor($root), new FileStore(), $inspect);
    }

    /** Locate private locks before reading any settings changed by a theme publication. */
    public static function pathsFor(string $root): Paths
    {
        $pathFile = $root . '/radpress/config/paths.json';
        $pathConfig = is_file($pathFile) ? (new FileStore())->readJson($pathFile) : [];

        return new Paths($root, $pathConfig);
    }

    public function paths(): Paths
    {
        return $this->paths;
    }

    public function site(): array
    {
        return $this->site;
    }

    public function routes(): array
    {
        return $this->routes;
    }

    public function security(): array
    {
        return $this->security;
    }

    public function update(): array
    {
        return $this->update;
    }

    public function aif(): array
    {
        return $this->aif;
    }

    public function editor(): array
    {
        return $this->editor;
    }

    public function integrations(): array
    {
        return $this->integrations;
    }

    private function readOptionalJson(string $file, array $default): array
    {
        $path = $this->paths->configPath($file);
        return is_file($path) ? $this->files->readJson($path) : $default;
    }
}
