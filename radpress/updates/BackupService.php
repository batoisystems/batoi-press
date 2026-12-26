<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

use Batoi\Press\Core\{AuditLog, Cache, FileBody, FileStore, MaintenanceMode, Paths};
use RuntimeException;

/** Local rollback archives only. No caller supplies a filesystem path. */
final class BackupService
{
    private const DEFAULT_POLICY = ['enabled'=>false, 'keep'=>2, 'days'=>30];
    private readonly BackupArchive $archive;
    private readonly string $directory;
    private readonly string $metadata;

    public function __construct(private readonly Paths $paths)
    {
        $this->archive = new BackupArchive($paths);
        $this->directory = $paths->dataPath('backups');
        $this->metadata = $this->directory . '/management.json';
    }

    public function inventory(): array
    {
        try {
            $state = $this->state();
            $rows = $this->rows($state);
            $eligible = array_filter($rows, static fn (array $r): bool => $r['eligible']);
            $temporary = (new UpdateStorage($this->paths))->candidates();
            $free = function_exists('disk_free_space') ? @disk_free_space($this->paths->dataPath()) : false;
            return [
                'ok'=>true, 'backups'=>array_values($rows), 'policy'=>$state['policy'],
                'bytes'=>array_sum(array_column($rows, 'bytes')),
                'free_bytes'=>$free === false ? null : (int)$free,
                'eligible_count'=>count($eligible), 'eligible_bytes'=>array_sum(array_column($eligible, 'bytes')),
                'temporary_count'=>count($temporary), 'temporary_bytes'=>array_sum(array_column($temporary, 'bytes')),
            ];
        } catch (\Throwable) {
            return self::error('Cannot read backup storage or retention settings. Check the private backup directory.');
        }
    }

    public function create(): array
    {
        return $this->locked(function (array $state): array {
            $result = (new BackupManager($this->paths))->create();
            if (!$result['ok']) return $result;
            $id = $this->identity($result['path']);
            $state['checks'][basename($result['path'])] = [$id, 'verified'];
            $this->save($state);
            return ['ok'=>true, 'id'=>$id, 'skipped_links'=>$result['skipped_links']];
        });
    }

    public function setPolicy(bool $enabled, int $keep, int $days): array
    {
        $policy = compact('enabled', 'keep', 'days');
        if (!$this->validPolicy($policy)) return self::error('Choose a valid retention count and number of days.');
        return $this->locked(function (array $state) use ($policy): array {
            $state['policy'] = $policy;
            $this->save($state);
            return ['ok'=>true, 'policy'=>$policy];
        });
    }

    public function protect(string $id, bool $on): array
    {
        return $this->locked(function (array $state) use ($id, $on): array {
            $row = $this->rows($state)[$id] ?? null;
            if (empty($row['managed'])) return self::error('Choose a recognized backup from the current list.');
            if ($on) $state['protected'][$row['name']] = true;
            else unset($state['protected'][$row['name']]);
            $this->save($state);
            return ['ok'=>true, 'id'=>$id, 'protected'=>$on];
        });
    }

    public function verify(string $id): array
    {
        return $this->locked(fn (array $state): array => $this->check($state, $id, false));
    }

    public function download(string $id): array
    {
        return $this->locked(fn (array $state): array => $this->check($state, $id, true));
    }

    private function check(array $state, string $id, bool $download): array
    {
        $row = $this->rows($state)[$id] ?? null;
        if (empty($row['managed'])) return self::error('Choose a recognized backup from the current list.');
        $name = $row['name'];
        $path = $this->directory . '/' . $name;
        $result = $this->archive->inspect($path, true);
        $state['checks'][$name] = [$id, $result['ok'] ? 'verified' : 'invalid'];
        $this->save($state);
        if (!$result['ok']) return self::error('This ZIP did not pass verification. Keep another recovery copy.');
        if (!$download) return ['ok'=>true, 'id'=>$id, 'status'=>'verified'];
        $handle = @fopen($path, 'rb');
        if (!$handle || $id !== $this->identity($path, fstat($handle))) {
            if (is_resource($handle)) fclose($handle);
            return self::error('The backup changed. Refresh the list.');
        }
        return ['ok'=>true, 'name'=>$name, 'bytes'=>$row['bytes'], 'file'=>new FileBody($handle, 0, $row['bytes'])];
    }

    public function preview(string $action, array $ids = []): array
    {
        return $this->locked(fn (array $state): array => $this->plan($state, $action, $ids));
    }

    public function execute(string $action, array $ids, string $token): array
    {
        return $this->locked(function (array $state) use ($action, $ids, $token): array {
            $plan = $this->plan($state, $action, $ids);
            if (!$plan['ok'] || !hash_equals($plan['token'], $token)) {
                return self::error('The backup selection or settings changed. Review the operation again.');
            }
            if ($action === 'restore') return $this->restore($plan['items'][0], $state);
            if ($action === 'temporary') return (new UpdateStorage($this->paths))->remove($plan['items']);
            return $this->remove($state, $plan['items']);
        });
    }

