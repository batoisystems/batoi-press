<?php
declare(strict_types=1);

namespace Batoi\Press\Api;

use Batoi\Press\Application\IdempotencyStore;
use Batoi\Press\Core\{FileStore, Paths, Request};
use Batoi\Press\Security\{MachineAccessException, RateLimiter};
use Batoi\Press\Update\BackupService;

/** Owner-authorized metadata and maintenance only. Archive bytes and recovery stay local. */
final class BackupApi
{
    public const ROOT = '/api/v2/backups';
    private const SCOPES = [
        'inventory' => 'backup:read',
        'create' => 'backup:create',
        'verify' => 'backup:manage',
        'protect' => 'backup:manage',
        'policy' => 'backup:manage',
        'preview' => 'backup:manage',
        'delete' => 'backup:manage',
        'cleanup' => 'backup:manage',
    ];

    private readonly BackupService $service;

    public function __construct(private readonly Paths $paths)
    {
        $this->service = new BackupService($paths);
    }

    public static function handles(string $path): bool
    {
        return $path === self::ROOT || str_starts_with($path, self::ROOT . '/');
    }

    public static function operation(string $path): string
    {
        if ($path === self::ROOT) return 'inventory';
        $action = substr($path, strlen(self::ROOT) + 1);
        return isset(self::SCOPES[$action]) && $action !== 'inventory' ? $action : 'unknown';
    }

    public static function scope(string $operation, string $method): string
    {
        if (!isset(self::SCOPES[$operation])) throw new MachineAccessException('Unknown backup operation.', 404, 'not_found');
        $expected = $operation === 'inventory' ? 'GET' : 'POST';
        if ($method !== $expected) {
            throw new MachineAccessException('Use the supported method for this operation.', 405, 'method_not_allowed', ['Allow' => $expected]);
        }
        return self::SCOPES[$operation];
    }

    public function run(Request $request, string $operation, array $access): array
    {
        if ($request->query || $request->post || ($operation === 'inventory' && $request->rawBody !== '')) self::invalid();
        if ($operation === 'inventory') return $this->inventory($access);
        if (strtolower(trim(explode(';', $request->header('Content-Type'))[0])) !== 'application/json') {
            throw new MachineAccessException('Send a JSON object.', 415, 'unsupported_media_type');
        }
        if (strlen($request->rawBody) > 32768 || (int)$request->header('Content-Length') > 32768) {
            throw new MachineAccessException('Requests are limited to 32 KiB.', 413, 'payload_too_large');
        }
        $object = json_decode($request->rawBody, false, 6);
        if (!$object instanceof \stdClass) throw new MachineAccessException('Send a JSON object.', 400, 'invalid_json');
        $input = (array)$object;
        $this->validate($operation, $input);

        if ($operation === 'preview') return $this->preview($access, $input);
        return (new IdempotencyStore($this->paths))->run(
            'token:' . $access['id'], 'backups.' . $operation, $request->header('Idempotency-Key'), $input,
            fn (): array => $this->apply($operation, $input, $access)
        );
    }

    private function inventory(array $access): array
    {
        $result = self::checked($this->service->inventory());
        $rows = [];
        foreach ($result['backups'] as $row) {
            if (!$row['managed']) continue;
            $rows[] = array_intersect_key($row, array_flip(['id', 'bytes', 'created_at', 'version', 'kind', 'status', 'protected', 'retained', 'eligible']));
        }
        return [
            'installation_id' => $access['reporting_installation_id'],
            'backups' => $rows,
            'unmanaged_count' => count($result['backups']) - count($rows),
            'policy' => array_intersect_key($result['policy'], array_flip(['enabled', 'keep', 'days'])),
        ] + array_intersect_key($result, array_flip(['bytes', 'eligible_count', 'eligible_bytes', 'free_bytes']));
    }

    private function validate(string $operation, array $input): void
    {
        $fields = match ($operation) {
            'create' => [],
            'verify' => ['id'],
            'protect' => ['id', 'protected'],
            'policy' => ['enabled', 'keep', 'days'],
            'preview' => ['action', 'ids'],
            'delete', 'cleanup' => ['ids', 'confirmation', 'confirm'],
        };
        if (count($input) !== count($fields) || array_diff($fields, array_keys($input))) self::invalid();
        if (in_array($operation, ['verify','protect'], true) && !self::validId($input['id'])) self::invalid();
        if ($operation === 'protect' && !is_bool($input['protected'])) self::invalid();
        if ($operation === 'policy' && (!is_bool($input['enabled']) || !is_int($input['keep']) || !is_int($input['days'])
            || $input['keep'] < 1 || $input['keep'] > 50 || $input['days'] < 1 || $input['days'] > 3650)) self::invalid();
        if (in_array($operation, ['preview','delete','cleanup'], true)) {
            $action = $operation === 'preview' ? $input['action'] : $operation;
            $ids = $input['ids'];
            if (!in_array($action, ['delete','cleanup'], true) || !is_array($ids) || !array_is_list($ids)
                || count($ids) > 100 || ($action === 'cleanup') !== ($ids === [])) self::invalid();
            foreach ($ids as $id) if (!self::validId($id)) self::invalid();
            if (count($ids) !== count(array_unique($ids))) self::invalid();
            if ($operation !== 'preview' && ($input['confirm'] !== true || !self::validId($input['confirmation']))) self::invalid();
        }
    }

