<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\{Paths, FileStore};
use RuntimeException;
use Throwable;
use ZipArchive;

/** Private snapshot inputs only. Never walk logs, archives or the queue on API reads. */
final class HealthOperations
{
    private const FORM = ['accepted'=>0, 'sent'=>0, 'failed'=>0];
    private const SECURITY = ['failed_signins'=>0, 'lockouts'=>0, 'updates_completed'=>0, 'updates_failed'=>0];

    public static function collect(Paths $paths, int $now): array
    {
        $result = [];
        foreach (['security','backups','forms'] as $section) {
            try {
                $result[$section] = self::$section($paths, $now) + ['observed_at' => HealthAssessment::utc($now)];
            } catch (Throwable) {
                $result[$section] = HealthEvidence::unavailable('evidence_unavailable');
            }
        }
        return $result;
    }

    private static function window(int $now, ?int $since, array $events, array $zero): array
    {
        $end = $now - $now % 86400;
        $start = $end - 31 * 86400;
        $first = $since === null ? $end : max($start, min($end, (int)ceil($since / 86400) * 86400));
        $days = [];
        for ($time = $first; $time < $end; $time += 86400) {
            $date = gmdate('Y-m-d', $time);
            $row = $zero;
            foreach ($zero as $name => $_) {
                $count = $events[$date][$name] ?? 0;
                if (!is_int($count) || $count < 0) throw new RuntimeException();
                $row[$name] = $count;
            }
            $days[] = ['date' => $date] + $row;
        }
        return ['window_start' => HealthAssessment::utc($start), 'window_end' => HealthAssessment::utc($end),
            'covered_from' => $days ? HealthAssessment::utc($first) : null, 'daily' => $days ?: null];
    }

