<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\Config;

/** All state changes share the PAT lock and atomic rename. Never hold the lock during HTTPS. */
trait StudioGrants
{
    private static function pending(array $attempt): bool
    {
        return in_array($attempt['state'], ['review', 'approved', 'claimed'], true);
    }

    private static function finish(array &$attempt, string $state): void
    {
        $attempt = array_intersect_key($attempt, array_flip(['proof', 'id', 'digest', 'base_url', 'installation_id']))
            + ['state' => $state, 'until' => time() + 86400];
    }

    private static function pruneStudio(array &$data): void
    {
        $data['studio'] ??= ['requests' => []];
        $pending = null;
        foreach ($data['studio']['requests'] as $key => &$attempt) {
            if ($attempt['until'] <= time()) {
                if (self::pending($attempt)) self::finish($attempt, 'expired');
                else unset($data['studio']['requests'][$key]);
            }
            if ($attempt['state'] === 'claimed') $pending = $attempt['id'];
        }
        unset($attempt);
        $active = $data['studio']['active']['id'] ?? null;
        $data['tokens'] = array_values(array_filter($data['tokens'], static fn (array $record): bool =>
            !isset($record['studio']) || $record['id'] === $active || $record['id'] === $pending));
    }

    private function studioWrite(callable $change): mixed
    {
        $result = null;
        $this->mutate(static function (array $data) use ($change, &$result): array {
            self::pruneStudio($data);
            $result = $change($data['studio'], $data['tokens']);
            self::pruneStudio($data);
            return $data;
        });
        return $result;
    }

    private function checkBinding(array $descriptor, ?array $active): void
    {
        if ($descriptor['base_url'] !== HealthIdentity::base(Config::load($this->paths->root())->site())
            || $descriptor['installation_id'] !== (new HealthIdentity($this->paths))->current()) throw StudioPairing::conflict();
        if ($descriptor['operation'] === 'connect') {
            if ($active !== null) throw StudioPairing::conflict();
            return;
        }
        if (!$active || $descriptor['connection_id'] !== $active['id']) throw StudioPairing::conflict();
        foreach (StudioPairing::BINDING as $field) if ($descriptor[$field] !== $active[$field]) throw StudioPairing::conflict();
    }

    /** Resolve the current local accounts and machine policy, including account recreation. */
    private function participants(string $owner, string $principal, ?array $approved = null): array
    {
        $policy = new MachineAccessPolicy($this->paths);
        $users = $this->files->readJson($this->paths->configPath('users.json'))['users'] ?? [];
        $result = [];
        foreach (['owner' => $owner, 'principal' => $principal] as $kind => $username) {
            $account = $policy->resolve(['scopes' => ['health:read'], 'principal_username' => $username, 'created_at' => date(DATE_ATOM)]);
            if (!$account || ($kind === 'owner' && $account['role'] !== 'owner')) throw self::policyError();
            foreach ($users as $user) {
                if (($user['username'] ?? null) !== $username) continue;
                $result[$kind] = $username;
                $result[$kind . '_created_at'] = (string)($user['created_at'] ?? '');
            }
        }
        if (count($result) !== 4 || ($approved !== null && $approved !== $result)) throw self::policyError();
        return $result;
    }

    private static function policyError(): MachineAccessException
    {
        return new MachineAccessException('The current Owner, reporting principal or installation policy does not permit this grant.', 403, 'policy_denied');
    }

    public function reviewStudio(string $id, StudioResolver $resolver): array
    {
        $key = hash('sha256', $id);
        $prior = $this->read()['studio']['requests'][$key] ?? null;
        if ($prior && $prior['state'] !== 'review') throw StudioPairing::conflict();
        $descriptor = $prior ? $this->recheckStudio($id, $prior['digest'], $resolver)
            : StudioPairing::descriptor(Config::load($this->paths->root()), $resolver, $id);
        return $this->studioWrite(function (array &$studio) use ($id, $descriptor): array {
            $key = hash('sha256', $id);
            $this->checkBinding($descriptor, $studio['active'] ?? null);
            $prior = $studio['requests'][$key] ?? null;
            if ($prior && ($prior['digest'] !== $descriptor['digest'] || $prior['state'] !== 'review')) throw StudioPairing::conflict();
            if (!$prior && count($studio['requests']) >= 128) {
                throw new MachineAccessException('Too many recent requests. Try again later.', 429, 'rate_limited');
            }
            if (strtotime($descriptor['expires_at']) <= time()) throw StudioPairing::conflict();
            $studio['requests'][$key] = $descriptor + ['state' => 'review', 'until' => strtotime($descriptor['expires_at'])];
            $studio['latest'] = $key;
            return $descriptor;
        });
    }

