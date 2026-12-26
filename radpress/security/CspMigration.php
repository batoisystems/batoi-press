<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Core\{Config, FileStore, Paths, ThemeManager};
use RuntimeException;
use Throwable;

/** Observe hosting policy without editing the server or making outbound requests. */
final class CspMigration
{
    private const SETTINGS = ['csp_mode'=>'enforce', 'csp_managed'=>true];

    public function __construct(private readonly Config $config) {}

    /** Check the nearest existing parent when a clean installation has no data directory yet. */
    public static function privateData(Paths $paths): bool
    {
        $data = $paths->dataPath();
        if (is_link($data) || is_link($paths->dataPath('security')) || preg_match('~(?:^|/)\.\.(?:/|$)~', $data)) return false;
        $public = realpath($paths->publicPath());
        if ($public === false) return true;
        while (!file_exists($data) && $data !== dirname($data)) $data = dirname($data);
        $resolved = realpath($data);
        return $resolved !== false && !str_starts_with($resolved . '/', $public . '/');
    }

    /** Pass raw HTTP response header lines, or null if there was no external observation. */
    public function assess(?array $observedHeaders = null): array
    {
        $headers = (array)($this->config->security()['headers'] ?? []);
        $mode = array_key_exists('csp_mode', $headers)
            ? strtolower(is_string($headers['csp_mode']) ? $headers['csp_mode'] : '') : 'implicit-report-only';
        if (array_key_exists('csp_mode', $headers) && !in_array($mode, ['report-only','enforce','off'], true)) $mode = 'unknown';
        $custom = array_key_exists('content_security_policy', $headers);
        $conflicts = [];
        $rules = false;
        $file = $this->config->paths()->publicPath('.htaccess');
        if (is_link($file) || (is_file($file) && (!is_readable($file) || filesize($file) > 262144))) {
            $conflicts[] = 'Ask the hosting administrator to check header rules. The local file could not be inspected safely.';
        } elseif (is_file($file)) {
            $text = @file_get_contents($file, false, null, 0, 262145);
            if ($text === false) $conflicts[] = 'Local hosting rules are unreadable.';
            elseif (preg_match('/^\h*Header\h+[^\r\n]*\bContent-Security-Policy\b/im', $text)) {
                $rules = true;
                $conflicts[] = 'Apache has CSP adjustments. Compare live headers with the native policy before retiring any rule.';
            }
        }
        $observed = 'unknown';
        if ($observedHeaders !== null) {
            $counts = [0,0];
            foreach ($observedHeaders as $line) {
                if (!is_string($line)) continue;
                if (preg_match('~^HTTP/\S+\s+[0-9]{3}~i', $line)) $counts = [0,0]; // Only the final response.
                if (preg_match('/^Content-Security-Policy(-Report-Only)?:\h*(\S.*)$/iD', rtrim($line), $m)) {
                    $counts[(int)($m[1] !== '')] += 1 + substr_count($m[2], ',');
                }
            }
            $observed = $counts[0] ? ($counts[1] ? 'both' : 'enforce') : ($counts[1] ? 'report-only' : 'missing');
            if (array_sum($counts) > 1) $conflicts[] = 'Multiple policies were observed. Check for intersecting policies at the host or CDN.';
            $expected = match (SecurityHeaders::configured($this->config)['configured_csp_mode']) {
                'enforce'=>'enforce', 'off'=>'missing', default=>'report-only',
            };
            if ($observed !== $expected) $conflicts[] = 'The observed policy mode differs from the local configuration.';
        }
        $managed = !$custom && $mode === 'enforce' && ($headers['csp_managed'] ?? true) === true;
        $ready = !$custom && $mode !== 'unknown' && !$conflicts;
        $rollback = $this->previous($headers) !== null;
        $recommendation = match (true) {
            $custom => 'Keep the custom policy. Ask the security owner to compare it with the generated policy.',
            $mode === 'unknown' => 'Review the existing mode with the site owner.',
            (bool)$conflicts => 'Check server and CDN headers and test the native policy on an isolated copy.',
            $managed => 'Verify the public response and review reported violations after changes.',
            default => 'Validate theme permissions, then enable enforcement with an owner-approved migration.',
        };
        return compact('mode','custom','managed','observed','conflicts','rollback','ready','recommendation')
            + ['apache_rules'=>$rules];
    }

    public function run(string $action, bool $dryRun = false): array
    {
        try {
            if (!in_array($action, ['assess','validate','rebuild','migrate','restore'], true)) return self::error('Unknown operation.');
            if (!$dryRun && $action !== 'assess' && !self::privateData($this->config->paths())) {
                return self::error('Private security storage is required.');
            }
            if (!$dryRun && $action !== 'assess') {
                return (new ThemeManager($this->config->paths()))->change(fn () => $this->execute($action, false));
            }
            return $this->execute($action, $dryRun);
        } catch (Throwable) {
            return self::error('CSP maintenance failed. Review storage permissions and policy state in Press Admin.');
        }
    }