    /** Called only after successful installation while the updater holds its exclusive lock. */
    public function afterUpgrade(string $path, ?string $stage): void
    {
        $audit = new AuditLog($this->paths, new FileStore());
        if ($stage !== null && (new UpdateStorage($this->paths))->discardApplied($stage)) {
            $audit->record('system', 'backup.stage_removed', basename($stage), '');
        }
        $state = $this->state();
        $state['checks'][basename($path)] = [$this->identity($path), 'verified'];
        $this->save($state);
        if (!$state['policy']['enabled']) return;
        $plan = $this->plan($state, 'cleanup', []);
        if (isset($plan['count']) && !$plan['count']) return;
        $result = $plan;
        if ($plan['ok'] && !in_array(basename($path), array_column($plan['items'], 'name'), true)) {
            $result = $this->remove($state, $plan['items']);
        }
        $audit->record('system', 'backup.retention', 'backups', '', $result['ok'] ? 'success' : 'failed', [
            'count'=>$result['count'] ?? 0, 'bytes'=>$result['bytes'] ?? 0,
            'ids'=>array_column($plan['items'] ?? [], 'id'),
        ]);
    }

    private function plan(array $state, string $action, array $ids): array
    {
        if (!array_is_list($ids) || count($ids) > 100 || array_filter($ids, static fn ($id) => !is_string($id))
            || count($ids) !== count(array_unique($ids)) || !match ($action) {
                'delete' => (bool)$ids, 'restore' => count($ids) === 1,
                'cleanup', 'temporary' => !$ids, default => false,
            }) return self::error('Invalid backup selection.');

        $digests = [];
        if ($action === 'temporary') {
            $items = (new UpdateStorage($this->paths))->candidates(true);
        } else {
            $rows = $this->rows($state);
            $items = [];
            foreach ($rows as $row) {
                if ($action === 'cleanup' ? !$row['eligible'] : !in_array($row['id'], $ids, true)) continue;
                if (!$row['managed'] || ($action !== 'restore' && $row['protected'])) {
                    return self::error('Only recognized, unprotected backups can be deleted.');
                }
                $path = $this->directory . '/' . $row['name'];
                if ($action === 'restore' && !$this->archive->inspect($path, true)['ok']) {
                    return self::error('The selected archive failed verification.');
                }
                $digest = hash_file('sha256', $path);
                if (!$digest) return self::error('Cannot read the selected backup.');
                $digests[] = $digest;
                $items[] = $row;
            }
            if ($ids && count($items) !== count($ids)) return self::error('Backup not found. Refresh the list.');
            if ($items && $action !== 'restore') {
                $remaining = array_diff_key($rows, array_flip(array_column($items, 'id')));
                $needed = $action === 'cleanup' ? $state['policy']['keep'] : 1;
                foreach ($remaining as $left) {
                    if (!$left['managed'] || ($action === 'cleanup' && $left['kind'] !== 'pre_update')) continue;
                    if ($this->archive->inspect($this->directory . '/' . $left['name'], true)['ok'] && --$needed === 0) break;
                }
                if ($needed > 0) return self::error('Keep at least one usable backup and the required recent rollback copies.');
            }
        }
        if (!$items) return self::error('No eligible files to remove.') + ['count'=>0];
        $token = hash('sha256', json_encode([$action, $items, $digests, $state['policy']], JSON_THROW_ON_ERROR));
        return ['ok'=>true, 'items'=>$items, 'token'=>$token, 'count'=>count($items), 'bytes'=>array_sum(array_column($items, 'bytes'))];
    }

    private function remove(array $state, array $items): array
    {
        $total = $count = 0;
        foreach ($items as $item) {
            $path = $this->directory . '/' . $item['name'];
            clearstatcache(true, $path);
            if ($item['id'] !== $this->identity($path) || !@unlink($path)) {
                return self::error("Removed $count backups before a file changed or became unavailable. Refresh the list.")
                    + ['count'=>$count, 'bytes'=>$total];
            }
            unset($state['checks'][$item['name']]);
            $total += $item['bytes'];
            ++$count;
        }
        $this->save($state);
        return ['ok'=>true, 'count'=>$count, 'bytes'=>$total, 'ids'=>array_column($items, 'id')];
    }

