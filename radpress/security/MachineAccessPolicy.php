<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\Paths;

/** Resolve machine credentials against current installation authority, never token claims alone. */
final class MachineAccessPolicy
{
    public function __construct(private readonly Paths $paths, private readonly FileStore $files = new FileStore())
    {
    }

    public function resolve(array $access): ?array
    {
        $security = $this->read('security.json');
        $scopes = (array)($access['scopes'] ?? []);
        $username = (string)($access['principal_username'] ?? $access['issued_by'] ?? '');
        if (($access['oauth'] ?? false) === true) {
            $binding = null;
            foreach ((new OAuthBindingRepository($this->paths))->all() as $candidate) {
                if (is_array($candidate)
                    && ($candidate['issuer'] ?? null) === ($access['issuer'] ?? null)
                    && ($candidate['subject'] ?? null) === ($access['subject'] ?? null)
                    && !empty($candidate['client_id']) && ($candidate['client_id'] ?? null) === ($access['client_id'] ?? null)
                    && ($candidate['enabled'] ?? false) === true) {
                    if ($binding !== null) return null; // Ambiguous identity is not authority.
                    $binding = $candidate;
                }
            }
            if ($binding === null) return null;
            if (!empty($binding['expires_at']) && (strtotime($binding['expires_at']) ?: 0) <= time()) return null;
            $username = (string)($binding['username'] ?? '');
            $access['id'] = $binding['id'];
            $access['principal_created_at'] = $binding['principal_created_at'] ?? null;
            $scopes = array_intersect($scopes, (array)($binding['scopes'] ?? []));
        }

        $matches = array_values(array_filter((array)($this->read('users.json')['users'] ?? []),
            static fn ($user): bool => is_array($user) && ($user['username'] ?? null) === $username));
        if ($username === '' || count($matches) !== 1) return null;
        $user = $matches[0];
        if ((string)($user['disabled_at'] ?? '') !== '' || ($user['status'] ?? '') === 'disabled') return null;
        if (isset($access['principal_created_at'])
            && $access['principal_created_at'] !== (string)($user['created_at'] ?? '')) return null;
        if (($access['oauth'] ?? false) !== true) {
            // A legacy credential cannot belong to an account created after it was issued.
            $created = strtotime((string)($user['created_at'] ?? ''));
            $issued = strtotime((string)($access['created_at'] ?? ''));
            if ($created !== false && ($issued === false || $created > $issued)) return null;
        }

        // Owner credentials are dedicated to a single service and bound to this exact installation.
        $backup = array_intersect($scopes, AccessTokenRepository::BACKUP_SCOPES) !== [];
        $csp = in_array(AccessTokenRepository::CSP_SCOPE, $scopes, true);
        $dedicated = $csp || $backup;
        $serviceScopes = $csp ? [AccessTokenRepository::CSP_SCOPE] : AccessTokenRepository::BACKUP_SCOPES;
        if ($dedicated && (AdminAccess::role($user) !== 'owner' || !empty($access['oauth']) || isset($access['studio'])
            || array_diff($scopes, $serviceScopes))) return null;
        if ($dedicated && isset($access['id'])) {
            $base = $access[$csp ? 'csp_base_url' : 'backup_base_url'] ?? '';
            if (($access['issued_by'] ?? '') !== $username || !isset($access['principal_created_at'])
                || empty($access['expires_at']) || !str_starts_with($base, 'https://')
                || $base !== HealthIdentity::base(\Batoi\Press\Core\Config::load($this->paths->root())->site())) return null;
        }

        // Authors require per-record ownership enforcement before machine access can be enabled.
        $allowed = match (AdminAccess::role($user)) {
            'owner' => $dedicated ? $serviceScopes : AccessTokenRepository::SCOPES,
            'admin' => array_values(array_diff(AccessTokenRepository::SCOPES,['theme:read','theme:write'])),
            'editor' => ['site:read', 'content:read', 'content:write', 'content:publish', 'media:read', 'media:write'],
            default => [],
        };
        if (isset($security['machine_allowed_scopes'])) {
            $allowed = array_intersect($allowed, (array)$security['machine_allowed_scopes']);
        }
        if (isset($access['studio'])) {
            if ($scopes !== ['health:read'] || ($access['studio']['base_url'] ?? '') !== HealthIdentity::base(\Batoi\Press\Core\Config::load($this->paths->root())->site())
                || (isset($access['studio']['pending_until']) && $access['studio']['pending_until'] <= time())) return null;
            $approver = $this->resolve(['principal_username' => $access['issued_by'] ?? '',
                'principal_created_at' => $access['studio']['owner_created_at'] ?? '', 'scopes' => ['health:read'],
                'created_at' => $access['created_at'] ?? '']);
            if (($approver['role'] ?? '') !== 'owner') return null;
        }
        if ($dedicated || in_array('health:read', $scopes, true)) {
            try {
                $identity = (new HealthIdentity($this->paths))->current();
            } catch (\RuntimeException) {
                $identity = null;
            }
            // The Connections issuance preflight has no token ID yet.
            if (($access['oauth'] ?? false) || (isset($access['id'])
                && ($identity === null || ($access['reporting_installation_id'] ?? null) !== $identity))) {
                return null;
            }
        }
        $access['scopes'] = array_values(array_intersect($scopes, $allowed));
        if ($access['scopes'] === []) return null;
        $access['principal'] = $username;
        $access['role'] = AdminAccess::role($user);
        unset($access['issuer'], $access['subject']);
        return $access;
    }

    /** Recheck a stored proposal's connection without storing its bearer credential. */
    public function connection(string $id): ?array
    {
        foreach ((new AccessTokenRepository($this->paths))->all() as $record) {
            if ($record['id'] === $id) return $record['active'] ? $this->resolve($record) : null;
        }
        $oauth = (array)($this->read('security.json')['oauth'] ?? []);
        if (($oauth['enabled'] ?? false) !== true) return null;
        foreach ((new OAuthBindingRepository($this->paths))->all() as $binding) {
            if (!is_array($binding)) continue;
            $issuer = (string)($binding['issuer'] ?? '');
            $subject = (string)($binding['subject'] ?? '');
            if ($issuer !== (string)($oauth['issuer'] ?? '') || $subject === '' || !($binding['enabled'] ?? false)) continue;
            if (($binding['id'] ?? '') === $id) {
                return $this->resolve(['id' => $id, 'oauth' => true, 'issuer' => $issuer, 'subject' => $subject, 'client_id' => $binding['client_id'] ?? '', 'scopes' => (array)($binding['scopes'] ?? [])]);
            }
        }
        return null;
    }

    private function read(string $name): array
    {
        $path = $this->paths->configPath($name);
        return is_file($path) ? $this->files->readJson($path) : [];
    }
}
