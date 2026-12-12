<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\{Config, FileStore};
use RuntimeException;
use Throwable;

final class HealthReports
{
    public const SUMMARY = '/api/v2/health';
    public const FINDINGS = '/api/v2/health/findings';
    private const MAX_SNAPSHOT_BYTES = 4194304;

    private readonly HealthIdentity $identity;
    private readonly HealthAssessment $assessment;

    public function __construct(private readonly Config $config, private readonly FileStore $files = new FileStore())
    {
        $this->identity = new HealthIdentity($config->paths());
        $this->assessment = new HealthAssessment($config);
    }

    public static function isRoute(string $path): bool
    {
        return in_array($path, [self::SUMMARY, self::FINDINGS], true);
    }

    public function refresh(): array
    {
        $path = $this->snapshotPath();
        $directory = dirname($path);
        if (is_link($directory) || is_link($path) || is_link($directory . '/refresh.lock')) throw new RuntimeException('Linked report storage is unsupported.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Health report storage is unavailable.');
        }
        $lock = @fopen($directory . '/refresh.lock', 'c+');
        if ($lock === false) throw new RuntimeException('Health report storage is unavailable.');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('A health assessment is already running.');
            $now = time();
            $config = Config::load($this->config->paths()->root());
            $assessment = new HealthAssessment($config);
            $facts = $assessment->currentFacts($this->identity->initialize());
            $inventory = $this->inventory($now);
            $result = $assessment->build($facts, $inventory, $now);
            $fingerprint = $assessment->fingerprint($facts, $inventory);
            $after = $this->inventory(time());
            $latest = new HealthAssessment(Config::load($config->paths()->root()));
            if (!hash_equals($fingerprint, $latest->fingerprint($latest->currentFacts($this->identity->current()), $after))
                || strtotime($result['summary']['expires_at']) <= time()) {
                throw new RuntimeException('Content or settings changed during assessment. Refresh again.');
            }
            $snapshot = $result + ['fingerprint' => $fingerprint, 'cursor_key' => bin2hex(random_bytes(32))];
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (strlen($encoded) > self::MAX_SNAPSHOT_BYTES) throw new RuntimeException('Health snapshot exceeded the storage limit.');
            $this->files->write($path, $encoded);
            @chmod($path, 0600);
            return $result['summary'];
        } finally {
            fclose($lock);
        }
    }

    public function summary(): array
    {
        [$facts, $snapshot, $reason] = $this->current();
        return $snapshot['summary'] ?? $facts + [
            'state' => 'unavailable', 'reason' => $reason, 'assessment_id' => null,
            'observed_at' => null, 'expires_at' => null, 'homepage' => null, 'content' => null,
            'runtime' => null, 'security' => null, 'storage' => null, 'cache' => null, 'finding_counts' => null,
        ];
    }

    public function findings(array $query): array
    {
        $filters = self::filters($query);
        $id = $query['assessment_id'] ?? null;
        $cursor = $query['cursor'] ?? null;
        $limit = $query['limit'] ?? '50';
        if (array_diff(array_keys($query), ['assessment_id', 'cursor', 'limit', 'type', 'severity', 'code', 'route']) !== []
            || !is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
            || (!is_string($limit) && !is_int($limit)) || !preg_match('/^(?:[1-9][0-9]?|100)$/D', (string)$limit)
            || ($cursor !== null && (!is_string($cursor) || !preg_match('/^([1-9][0-9]{0,4})\.([a-f0-9]{64})$/D', $cursor)))) {
            throw new ContentMutationException('Use a valid assessment ID, limit from 1 to 100 and cursor.', 'invalid_query', 400);
        }
        [, $snapshot, $reason] = $this->current();
        if ($snapshot === null || $snapshot['summary']['assessment_id'] !== $id) {
            if ($reason === 'assessment_missing' || $reason === 'snapshot_unavailable') {
                throw new ContentMutationException('Refresh Hosting Health to make an assessment available.', 'assessment_unavailable', 409);
            }
            throw new ContentMutationException('Fetch the summary again for a current assessment ID.', 'assessment_expired', 410);
        }
        $matching = array_values(array_filter($snapshot['findings'], static fn (array $finding): bool =>
            ($filters['type'] === '' || $finding['entity_type'] === $filters['type'])
            && ($filters['severity'] === '' || $finding['severity'] === $filters['severity'])
            && ($filters['code'] === '' || $finding['code'] === $filters['code'])));
        $offset = $cursor === null ? 0 : (int)strstr($cursor, '.', true);
        $sign = static fn (int $position): string => $position . '.' . hash_hmac('sha256',
            json_encode([$id, $filters, $position], JSON_THROW_ON_ERROR), $snapshot['cursor_key']);
        if ($cursor !== null && ($offset >= count($matching) || !hash_equals($sign($offset), $cursor))) {
            throw new ContentMutationException('The cursor does not belong to this assessment and filters.', 'invalid_cursor', 400);
        }
        $items = array_slice($matching, $offset, (int)$limit);
        $next = $offset + count($items);
        $end = $next >= count($matching);
        return ['assessment_id' => $id, 'total' => count($matching), 'items' => $items,
            'next_cursor' => $end ? null : $sign($next), 'end' => $end];
    }

    public function forRecord(string $type, string $id, string $slug): array
    {
        [, $snapshot] = $this->current();
        if ($snapshot === null) return [];
        if ($id === '') $id = 'legacy_' . hash('sha256', $slug);
        return array_values(array_filter($snapshot['findings'], static fn (array $finding): bool =>
            $finding['entity_type'] === $type && $finding['entity_id'] === $id));
    }

    public static function filters(array $query): array
    {
        $result = [];
        foreach (['type' => ['site', 'page', 'post'], 'severity' => ['error', 'warning', 'info'], 'code' => HealthRules::reportCodes()] as $key => $allowed) {
            $value = $query[$key] ?? '';
            if (!is_string($value) || ($value !== '' && !in_array($value, $allowed, true))) {
                throw new ContentMutationException('Use a supported type, severity or issue code.', 'invalid_filter', 400);
            }
            $result[$key] = $value;
        }
        return $result;
    }

    private function current(): array
    {
        $facts = $this->assessment->currentFacts($this->identity->current());
        $path = $this->snapshotPath();
        $now = time();
        if (is_link($path) || is_link(dirname($path))) return [$facts, null, 'snapshot_unavailable'];
        if (!is_file($path)) return [$facts, null, 'assessment_missing'];
        try {
            $raw = @file_get_contents($path, false, null, 0, self::MAX_SNAPSHOT_BYTES + 1);
            $snapshot = is_string($raw) && strlen($raw) <= self::MAX_SNAPSHOT_BYTES
                ? json_decode($raw, true, 64, JSON_THROW_ON_ERROR) : null;
            if (!is_array($snapshot['summary'] ?? null) || !is_array($snapshot['findings'] ?? null)
                || !is_string($snapshot['cursor_key'] ?? null) || !is_string($snapshot['fingerprint'] ?? null)) {
                return [$facts, null, 'snapshot_unavailable'];
            }
            if (strtotime((string)($snapshot['summary']['expires_at'] ?? '')) <= $now) return [$facts, null, 'assessment_stale'];
            $inventory = $this->inventory($now);
            if (!hash_equals($snapshot['fingerprint'], $this->assessment->fingerprint($facts, $inventory))) {
                return [$facts, null, 'assessment_changed'];
            }
            if (strtotime($snapshot['summary']['expires_at']) <= time()) return [$facts, null, 'assessment_stale'];
            if (isset($snapshot['summary']['content']['by_code'])) {
                $snapshot['summary']['content']['by_code'] = (object)$snapshot['summary']['content']['by_code'];
            }
            if (isset($snapshot['summary']['content']['structure']['json_ld_types'])) {
                $snapshot['summary']['content']['structure']['json_ld_types'] = (object)$snapshot['summary']['content']['structure']['json_ld_types'];
            }
            return [$facts, $snapshot, null];
        } catch (Throwable) {
            return [$facts, null, 'snapshot_unavailable'];
        }
    }

    private function inventory(int $now): array
    {
        try {
            return HealthInventory::read($this->config->paths(), $now);
        } catch (RuntimeException) {
            // An incomplete inventory cannot safely supply a denominator or any record identifiers.
            return ['fingerprint' => 'unavailable'];
        }
    }

    private function snapshotPath(): string
    {
        return $this->config->paths()->dataPath('integrations/studio-health/latest.json');
    }
}