    public function decideStudio(string $id, string $digest, bool $approve, string $owner, string $principal, int $days, StudioResolver $resolver): string
    {
        $descriptor = $approve ? $this->recheckStudio($id, $digest, $resolver) : null;
        return $this->studioWrite(function (array &$studio) use ($id, $digest, $descriptor, $owner, $principal, $days): string {
            $key = hash('sha256', $id);
            $a = &$studio['requests'][$key];
            if (!$a || $a['state'] !== 'review' || $a['digest'] !== $digest) throw StudioPairing::conflict();
            $studio['latest'] = $key;
            if (!$descriptor) {
                self::finish($a, 'declined');
                return 'declined';
            }
            if ($descriptor['digest'] !== $digest) throw StudioPairing::conflict();
            $this->checkBinding($a, $studio['active'] ?? null);
            if ($a['operation'] === 'disconnect') {
                $a['id'] = $a['connection_id'];
                self::revokeBinding($studio);
                self::finish($a, 'disconnected');
                return 'disconnected';
            }
            if (!in_array($days, StudioPairing::DURATIONS, true)) throw self::policyError();
            foreach ($studio['requests'] as $other) {
                if (in_array($other['state'], ['approved', 'claimed'], true)) throw StudioPairing::conflict();
            }
            $a['accounts'] = $this->participants($owner, $principal);
            $a['days'] = $days;
            $a['until'] = min($a['until'], time() + 120);
            $a['state'] = 'approved';
            return 'approved';
        });
    }

    private static function revokeBinding(array &$studio): void
    {
        foreach ($studio['requests'] as &$item) {
            if (self::pending($item) || $item['state'] === 'confirmed') self::finish($item, 'revoked');
        }
        unset($item, $studio['active']);
        $studio['revoked'] = true;
    }

    /** Compare the displayed target under lock so a stale form cannot revoke a successor. */
    public function revokeStudio(string $target): void
    {
        $this->studioWrite(static function (array &$studio) use ($target): void {
            if (!isset($studio['active']) && $target && isset($studio['requests'][$target])
                && in_array($studio['requests'][$target]['state'], ['approved', 'claimed'], true)) {
                self::revokeBinding($studio);
                return;
            }
            if (!$target || !hash_equals($studio['active']['id'] ?? '', $target)) throw StudioPairing::conflict();
            self::revokeBinding($studio);
        });
    }

    /** Only called after a matching staged secret failed live account or policy checks. */
    public function failStudioVerification(string $id): void
    {
        $this->studioWrite(static function (array &$studio) use ($id): void {
            foreach ($studio['requests'] as &$request) {
                if ($request['state'] === 'claimed' && $request['id'] === $id) self::finish($request, 'aborted');
            }
        });
    }

    private function checkAttempt(array $a, string $proof, ?string $connection): void
    {
        if (!hash_equals($a['proof'], $proof)) throw new MachineAccessException('Invalid pairing proof.', 401, 'invalid_proof');
        if ($a['state'] === 'expired' || $a['until'] <= time()) throw new MachineAccessException('Start a new request in Studio.', 410, 'request_expired');
        if ($a['state'] === 'declined') throw new MachineAccessException('The Owner declined this request.', 403, 'access_denied');
        if ($connection !== null && ($a['id'] ?? null) !== $connection) throw StudioPairing::conflict();
        if ($a['base_url'] !== HealthIdentity::base(Config::load($this->paths->root())->site())
            || $a['installation_id'] !== (new HealthIdentity($this->paths))->current()) throw StudioPairing::conflict();
    }