    private static function security(Paths $paths, int $now): array
    {
        $file = $paths->dataPath('log/audit.jsonl');
        if (is_link(dirname($file)) || is_link($file) || !is_file($file)) return HealthEvidence::unavailable('no_audit_history');
        $size = filesize($file);
        $offset = max(0, $size - 1048576);
        $raw = @file_get_contents($file, false, null, $offset, 1048576);
        if (!$raw || strlen($raw) !== $size - $offset) return HealthEvidence::unavailable('no_audit_history');
        $since = null;
        $events = [];
        $truncated = $offset > 0;
        // Bound allocation even if the retained tail contains only line breaks.
        $cursor = 0;
        $length = strlen($raw);
        while ($cursor < $length) {
            $end = strpos($raw, "\n", $cursor);
            if ($end === false) {
                $since = null;
                $events = [];
                $truncated = true;
                break;
            }
            $line = substr($raw, $cursor, $end - $cursor);
            $firstFragment = $offset && !$cursor;
            $cursor = $end + 1;
            if ($firstFragment || trim($line) === '') continue;
            $entry = json_decode($line, true, 16);
            if (!is_string($entry['time'] ?? null) || !is_string($entry['action'] ?? null)
                || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $entry['time'])
                || !($at = strtotime($entry['time'])) || $at > $now) {
                $since = null;
                $events = [];
                $truncated = true;
                continue;
            }
            $since ??= $at;
            if ($at < $now - 32 * 86400) continue;
            $event = match ($entry['action']) {
                'auth.login_failed','auth.mfa_failed' => match ($entry['target'] ?? '') {
                    'rate_limit' => 'lockouts', 'credentials','code' => 'failed_signins', default => null,
                },
                'update.applied' => 'updates_completed', 'update.apply_failed' => 'updates_failed',
                default => null,
            };
            $date = gmdate('Y-m-d', $at);
            if ($event) $events[$date][$event] = ($events[$date][$event] ?? 0) + 1;
        }
        if ($since === null && !$truncated) return HealthEvidence::unavailable('no_audit_history');
        $window = self::window($now, $since, $events, self::SECURITY);
        // A retained file has no continuity guarantee, even if it spans the entire window.
        return ['source' => 'retained_audit', 'state' => $window['daily'] ? 'partial' : 'unavailable',
            'reason' => $truncated ? 'audit_truncated' : ($window['daily'] ? 'retained_events_only' : 'short_history')] + $window;
    }

    /** Called only at committed transitions. Never store a form identifier or visitor data. */
    public static function countForm(Paths $paths, string ...$events): void
    {
        try {
            self::counters($paths, time(), $events);
        } catch (Throwable) {
            // Telemetry must not change the outcome of a submission.
        }
    }

    private static function counters(Paths $paths, int $now, array $events): array
    {
        $file = $paths->dataPath('integrations/studio-health/form-counts.json');
        if (is_link(dirname($file)) || is_link($file) || is_link($file . '.lock')
            || (is_file($file) && filesize($file) > 16384)) throw new RuntimeException();
        $identity = (new HealthIdentity($paths))->current();
        return (new FileStore())->mutateJson($file, static function (array $state) use ($events, $identity, $now): array {
            if (!$state || ($identity && isset($state['installation']) && $state['installation'] !== $identity)) {
                $state = ['since' => $now, 'days' => []];
            }
            if (!is_int($state['since'] ?? null) || $state['since'] < 1 || $state['since'] > $now
                || !is_array($state['days'] ?? null)) throw new RuntimeException();
            $state['installation'] = $identity;
            $day = gmdate('Y-m-d', $now);
            foreach ($state['days'] as $key => $_) {
                if ($key < gmdate('Y-m-d', $now - 31 * 86400)) unset($state['days'][$key]);
            }
            foreach ($events as $event) {
                if (!isset(self::FORM[$event])) throw new RuntimeException();
                $state['days'][$day][$event] = ($state['days'][$day][$event] ?? 0) + 1;
            }
            return $state;
        });
    }

    private static function forms(Paths $paths, int $now): array
    {
        $data = self::counters($paths, $now, []);
        $window = self::window($now, $data['since'], $data['days'], self::FORM);
        $queue = null;
        $file = $paths->dataPath('forms/deliveries.json');
        if (!is_link(dirname($file)) && !is_link($file) && !file_exists($file)) {
            $queue = ['pending' => 0, 'failed' => 0];
        } elseif (is_file($file) && !is_link(dirname($file)) && !is_link($file) && filesize($file) <= 2097152) {
            $raw = @file_get_contents($file, false, null, 0, 2097153);
            $doc = $raw && strlen($raw) <= 2097152 ? json_decode($raw, true, 32) : null;
            if (is_array($doc) && is_array($doc['jobs'] ?? []) && count($doc['jobs'] ?? []) <= 1000) {
                $queue = ['pending' => 0, 'failed' => 0];
                foreach ($doc['jobs'] ?? [] as $job) {
                    if (!is_int($job['expires_at'] ?? null) || !in_array($job['status'] ?? '', ['pending','processing','failed','sent'], true)) {
                        $queue = null;
                        break;
                    }
                    if ($job['expires_at'] <= $now || $job['status'] === 'sent') continue;
                    ++$queue[$job['status'] === 'failed' ? 'failed' : 'pending'];
                }
            }
        }
        $reason = $queue === null ? 'queue_unavailable' : (count($window['daily'] ?? []) < 31 ? 'short_history' : null);
        return ['state' => $reason ? 'partial' : 'complete', 'reason' => $reason, 'source' => 'form_counters_and_queue',
            'queue' => $queue, 'recording_since' => HealthAssessment::utc($data['since'])] + $window;
    }

    private static function backups(Paths $paths, int $now): array
    {
        $directory = $paths->dataPath('backups');
        $report = ['source' => 'update_archive', 'state' => 'partial', 'reason' => 'no_local_archive',
            'scope' => 'installation_update', 'latest_success_at' => null, 'archive_check' => 'unverified',
            'provider_backup' => null, 'restore_test' => null, 'archives_seen' => 0];
        if (is_link($directory)) throw new RuntimeException();
        if (!file_exists($directory)) return $report;
        $seen = 0;
        $latest = null;
        foreach (new \FilesystemIterator($directory) as $file) {
            if (++$seen > 512) return ['reason' => 'archive_budget', 'archives_seen' => null] + $report;
            if ($file->isLink() || !$file->isFile() || !preg_match('/^batoi-press-backup-\d{8}-\d{6}(?:-[a-f0-9]{6})?\.zip$/D', $file->getFilename())) continue;
            ++$report['archives_seen'];
            if (!$latest || $file->getMTime() > $latest->getMTime()) $latest = $file;
        }
        if (!$latest) return $report;
        $report['reason'] = 'archive_unverified';
        if (!class_exists(ZipArchive::class) || $latest->getSize() > 67108864) return $report;
        $zip = new ZipArchive();
        if (@$zip->open($latest->getPathname(), ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) return $report;
        try {
            $stat = $zip->statName('backup-manifest.json');
            if (!$stat || $stat['size'] > 16384 || $zip->numFiles < 2) return $report;
            $meta = json_decode((string)$zip->getFromName('backup-manifest.json', 16384), true, 8);
            if (($meta['type'] ?? '') !== 'batoi-press-update-backup' || empty($meta['paths']) || !is_array($meta['paths'])
                || !array_is_list($meta['paths']) || array_filter($meta['paths'], 'is_string') !== $meta['paths']
                || !is_string($meta['created_at'] ?? null)
                || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $meta['created_at'])
                || !($at = strtotime($meta['created_at'])) || $at > $now) return $report;
            return ['reason' => 'restore_unverified', 'latest_success_at' => HealthAssessment::utc($at),
                'archive_check' => 'structure_and_manifest'] + $report;
        } finally {
            $zip->close();
        }
    }
}
