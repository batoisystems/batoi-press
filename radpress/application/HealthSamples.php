<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config, FileStore, Request, Response};

/** Observe only the structural facts of already-rendered, anonymous public HTML. */
final class HealthSamples
{
    private const TTL = 43200;
    private readonly string $directory;

    public function __construct(private readonly Config $config)
    {
        $this->directory = $config->paths()->dataPath('integrations/studio-health');
    }

    private function read(string $name, int $limit): array
    {
        $file = $this->directory . '/' . $name;
        if (is_link($this->directory) || is_link($file) || !is_file($file)) return [];
        $raw = @file_get_contents($file, false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) return [];
        $value = json_decode($raw, true, 12);
        return is_array($value) ? $value : [];
    }

    private function write(string $name, array $data): void
    {
        $file = $this->directory . '/' . $name;
        if (is_link($this->directory) || is_link($file)) throw new \RuntimeException('Linked sample storage.');
        (new FileStore())->write($file, json_encode($data, JSON_THROW_ON_ERROR));
        @chmod($file, 0600);
    }

    /** Fixed slots bound storage even when permalinks change frequently. */
    public function plan(array $routes, string $fingerprint, int $until): void
    {
        $slots = [];
        foreach ($routes as $slot => $path) $slots[hash('sha256', $path)] = $slot;
        $this->write('observe.json', ['slots' => $slots, 'revision' => $fingerprint, 'until' => $until]);
    }

    public function sample(int $slot, string $path, string $revision, int $now): ?array
    {
        $sample = $this->read('sample-' . $slot . '.json', 8192);
        if (($sample['revision'] ?? '') !== $revision || ($sample['path'] ?? '') !== hash('sha256', $path)
            || ($sample['at'] ?? 0) > $now || ($sample['at'] ?? 0) + self::TTL <= $now) return null;
        return $sample;
    }

    public function marker(): string
    {
        return (string)($this->read('samples-updated.json', 128)['id'] ?? '');
    }

    public static function observe(Config $config, Request $request, Response $response): void
    {
        if ($request->header('Host') === '' || $request->method !== 'GET' || $request->query !== [] || $request->post !== [] || $response->status() !== 200
            || $request->header('Cookie') !== '' || $request->header('Authorization') !== ''
            || isset($request->server['PHP_AUTH_USER']) || isset($request->server['REMOTE_USER'])
            || session_status() === PHP_SESSION_ACTIVE || !empty($_COOKIE)
            || !in_array(strtolower((string)($request->server['HTTPS'] ?? '')), ['on','1'], true)) return;
        $headers = array_change_key_case($response->headers());
        if (!str_starts_with($headers['content-type'] ?? '', 'text/html') || isset($headers['set-cookie'])
            || preg_match('/\b(?:private|no-store)\b/i', $headers['cache-control'] ?? '')) return;
        foreach (headers_list() as $header) if (stripos($header, 'Set-Cookie:') === 0) return;
        try {
            $store = new self($config);
            $plan = $store->read('observe.json', 262144);
            $now = time();
            $digest = hash('sha256', $request->path);
            $slot = $plan['slots'][$digest] ?? null;
            if (!is_int($slot) || $slot < 0 || $slot >= HealthInventory::MAX_ENTRIES || ($plan['until'] ?? 0) <= $now) return;
            $base = HealthIdentity::base($config->site());
            if ($base === null || $base . $request->path !== 'https://' . strtolower($request->header('Host'))
                . ($request->server['REQUEST_URI'] ?? '')) return;
            $existing = $store->sample($slot, $request->path, $plan['revision'], $now);
            if ($existing && $existing['at'] + 3600 > $now) return;
            $facts = HealthRules::inspect($response->content(), $base . $request->path, false, $headers['x-robots-tag'] ?? '');
            if (!$facts) return;
            $store->write('sample-' . $slot . '.json', ['revision' => $plan['revision'], 'path' => $digest,
                'at' => $now, 'expires' => $now + self::TTL, 'facts' => $facts]);
            $store->write('samples-updated.json', ['id' => bin2hex(random_bytes(12))]);
        } catch (\Throwable) {
            // A failed observation must never interfere with delivery.
        }
    }
}