    /** Unknown IDs stay pending without triggering outbound requests or allocating request records. */
    public function studioExchange(string $id, string $verifier, StudioResolver $resolver, ?string $connection = null, ?string $decision = null): array
    {
        $key = hash('sha256', $id);
        $proof = StudioPairing::proof($verifier);
        $a = $this->read()['studio']['requests'][$key] ?? null;
        if (!$a) {
            if ($decision !== null) throw StudioPairing::conflict();
            return ['status' => 'pending'];
        }
        $this->checkAttempt($a, $proof, $connection);
        if ($decision === null && $a['state'] === 'review') return ['status' => 'pending'];
        $fresh = null;
        if (($decision === null && $a['state'] === 'approved') || ($decision === 'confirm' && $a['state'] === 'claimed')) {
            $fresh = $this->recheckStudio($id, $a['digest'], $resolver);
        }
        $result = $this->studioWrite(function (array &$studio, array &$tokens) use ($key, $proof, $id, $connection, $decision, $fresh): array {
            $a = &$studio['requests'][$key];
            if (!$a) throw StudioPairing::conflict();
            $this->checkAttempt($a, $proof, $connection);
            if (!self::pending($a)) return ['status' => $a['state']];
            if ($decision === 'abort' && $a['state'] === 'claimed') {
                self::finish($a, 'aborted');
                return ['status' => 'aborted'];
            }
            if ($decision === null && $a['state'] === 'claimed') {
                throw new MachineAccessException('Already claimed. Abort the staged grant or wait for expiry.', 409, 'already_claimed');
            }
            if (!$fresh || $fresh['digest'] !== $a['digest']) throw StudioPairing::conflict();
            $this->checkBinding($a, $studio['active'] ?? null);
            $people = $a['accounts'];
            try {
                $this->participants($people['owner'], $people['principal'], $people);
            } catch (MachineAccessException $denied) {
                self::finish($a, 'aborted');
                return ['failure' => $denied];
            }
            if ($decision === null && $a['state'] === 'approved') {
                $secret = $this->base64Url(random_bytes(32));
                $hash = password_hash($secret, PASSWORD_DEFAULT);
                if (time() >= $a['until']) throw new MachineAccessException('Approval expired.', 410, 'request_expired');
                $a['id'] = bin2hex(random_bytes(12));
                $a['state'] = 'claimed';
                $a['until'] = min(time() + 300, strtotime($a['expires_at']));
                $expiry = gmdate('Y-m-d\TH:i:s\Z', time() + $a['days'] * 86400);
                $tokens[] = [
                    'id' => $a['id'], 'name' => 'Press Studio reporting', 'pending_hash' => $hash,
                    'scopes' => ['health:read'], 'issued_by' => $people['owner'], 'principal_username' => $people['principal'],
                    'principal_created_at' => $people['principal_created_at'], 'created_at' => gmdate(DATE_ATOM),
                    'expires_at' => $expiry, 'revoked_at' => null, 'reporting_installation_id' => $a['installation_id'],
                    'studio' => ['base_url' => $a['base_url'], 'owner_created_at' => $people['owner_created_at'], 'pending_until' => $a['until']],
                ];
                return array_intersect_key($a, array_flip(StudioPairing::BINDING)) + [
                    'request_id' => $id, 'connection_id' => $a['id'], 'scope' => 'health:read', 'expires_at' => $expiry,
                    'confirm_by' => gmdate('Y-m-d\TH:i:s\Z', $a['until']), 'access_token' => 'bp2_' . $a['id'] . '_' . $secret,
                ];
            }
            if ($decision !== 'confirm' || $a['state'] !== 'claimed') throw StudioPairing::conflict();
            foreach ($tokens as &$token) {
                if ($token['id'] !== $connection || empty($token['studio']['pending_until'])) continue;
                if (!$this->active($token) || empty($token['studio']['verified_at'])) {
                    throw new MachineAccessException('Verify installation identity first.', 409, 'identity_unverified');
                }
                $token['secret_hash'] = $token['pending_hash'];
                unset($token['pending_hash'], $token['studio']['pending_until'], $token['studio']['verified_at']);
                $studio['active'] = array_intersect_key($a, array_flip([...StudioPairing::BINDING, 'workspace_name', 'site_name', 'id']))
                    + ['connected_at' => gmdate(DATE_ATOM)];
                foreach ($studio['requests'] as &$prior) {
                    if ($prior['state'] === 'confirmed') self::finish($prior, 'superseded');
                    if ($prior['state'] === 'review') self::finish($prior, 'revoked');
                }
                unset($prior, $studio['revoked']);
                $studio['latest'] = $key;
                self::finish($a, 'confirmed');
                return ['status' => 'confirmed'];
            }
            throw StudioPairing::conflict();
        });
        if (isset($result['failure'])) throw $result['failure'];
        return $result;
    }

