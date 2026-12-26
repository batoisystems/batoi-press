<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Core\{Config, FileStore, Request, Response};
use Throwable;

/** Browser reports are untrusted observations. They cannot change policy or activate permissions. */
final class CspReports
{
    private const DIRECTIVES = [
        'default-src','base-uri','object-src','frame-ancestors','form-action','script-src','script-src-elem',
        'script-src-attr','style-src','style-src-elem','style-src-attr','img-src','font-src','connect-src',
        'media-src','frame-src','worker-src','manifest-src','child-src','trusted-types','require-trusted-types-for',
    ];
    private const DAYS = 7;
    private const LIMIT = 128;

    public function __construct(private readonly Config $config) {}

    public function handle(Request $request): Response
    {
        $reply = static fn (int $status): Response => new Response('', $status, [
            'Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff',
        ] + match ($status) { 405 => ['Allow'=>'POST'], 429 => ['Retry-After'=>'60'], default => [] });
        if ($request->method !== 'POST') return $reply(405);
        if (strlen($request->rawBody) > 16384 || (int)$request->header('Content-Length') > 16384) return $reply(413);
        $type = strtolower(trim(explode(';', $request->header('Content-Type'))[0]));
        if (!in_array($type, ['application/csp-report','application/reports+json'], true)) return $reply(415);
        if (strtolower($request->header('Sec-Fetch-Site')) === 'cross-site') return $reply(403);
        $json = json_decode($request->rawBody, true, 10);
        $entries = $type === 'application/csp-report' ? [['type'=>'csp-violation','body'=>$json['csp-report'] ?? null]] : $json;
        if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries) > 8) return $reply(400);
        $rows = [];
        foreach ($entries as $entry) {
            if (($entry['type'] ?? '') !== 'csp-violation' || !is_array($entry['body'] ?? null)) return $reply(400);
            $body = $entry['body'];
            $directive = $body['effective-directive'] ?? $body['effectiveDirective'] ?? $body['violated-directive'] ?? null;
            $document = $body['document-uri'] ?? $body['documentURL'] ?? $entry['url'] ?? null;
            $blocked = $body['blocked-uri'] ?? $body['blockedURL'] ?? null;
            if (!in_array($directive, self::DIRECTIVES, true) || !is_string($document) || !is_string($blocked)
                || !($category = $this->category($document))) return $reply(400);
            $rows[] = ['directive'=>$directive,'origin'=>self::origin($blocked),'category'=>$category];
        }

        try {
            $file = $this->storage();
            if (!$file) return $reply(503);
            $now = time();
            $limited = false;
            (new FileStore())->mutateJson($file, function (array $state) use ($request, $rows, $now, &$limited): array {
                // One capped, rotating minute bucket. No raw address, visitor ID or per-client files.
                $rate = $state['rate'] ?? [];
                if (($rate['minute'] ?? null) !== intdiv($now, 60)) {
                    $rate = ['minute'=>intdiv($now, 60),'salt'=>bin2hex(random_bytes(16)),'total'=>0,'clients'=>[]];
                }
                $client = substr(hash_hmac('sha256', (string)($request->server['REMOTE_ADDR'] ?? ''), $rate['salt']), 0, 16);
                $next = ($rate['clients'][$client] ?? 0) + count($rows);
                if ($next > 24 || $rate['total'] + count($rows) > 240) {
                    $limited = true;
                    // Abort before FileStore replaces the file on a throttled request.
                    throw new \RuntimeException();
                }
                $rate['total'] += count($rows);
                $rate['clients'][$client] = $next;
                $groups = self::retained($state, $now);
                $cached = (new CspManager($this->config->paths()))->cached();
                $stamp = gmdate('Y-m-d\TH:i:s\Z', $now);
                foreach ($rows as $row) {
                    $revision = (string)($cached['revision'] ?? '');
                    // A delayed report cannot manufacture a revision or be attributed to a different release.
                    if (!preg_match('/^[0-9a-f]{16}$/D', $revision) || $revision !== ($request->query['revision'] ?? $revision)) $revision = '';
                    $row += ['revision'=>$revision ?: 'unknown',
                        'theme'=>$revision ? (string)($cached['theme'] ?? 'unknown') : 'unknown',
                        'version'=>$revision ? (string)($cached['version'] ?? 'unknown') : 'unknown'];
                    $id = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
                    $old = $groups[$id] ?? [];
                    unset($groups[$id]);
                    $groups[$id] = $row + ['first_at'=>$old['first_at'] ?? $stamp,'last_at'=>$stamp,'count'=>1 + ($old['count'] ?? 0)];
                }
                return ['rate'=>$rate,'groups'=>array_slice($groups, -self::LIMIT, null, true)];
            });
            return $reply(204);
        } catch (Throwable) {
            return $reply(!empty($limited) ? 429 : 503);
        }
    }

    public function recent(): array
    {
        $file = $this->storage();
        if (!$file || !is_file($file)) return [];
        try {
            $state = (new FileStore())->readJson($file);
            $now = time();
            $groups = self::retained($state, $now);
            if (count($groups) < count($state['groups'] ?? []) || ($state['rate']['minute'] ?? PHP_INT_MAX) < intdiv($now, 60)) {
                (new FileStore())->mutateJson($file, static function (array $current) use ($now): array {
                    $current['groups'] = self::retained($current, $now);
                    if (($current['rate']['minute'] ?? PHP_INT_MAX) < intdiv($now, 60)) unset($current['rate']);
                    return $current;
                });
            }
            return array_reverse(array_values($groups));
        } catch (Throwable) {
            return [];
        }
    }

    private static function retained(array $state, int $now): array
    {
        $since = gmdate('Y-m-d\TH:i:s\Z', $now - self::DAYS * 86400);
        return array_filter($state['groups'] ?? [], static fn (array $row): bool => $row['first_at'] >= $since);
    }

    private function storage(): ?string
    {
        $file = $this->config->paths()->dataPath('security/csp-reports.json');
        if (!CspMigration::privateData($this->config->paths()) || is_link($file) || is_link($file . '.lock')
            || (is_file($file) && (filesize($file) > 262144 || (@lstat($file)['nlink'] ?? 0) !== 1))) return null;
        return $file;
    }

    private function category(string $document): ?string
    {
        $base = rtrim((string)($this->config->site()['base_url'] ?? ''), '/');
        $url = explode('?', explode('#', $document, 2)[0], 2)[0];
        if (!preg_match('#^https?://#i', $base) || !str_starts_with($url . '/', $base . '/')) return null;
        $path = trim(substr($url, strlen($base)), '/');
        if (str_starts_with($path, 'admin/themes/preview/') || $path === 'admin/pages/preview') return 'preview';
        $section = explode('/', $path)[0];
        return match ($section) {
            'admin'=>'admin', 'theme-preview'=>'preview', 'api','mcp'=>'api', default=>'public',
        };
    }

    private static function origin(string $value): string
    {
        if (in_array($value, ['inline','eval','wasm-eval','self','data','blob','trusted-types-sink','trusted-types-policy'], true)) return $value;
        if (str_starts_with($value, 'data:')) return 'data';
        if (str_starts_with($value, 'blob:')) return 'blob';
        $url = parse_url($value);
        $host = strtolower($url['host'] ?? '');
        $scheme = strtolower($url['scheme'] ?? '');
        if (!in_array($scheme, ['http','https','ws','wss'], true) || isset($url['user']) || isset($url['pass'])
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z]{2,24}$/D', $host) || preg_match('/\.(?:local|internal|localhost|lan|home)$/D', $host)) return 'other';
        return $scheme . '://' . $host . (isset($url['port']) ? ':' . $url['port'] : '');
    }
}
