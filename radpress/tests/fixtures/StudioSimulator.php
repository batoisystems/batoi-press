<?php
declare(strict_types=1);

use Batoi\Press\Security\{MachineAccessException, StudioResolver};

/** Test-only Studio backend. No network access, application configuration or real workspace secrets. */
final class StudioSimulator extends StudioResolver
{
    public array $descriptor;
    public string $verifier;
    public bool $offline = false;
    public bool $cancelled = false;
    public int $calls = 0;

    public function __construct(string $operation = 'connect', ?array $binding = null)
    {
        $this->verifier = bin2hex(random_bytes(32));
        $this->descriptor = [
            'version' => 1, 'operation' => $operation, 'request_id' => bin2hex(random_bytes(32)),
            'workspace_uid' => 'ws_test', 'workspace_name' => 'Test Workspace', 'site_uid' => 'site_test',
            'site_name' => 'Test site', 'environment' => 'live', 'base_url' => 'https://example.org/testsite/public_html',
            'installation_id' => $binding['installation_id'] ?? null, 'connection_id' => $binding['id'] ?? null,
            'scope' => 'health:read', 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'issued_at' => gmdate('Y-m-d\TH:i:s\Z'), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 600),
        ];
    }

    public function resolve(string $id): array
    {
        ++$this->calls;
        if ($this->offline) throw new MachineAccessException('Unavailable', 503, 'resolver_unavailable', ['Retry-After' => '5']);
        if ($this->cancelled || $this->descriptor['request_id'] !== $id) throw new MachineAccessException('Cancelled', 410, 'request_cancelled');
        return $this->descriptor;
    }

    public function proof(): array
    {
        return ['request_id' => $this->descriptor['request_id'], 'code_verifier' => $this->verifier];
    }
}
