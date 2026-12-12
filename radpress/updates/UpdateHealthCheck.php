<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Core\Paths;

final class UpdateHealthCheck
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function run(array $manifest): array
    {
        $errors = [];

        foreach ($this->requiredFiles() as $file) {
            if (!is_file($this->paths->root() . '/' . $file)) {
                $errors[] = 'Missing required file: ' . $file;
            }
        }

        foreach ($this->requiredJsonFiles() as $file) {
            $path = $this->paths->root() . '/' . $file;
            $decoded = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
            if (!is_array($decoded)) {
                $errors[] = 'Invalid JSON file: ' . $file;
            }
        }

        $writable = [
            'config' => $this->paths->configPath(),
            'content' => $this->paths->contentPath(),
            'data' => $this->paths->dataPath(),
        ];
        foreach ($this->requiredWritableDirs() as $dir) {
            $writable['data/' . $dir] = $this->paths->dataPath($dir);
        }
        foreach ($writable as $dir => $path) {
            if (!is_dir($path) || !is_writable($path)) {
                $errors[] = 'Directory is not writable: ' . $dir;
            }
        }

        foreach (($manifest['files'] ?? []) as $file) {
            if (!is_array($file)) {
                continue;
            }
            $targetRelative = trim(str_replace('\\', '/', (string)($file['target'] ?? $file['path'] ?? '')), '/');
            if ($targetRelative === '' || in_array('..', explode('/', $targetRelative), true)) {
                $errors[] = 'Invalid manifest target during health check.';
                continue;
            }

            $target = $this->paths->root() . '/' . $targetRelative;
            if (!is_file($target)) {
                $errors[] = 'Installed file is missing: ' . $targetRelative;
                continue;
            }

            $checksum = (string)($file['sha256'] ?? '');
            if ($checksum !== '' && hash_file('sha256', $target) !== strtolower($checksum)) {
                $errors[] = 'Installed file checksum failed: ' . $targetRelative;
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
        ];
    }

    /** Reuse updater runtime-directory checks without exposing absolute paths. */
    public function hosting(): array
    {
        $rows = \Batoi\Press\Core\RuntimeCapabilities::rows();
        $add = static function (string $name, bool $ok, string $severity, string $help) use (&$rows): void {
            $rows[] = ['name' => $name, 'status' => $ok ? 'OK' : $severity, 'help' => $ok ? 'Available' : $help];
        };
        foreach ($this->writableAreas() as $area => $ok) {
            $name = in_array($area, ['config', 'content', 'data'], true) ? ucfirst($area) : 'Runtime ' . $area;
            $blocking = in_array($area, ['config', 'content', 'data'], true);
            $add($name . ' writable', $ok, $blocking ? 'Blocking' : 'Blocks related operations',
                $blocking ? 'Ask the host to correct write permissions.' : 'Create the runtime directory and grant web PHP write access.');
        }
        foreach (['imagewebp' => 'WebP derivatives', 'imageavif' => 'AVIF derivatives'] as $function => $name) $add($name, function_exists($function), 'Optional', 'Install GD with this encoder; originals remain usable.');
        return $rows;
    }

    public function writableAreas(): array
    {
        $areas = ['config' => $this->paths->configPath(), 'content' => $this->paths->contentPath(), 'data' => $this->paths->dataPath()];
        foreach ($this->requiredWritableDirs() as $dir) $areas[$dir] = $this->paths->dataPath($dir);
        return array_map(static fn (string $path): bool => is_dir($path) && is_writable($path), $areas);
    }

    private function requiredFiles(): array
    {
        return [
            'public_html/index.php',
            'public_html/admin.php',
            'radpress/autoload.php',
        ];
    }

    private function requiredJsonFiles(): array
    {
        return [
            'radpress/config/paths.json',
            'radpress/config/site.json',
            'radpress/config/security.json',
            'radpress/config/update.json',
        ];
    }

    private function requiredWritableDirs(): array
    {
        return [
            'cache',
            'log',
            'sessions',
            'tmp',
        ];
    }
}