    private function execute(string $action, bool $dryRun): array
    {
        $assessment = $this->assess();
        if (!$dryRun && $action !== 'assess' && is_file($this->config->paths()->dataPath('integrations/theme-delivery/pending.json'))) {
            return self::error('Finish the pending theme operation before changing policy.');
        }
        $manager = new CspManager($this->config->paths());
        if ($action === 'restore') {
            if (!$assessment['rollback']) return self::error('No applicable migration backup was found.');
            if ($dryRun) return ['ok'=>true,'changed'=>false];
            $result = $this->write(true);
            if ($result['changed']) $manager->invalidate();
            return $result;
        }
        if ($action === 'migrate' && ($assessment['custom'] || $assessment['mode'] === 'unknown')) {
            return self::error('A custom or unrecognised policy requires a separate review.');
        }
        $policy = match (true) {
            $dryRun || $action === 'assess' => $manager->summary(true),
            $action === 'rebuild' => $manager->rebuild(),
            default => $manager->validate(),
        };
        $status = self::status($policy);
        if ($action === 'assess') return ['ok'=>true,'changed'=>false] + $status;
        if (!$status['compatible']) return self::error('Review theme permissions and compatibility before enforcing CSP.') + $status;
        if (!$dryRun && $action === 'migrate') {
            $result = $this->write(false);
            if (!$result['changed']) return $result + $status;
            // Reconcile the revision with the installed mode before declaring the migration complete.
            try {
                $installed = self::status($manager->validate());
                if ($installed['compatible']) return $result + $installed;
            } catch (Throwable) {
                // The original pair of keys is still recoverable from the pre-change snapshot.
            }
            try {
                $rollback = (new self(Config::inspect($this->config->paths()->root())))->write(true);
                $manager->invalidate();
                if ($rollback['ok']) return self::error('The installed policy failed validation. The previous settings were restored.');
            } catch (Throwable) {
                // Do not claim restoration if storage changed between validation and rollback.
            }
            return ['ok'=>false,'changed'=>true,'error'=>'Check the current mode and recover from the migration backup.'];
        }
        return ['ok'=>true,'changed'=>!$dryRun && $action === 'rebuild'] + $status;
    }

    /** Allowlist only. Never return dependency URLs, private paths, raw reports or scripts. */
    public static function status(array $policy): array
    {
        $revision = $policy['revision'] ?? '';
        $safe = is_string($revision) && preg_match('/^[a-f0-9]{16}$/D', $revision);
        return [
            'revision'=>$safe ? $revision : null,
            'compatible'=>$safe && ($policy['ok'] ?? false) === true && empty($policy['blocked']) && empty($policy['errors']),
            'pending_count'=>(int)($policy['pending_count'] ?? 0),
            'approved_count'=>(int)($policy['approved_count'] ?? 0),
            'blocked_count'=>count($policy['blocked'] ?? []),
            'review_count'=>count($policy['review'] ?? []),
        ];
    }

    private static function error(string $message): array
    {
        return ['ok'=>false,'changed'=>false,'error'=>$message];
    }

    private function previous(array $headers): ?array
    {
        $snapshot = $this->config->paths()->dataPath('security/csp-before-migration.json');
        if (!self::privateData($this->config->paths()) || is_link($snapshot) || is_link(dirname($snapshot)) || !is_file($snapshot) || filesize($snapshot) > 4096
            || ($headers['csp_mode'] ?? null) !== 'enforce' || ($headers['csp_managed'] ?? null) !== true
            || array_key_exists('content_security_policy', $headers)) return null;
        try {
            $data = (new FileStore())->readJson($snapshot);
            $old = $data['before'] ?? null;
            if (!is_array($old) || !is_bool($data['had_headers'] ?? null) || array_diff_key($old, self::SETTINGS)
                || !in_array(strtolower($old['csp_mode'] ?? 'report-only'), ['off','enforce','report-only'], true)
                || !is_bool($old['csp_managed'] ?? false)) return null;
            return $data;
        } catch (Throwable) {
            return null;
        }
    }

    private function write(bool $restore): array
    {
        $paths = $this->config->paths();
        $file = $paths->configPath('security.json');
        $snapshot = $paths->dataPath('security/csp-before-migration.json');
        $files = new FileStore();
        if (!self::privateData($paths) || is_link($file) || is_link(dirname($file)) || is_link($file . '.lock') || is_link(dirname($snapshot))
            || is_link($snapshot) || (is_file($file) && (@lstat($file)['nlink'] ?? 0) !== 1)) {
            return self::error('Linked or shared policy storage is unsupported.');
        }
        if (!$restore && ($this->config->security()['headers']['csp_mode'] ?? null) === 'enforce'
            && ($this->config->security()['headers']['csp_managed'] ?? null) === true) return ['ok'=>true,'changed'=>false];
        $changed = false;
        $files->mutateJson($file, function (array $state) use ($files, $snapshot, $restore, &$changed): array {
            if ($state !== $this->config->security()) throw new RuntimeException('Security settings changed.');
            $headers = $state['headers'] ?? [];
            if (!is_array($headers) || array_key_exists('content_security_policy', $headers)) throw new RuntimeException('Custom policy.');
            $current = array_intersect_key($headers, self::SETTINGS);
            if ($restore) {
                $backup = $this->previous($headers);
                if ($backup === null) throw new RuntimeException('Migration backup unavailable.');
                $headers = array_diff_key($headers, self::SETTINGS) + $backup['before'];
                if (!$headers && !$backup['had_headers']) unset($state['headers']);
                else $state['headers'] = $headers;
            } else {
                if (array_key_exists('csp_managed', $current) && !is_bool($current['csp_managed'])) throw new RuntimeException('Unsupported mode.');
                // Record only the two keys being changed. API credentials and unrelated security values stay out of backups.
                if (!is_dir(dirname($snapshot)) && !mkdir(dirname($snapshot), 0700, true) && !is_dir(dirname($snapshot))) {
                    throw new RuntimeException('Private backup directory unavailable.');
                }
                $files->writeJson($snapshot, ['had_headers'=>isset($state['headers']),'before'=>$current]);
                if (!chmod($snapshot, 0600)) throw new RuntimeException('Backup privacy.');
                $state['headers'] = self::SETTINGS + $headers;
            }
            $changed = true;
            return $state;
        });
        return ['ok'=>true,'changed'=>$changed];
    }
}