    private function apply(string $operation, array $input, array $access): array
    {
        switch ($operation) {
            case 'create':
                if (!(new RateLimiter($this->paths, 4, 3600))->consume('backup-api:create')) {
                    throw new MachineAccessException('Remote backup creation limit reached.', 429, 'rate_limited', ['Retry-After' => '3600']);
                }
                $created = self::checked($this->service->create());
                return ['id' => $created['id'], 'skipped_links' => $created['skipped_links']];
            case 'verify':
                self::checked($this->service->verify($input['id']));
                return ['id' => $input['id'], 'status' => 'verified'];
            case 'protect':
                self::checked($this->service->protect($input['id'], $input['protected']));
                return $input;
            case 'policy':
                self::checked($this->service->setPolicy($input['enabled'], $input['keep'], $input['days']));
                return ['policy' => $input];
            case 'delete':
            case 'cleanup':
                $token = $this->consumeConfirmation($access, $operation, $input);
                $result = $this->service->execute($operation, $input['ids'], $token);
                if (!$result['ok'] && ($result['count'] ?? 0) > 0) {
                    throw new \Batoi\Press\Application\ContentMutationException(
                        'Some archives were removed. Refresh the inventory and review the remaining selection.',
                        'backup_partial', 409, ['count' => $result['count'], 'bytes' => $result['bytes']]
                    );
                }
                self::checked($result);
                return ['count' => $result['count'], 'bytes' => $result['bytes'], 'ids' => $result['ids']];
        }
        self::invalid();
    }

    /** One current preview per credential. The local service's plan token never leaves Press. */
    private function preview(array $access, array $input): array
    {
        $plan = self::checked($this->service->preview($input['action'], $input['ids']));
        $confirmation = bin2hex(random_bytes(32));
        $until = time() + 600;
        $record = [
            'digest' => hash('sha256', $confirmation), 'expires' => $until, 'token' => $plan['token'],
            'action' => $input['action'], 'ids' => $input['ids'], 'owner' => $access['principal'],
            'rotation' => $access['rotation_id'], 'installation' => $access['reporting_installation_id'],
        ];
        (new FileStore())->mutateJson($this->confirmationPath($access), static fn (): array => $record);
        return [
            'confirmation' => $confirmation, 'expires_at' => gmdate(DATE_ATOM, $until),
            'action' => $input['action'], 'count' => $plan['count'], 'bytes' => $plan['bytes'],
            'items' => array_map(static fn (array $item): array => ['id' => $item['id'], 'bytes' => $item['bytes']], $plan['items']),
        ];
    }

    private function consumeConfirmation(array $access, string $operation, array $input): string
    {
        $token = null;
        (new FileStore())->mutateJson($this->confirmationPath($access), static function (array $record) use (&$token, $access, $operation, $input): array {
            if (($record['expires'] ?? 0) <= time() || $record['owner'] !== $access['principal']
                || $record['rotation'] !== $access['rotation_id'] || $record['installation'] !== $access['reporting_installation_id']
                || $record['action'] !== $operation || $record['ids'] !== $input['ids']
                || !hash_equals($record['digest'], hash('sha256', $input['confirmation']))) {
                throw new MachineAccessException('Review this selection again before confirming.', 409, 'preview_required');
            }
            $token = $record['token'];
            return [];
        });
        return $token;
    }

    private function confirmationPath(array $access): string
    {
        $file = $this->paths->dataPath('integrations/backup-previews/' . $access['id'] . '.json');
        if (is_link($file) || is_link($file . '.lock') || is_link(dirname($file)) || is_link(dirname($file, 2))) {
            throw new MachineAccessException('Backup preview storage is unavailable.', 503, 'preview_unavailable');
        }
        return $file;
    }

    private static function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function checked(array $result): array
    {
        if (empty($result['ok'])) {
            throw new MachineAccessException('Review the installation backup inventory and retry with a new preview if required.', 409, 'backup_unavailable');
        }
        return $result;
    }

    private static function invalid(): never
    {
        throw new MachineAccessException('Check the fields for this backup operation.', 422, 'invalid_backup_request');
    }
}