    private function restore(array $row, array $state): array
    {
        $maintenance = new MaintenanceMode($this->paths);
        $safety = (new BackupManager($this->paths))->create('pre_restore');
        if (!$safety['ok']) return self::error('Cannot create the safety backup. No files were restored.');
        $state['checks'][basename($safety['path'])] = [$this->identity($safety['path']), 'verified'];
        $this->save($state);
        $target = $this->directory . '/' . $row['name'];
        $recovery = new RollbackManager($this->paths);
        $cache = new Cache($this->paths);
        $check = new UpdateHealthCheck($this->paths);
        $baseline = $check->run([])['errors'];
        $maintenance->enable('Restoring a Press backup');
        if (!$maintenance->active()) return self::error('Could not start maintenance. Restore cancelled.');
        try {
            $result = $recovery->restore($target);
            if (!$result['ok']) return self::error('Restore failed. The pre-restore backup is available for recovery.');
            $cache->clear();
            if (array_diff($check->run([])['errors'], $baseline)) {
                $reverted = $recovery->restore($safety['path']);
                return self::error($reverted['ok'] ? 'Site checks failed. The safety backup was restored.'
                    : 'Site checks and recovery failed. Use the pre-restore backup before continuing.');
            }
            return ['ok'=>true, 'count'=>1, 'bytes'=>$row['bytes']];
        } finally {
            $maintenance->disable();
        }
    }

    private function rows(array $state): array
    {
        $rows = [];
        if (!is_dir($this->directory)) return $rows;
        foreach (new \FilesystemIterator($this->directory) as $file) {
            $name = $file->getFilename();
            if (!str_ends_with(strtolower($name), '.zip') || $file->isLink() || !$file->isFile()) continue;
            $path = $file->getPathname();
            $id = $this->identity($path);
            $info = $this->archive->inspect($path);
            $check = $state['checks'][$name] ?? [];
            $rows[$id] = [
                'id'=>$id, 'name'=>$name, 'bytes'=>$file->getSize(), 'created_at'=>$info['created_at'],
                'skipped_links'=>$info['skipped_links'],
                'kind'=>$info['kind'], 'version'=>$info['version'], 'managed'=>$info['ok'],
                'status'=>!$info['ok'] ? 'invalid' : (($check[0] ?? '') === $id ? $check[1] : 'unchecked'),
                'protected'=>isset($state['protected'][$name]), 'retained'=>false, 'eligible'=>false,
            ];
        }
        uasort($rows, static fn (array $a, array $b) => (strtotime($b['created_at']) <=> strtotime($a['created_at'])) ?: strcmp($b['name'], $a['name']));
        $cutoff = time() - $state['policy']['days'] * 86400;
        $recent = 0;
        foreach ($rows as &$row) {
            if ($row['kind'] !== 'pre_update' || $row['status'] === 'invalid') continue;
            $row['retained'] = ++$recent <= $state['policy']['keep'];
            $row['eligible'] = !$row['retained'] && !$row['protected'] && strtotime($row['created_at']) < $cutoff;
        }
        return $rows;
    }

    private function identity(string $path, ?array $stat = null): string
    {
        $stat ??= lstat($path);
        return hash('sha256', json_encode([basename($path), $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']], JSON_THROW_ON_ERROR));
    }

    private function validPolicy(array $policy): bool
    {
        return is_bool($policy['enabled'] ?? null) && is_int($policy['keep'] ?? null) && $policy['keep'] >= 1 && $policy['keep'] <= 50
            && is_int($policy['days'] ?? null) && $policy['days'] >= 1 && $policy['days'] <= 3650;
    }

    private function state(): array
    {
        clearstatcache();
        $this->archive->checkPath($this->metadata);
        if (!file_exists($this->metadata)) return ['policy'=>self::DEFAULT_POLICY, 'protected'=>[], 'checks'=>[]];
        if (!is_file($this->metadata) || lstat($this->metadata)['nlink'] !== 1) throw new RuntimeException();
        $state = (new FileStore())->readJson($this->metadata);
        if (!is_array($state['policy'] ?? null) || !$this->validPolicy($state['policy'])
            || !is_array($state['protected'] ?? null) || !is_array($state['checks'] ?? null)) throw new RuntimeException();
        foreach ($state['protected'] as $flag) if ($flag !== true) throw new RuntimeException();
        foreach ($state['checks'] as $check) {
            if (!is_array($check) || !is_string($check[0] ?? null) || !in_array($check[1] ?? '', ['verified','invalid'], true)) throw new RuntimeException();
        }
        return $state;
    }

    private function save(array $state): void
    {
        $mask = umask(0077);
        try {
            (new FileStore())->writeJson($this->metadata, $state);
        } finally {
            umask($mask);
        }
    }

    private function locked(callable $operation): array
    {
        try {
            return (new UpdateRunner($this->paths))->withUpdateLock(function () use ($operation): array {
                if (is_link($this->paths->dataPath('maintenance.json')) || (new MaintenanceMode($this->paths))->active()) return self::error('Maintenance is in progress. Please try again later.');
                return $operation($this->state());
            });
        } catch (\Throwable) {
            return self::error('Backup operation could not complete. Check private storage and refresh the list.');
        }
    }

    private static function error(string $message): array
    {
        return ['ok'=>false, 'error'=>$message];
    }
}