    private function recheckStudio(string $id, string $digest, StudioResolver $resolver): array
    {
        try {
            $fresh = StudioPairing::descriptor(Config::load($this->paths->root()), $resolver, $id);
            if (!hash_equals($digest, $fresh['digest'])) throw StudioPairing::conflict();
            return $fresh;
        } catch (MachineAccessException $error) {
            if ($error->status() !== 503) $this->cancelStudio(hash('sha256', $id), $digest);
            throw $error;
        }
    }

    private function cancelStudio(string $key, string $digest): void
    {
        $this->studioWrite(static function (array &$studio) use ($key, $digest): void {
            if (!isset($studio['requests'][$key])) return;
            $a = &$studio['requests'][$key];
            if ($a['digest'] === $digest && self::pending($a)) self::finish($a, 'aborted');
        });
    }

    public function shareOperations(string $id, bool $share): void
    {
        $this->studioWrite(function (array &$studio, array &$tokens) use ($id, $share): void {
            if (($studio['active']['id'] ?? null) !== $id) throw StudioPairing::conflict();
            foreach ($tokens as &$token) {
                if ($token['id'] !== $id || !isset($token['studio']) || isset($token['studio']['pending_until'])) continue;
                if ($share && (!$this->active($token) || !(new MachineAccessPolicy($this->paths))->resolve($this->publicRecord($token)))) {
                    throw self::policyError();
                }
                $token['studio']['operations'] = $share;
                return;
            }
            throw StudioPairing::conflict();
        });
    }

    public function studioStatus(): array
    {
        $data = $this->read();
        self::pruneStudio($data);
        $studio = $data['studio'];
        $a = $studio['requests'][$studio['latest'] ?? ''] ?? [];
        $pending = null;
        foreach ($studio['requests'] as $key => $candidate) {
            if (in_array($candidate['state'], ['approved', 'claimed'], true)) {
                $a = $candidate;
                $pending = $key;
            }
        }
        $status = match ($a['state'] ?? '') {
            'review' => 'Awaiting approval',
            'approved', 'claimed' => 'Connecting',
            'expired' => 'Expired',
            'aborted', 'declined' => 'Needs attention',
            default => !empty($studio['revoked']) ? 'Revoked' : 'Not connected',
        };
        $binding = $studio['active'] ?? null;
        if ($binding) {
            $record = null;
            foreach ($data['tokens'] as $token) if ($token['id'] === $binding['id']) $record = $this->publicRecord($token);
            $current = !$record || !$record['active'] ? 'Expired'
                : ((new MachineAccessPolicy($this->paths))->resolve($record) ? 'Connected' : 'Needs attention');
            $binding += ['operations' => ($record['studio']['operations'] ?? false) === true, 'status' => $current, 'principal' => $record['principal_username'] ?? '',
                'expires_at' => $record['expires_at'] ?? '', 'last_read' => $record['last_health_read_at'] ?? null];
            if (!self::pending($a + ['state' => ''])) $status = $current;
        }
        return ['status' => $status, 'binding' => $binding, 'pending' => $pending, 'attempt' => $a['state'] ?? null];
    }
}
