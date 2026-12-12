<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\{Config, Request};

/** Protocol v1. Only the fixed resolver can supply display values and binding details. */
final class StudioPairing
{
    public const REVIEW = '/admin/connections/studio';
    public const DECISION = self::REVIEW . '/decision';
    public const EXCHANGE = '/api/v2/health/pairing/exchange';
    public const CONFIRM = '/api/v2/health/pairing/confirm';
    public const DURATIONS = [7, 30, 90, 365];
    public const BINDING = ['workspace_uid', 'site_uid', 'environment', 'base_url', 'installation_id'];

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{64}$/D', $id) === 1;
    }

    public static function origin(Config $config, Request $request): void
    {
        if (!in_array(strtolower((string)($request->server['HTTPS'] ?? '')), ['on', '1'], true)) {
            throw new MachineAccessException('HTTPS is required.', 400, 'https_required');
        }
        $base = HealthIdentity::base($config->site());
        if (!$base || !str_starts_with($base, 'https://')) {
            throw new MachineAccessException('Configure an HTTPS Base URL in Settings.', 503, 'reporting_unavailable');
        }
        $uri = explode('?', (string)($request->server['REQUEST_URI'] ?? ''), 2)[0];
        if ('https://' . strtolower($request->header('Host')) . $uri !== $base . $request->path) {
            throw new MachineAccessException('Use the configured installation URL.', 421, 'installation_host_mismatch');
        }
    }

    public static function proof(string $verifier): string
    {
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
            throw new MachineAccessException('Invalid pairing proof.', 401, 'invalid_proof');
        }
        return hash('sha256', rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));
    }

    public static function descriptor(Config $config, StudioResolver $resolver, string $id): array
    {
        $invalid = new MachineAccessException('Invalid Studio request. Start again from the selected environment.', 400, 'invalid_descriptor');
        if (!self::validId($id)) throw $invalid;
        $d = $resolver->resolve($id);
        $fields = ['version', 'request_id', 'operation', 'workspace_name', 'site_name', 'connection_id', 'scope',
            'code_challenge_method', 'code_challenge', 'issued_at', 'expires_at', ...self::BINDING];
        if (count($d) !== count($fields) || array_diff($fields, array_keys($d))) throw $invalid;
        foreach ($d as $field => $value) {
            if (!in_array($field, ['version', 'connection_id', 'installation_id'], true) && !is_string($value)) throw $invalid;
        }
        if ($d['version'] !== 1 || $d['request_id'] !== $id || $d['scope'] !== 'health:read'
            || !in_array($d['operation'], ['connect', 'renew', 'replace', 'disconnect'], true)
            || !in_array($d['environment'], ['live', 'beta', 'sandbox'], true)
            || $d['code_challenge_method'] !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/D', $d['code_challenge'])) throw $invalid;
        foreach (['workspace_uid', 'site_uid'] as $field) {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/D', $d[$field])) throw $invalid;
        }
        foreach (['workspace_name', 'site_name'] as $field) {
            if (trim($d[$field]) === '' || strlen($d[$field]) > 180 || preg_match('/[\p{Cc}\p{Cf}<>]/u', $d[$field]) !== 0) throw $invalid;
        }
        foreach (['issued_at', 'expires_at'] as $field) {
            $timestamp = strtotime($d[$field]);
            if (!$timestamp || gmdate('Y-m-d\TH:i:s\Z', $timestamp) !== $d[$field]) throw $invalid;
        }
        $issued = strtotime($d['issued_at']);
        $expires = strtotime($d['expires_at']);
        if ($issued > time() || $expires <= $issued || $expires - $issued > 600) throw $invalid;
        if ($expires <= time()) throw new MachineAccessException('Request expired. Start again in Studio.', 410, 'request_expired');
        if (!str_starts_with($d['base_url'], 'https://') || $d['base_url'] !== HealthIdentity::base($config->site())) throw self::conflict();
        $identity = new HealthIdentity($config->paths());
        if ($d['operation'] === 'connect') {
            if ($d['installation_id'] !== null || $d['connection_id'] !== null) throw self::conflict();
        } elseif (!is_string($d['connection_id']) || !preg_match('/^[a-f0-9]{24}$/D', $d['connection_id'])
            || !is_string($d['installation_id']) || $d['installation_id'] !== $identity->current()) throw self::conflict();

        ksort($d);
        $digest = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
        $d['installation_id'] ??= $identity->initialize();
        $d['proof'] = hash('sha256', $d['code_challenge']);
        $d['digest'] = hash('sha256', $digest . $d['installation_id']);
        unset($d['code_challenge'], $d['code_challenge_method'], $d['request_id']);
        return $d;
    }

    public static function conflict(): MachineAccessException
    {
        return new MachineAccessException('The request or installation binding changed. Review Connections and start again in Studio.', 409, 'binding_conflict');
    }
}
