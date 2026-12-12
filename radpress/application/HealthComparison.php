<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

/** Retain one private reference set. Never return identifiers that have left public scope. */
final class HealthComparison
{
    public static function attach(array &$snapshot, ?array $prior): void
    {
        $summary = &$snapshot['summary'];
        $binding = ContentRevision::for([$summary['installation_id'], $summary['base_url'], $summary['rule_version']]);
        $baseline = $prior['baseline'] ?? [];
        if (($baseline['binding'] ?? null) !== $binding) $baseline = [];
        $snapshot['population'] = ['site:-' => 'site'] + $snapshot['population'];
        $summary['comparison'] = ['state' => 'unavailable', 'reason' => 'incomplete_assessment'];
        if ($summary['state'] !== 'complete' || $summary['maintenance']) {
            $snapshot['baseline'] = $baseline;
            if ($summary['maintenance']) $summary['comparison']['reason'] = 'maintenance';
            return;
        }
        $keys = array_column($snapshot['findings'], 'key');
        $snapshot['baseline'] = ['binding' => $binding, 'id' => $summary['assessment_id'], 'keys' => $keys];
        if (!$baseline) {
            $summary['comparison']['reason'] = 'no_comparable_assessment';
            return;
        }
        $previous = array_fill_keys($baseline['keys'], true);
        $counts = ['new' => 0, 'persistent' => 0, 'resolved' => 0, 'out_of_scope' => 0];
        foreach ($keys as $key) {
            $state = isset($previous[$key]) ? 'persistent' : 'new';
            ++$counts[$state];
            unset($previous[$key]);
            $snapshot['changes'][self::entity($key)][$state][] = $key;
        }
        foreach ($previous as $key => $_) {
            $entity = self::entity($key);
            if (!isset($snapshot['population'][$entity])) {
                ++$counts['out_of_scope'];
                continue;
            }
            ++$counts['resolved'];
            $snapshot['changes'][$entity]['resolved'][] = $key;
        }
        $summary['comparison'] = ['state' => 'complete', 'reason' => null,
            'baseline_assessment_id' => $baseline['id']] + $counts;
    }

    private static function entity(string $key): string
    {
        [$type, $id] = explode(':', $key, 3);
        return $type . ':' . $id;
    }
}
