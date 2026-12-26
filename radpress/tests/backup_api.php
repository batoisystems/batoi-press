<?php
declare(strict_types=1);

use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Core\{App, Config, FileStore, Request};
use Batoi\Press\Security\{AccessTokenRepository, MachineAccessPolicy};
use Batoi\Press\Update\BackupManager;

require __DIR__ . '/../autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require __DIR__ . '/../helpers/' . $helper . '.php';

function checkBackupApi(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-backup-api-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) throw new RuntimeException('Unable to create backup test fixture.');
try {
    $files = new FileStore();
    $configDir = $root . '/radpress/config';
    $site = ['name' => 'Backup API fixture', 'theme' => 'default', 'base_url' => 'https://press.example.org/mounted', 'private' => 'private-site-sentinel'];
    $users = ['users' => [['role' => 'owner', 'username' => 'owner', 'created_at' => '2020-03-01T00:00:00Z'], ['role' => 'admin', 'username' => 'admin']]];
    $files->writeJson($configDir . '/users.json', $users);
    $files->writeJson($configDir . '/site.json', $site);
    $files->writeJson($configDir . '/update.json', ['current_version' => '4.20.0']);
    $files->writeJson($configDir . '/paths.json', [
        'config' => 'radpress/config', 'data' => 'radpress/data', 'public_root' => 'public_html',
        'content' => 'radpress/content', 'theme' => 'radpress/theme', 'app' => 'radpress/app',
    ]);
    $files->write($root . '/radpress/content/test.txt', 'private-content-sentinel');
    $files->write($root . '/public_html/index.php', '<?php');
    $files->write($root . '/radpress/autoload.php', '<?php');
    $files->write($root . '/radpress/data/backups/unrecognized.zip', 'foreign');
    $paths = Config::load($root)->paths();
    $tokens = new AccessTokenRepository($paths);
    $app = new App($root);
    $base = '/api/v2/backups';
    $send = static function (string $op, string $token, int $status, array|string $params = [], array $server = [], ?string $method = null) use ($app, $base, $root): array {
        $path = str_starts_with($op, '/') ? $op : $base . ($op === '' ? '' : '/' . $op);
        $method ??= $op === '' ? 'GET' : 'POST';
        $body = is_string($params) ? $params : ($method === 'GET' ? '' : json_encode((object)$params, JSON_THROW_ON_ERROR));
        $request = new Request($method, $path, [], [], $server + [
            'HTTP_HOST' => 'press.example.org', 'HTTPS' => 'on', 'REQUEST_URI' => '/mounted' . $path, 'REMOTE_ADDR' => '192.0.2.34',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => bin2hex(random_bytes(10)),
        ], $body);
        $response = $app->handle($request);
        $json = json_decode($response->content(), true, 64, JSON_THROW_ON_ERROR);
        checkBackupApi($response->status() === $status, "$method $op returned " . $response->status() . " instead of $status. " . ($json['error']['code'] ?? ''));
        if (str_starts_with($path, $base)) {
            checkBackupApi(($response->headers()['Cache-Control'] ?? '') === 'private, no-store', 'Private response cache controls');
            foreach ([$root, 'unrecognized.zip', 'batoi-press-backup-', 'private-site-sentinel', 'private-content-sentinel', 'bp2_'] as $sensitive) {
                checkBackupApi(!str_contains($response->content(), $sensitive), 'Sensitive metadata returned to client.');
            }
        }
        return $json['data'] ?? $json['error'] ?? [];
    };
    $expires = new DateTimeImmutable('+1 day');
    $issue = static fn (array $scopes): array => $tokens->issue('Backup integration', $scopes, 'owner', $expires);
    $policy = new MachineAccessPolicy($paths);
    checkBackupApi($policy->resolve(['principal_username' => 'owner', 'scopes' => ['backup:read'], 'created_at' => date(DATE_ATOM)]) !== null, 'Owner token preflight failed.');
    foreach ([[['backup:read', 'health:read'], 'owner', $expires], [['backup:manage'], 'admin', $expires], [['backup:create'], 'owner', null]] as [$scopes, $name, $expiry]) {
        try {
            $tokens->issue('Not permitted', $scopes, $name, $expiry);
            throw new RuntimeException('Unsafe scope combination, principal or expiry was accepted.');
        } catch (InvalidArgumentException) {}
    }

    $read = $issue(['backup:read'])['token'];
    $create = $issue(['backup:create'])['token'];
    $manage = $issue(['backup:manage'])['token'];
    $owner = $issue(AccessTokenRepository::BACKUP_SCOPES);
    $full = $owner['token'];
    $send('', '', 401);
    $send('', $read, 400, [], ['HTTPS' => 'off']);
    $send('', $read, 421, [], ['HTTP_HOST' => 'other.example.org']);
    $send('', $read, 421, [], ['REQUEST_URI' => $base]);
    $send('', $read, 403, [], ['HTTP_ORIGIN' => 'https://other.example.org']);
    $send('', $issue(['health:read'])['token'], 403);
    $siteToken = $issue(['site:read'])['token'];
    $discovery = $send('/api/v2', $siteToken, 200, [], [], 'GET');
    checkBackupApi(in_array('backup_management_v1', $discovery['capabilities'], true)
        && $discovery['links']['backups'] === $base, 'Missing backup discovery metadata.');
    $send('', $siteToken, 403);
    $send('create', $siteToken, 403);
    $send('/api/v2/site', $read, 403, [], [], 'GET');
    $send('/mcp', $manage, 403);
    $send('protect', $read, 403);
    $send('create', $manage, 403);
    $send('', $create, 403);
    $send('create', $read, 405, [], [], 'GET');
    foreach (['restore', 'download', 'temporary', 'inventory'] as $unsupported) $send($unsupported, $full, 404);
    $send('protect', $full, 422, ['id' => '../../file.zip', 'protected' => true]);
    $send('preview', $full, 422, ['action' => 'delete', 'ids' => []]);
    $send('preview', $full, 422, ['action' => 'temporary', 'ids' => []]);
    $send('policy', $full, 422, ['enabled' => '0', 'keep' => 0, 'days' => 1]);
    $send('create', $full, 413, str_repeat(' ', 32769));
    $send('create', $full, 415, [], ['CONTENT_TYPE' => 'text/plain']);
    $send('create', $full, 400, '[]');
    $send('create', $full, 400, [], ['HTTP_IDEMPOTENCY_KEY' => '']);
    $send('create', $full, 422, ['path' => 'file.zip']);
    $inventory = $send('', $read, 200);
    checkBackupApi($inventory['unmanaged_count'] === 1 && $inventory['backups'] === [] && !$inventory['policy']['enabled'], 'Unsafe inventory defaults.');
    checkBackupApi($inventory['installation_id'] === (new HealthIdentity($paths))->current(), 'Installation binding missing.');

    if (\Batoi\Press\Update\BackupArchive::available()) {
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'create-fixture-01'];
        $one = $send('create', $create, 201, [], $key);
        checkBackupApi($one['skipped_links'] === 0, 'Unexpected omitted file warning.');
        $again = $send('create', $create, 201, [], $key);
        checkBackupApi($again['idempotent_replay'] && $one['id'] === $again['id'], 'Duplicate creation on retry.');
        $two = $send('create', $full, 201);
        $three = $send('create', $full, 201);
        $rows = $send('', $read, 200)['backups'];
        checkBackupApi(count($rows) === 3 && !isset($rows[0]['name']) && $rows[0]['kind'] === 'manual', 'Inventory row redaction or creation failed.');
        $send('verify', $manage, 200, ['id' => $one['id']]);
        $policyKey = ['HTTP_IDEMPOTENCY_KEY' => 'policy-fixture-01'];
        $send('policy', $full, 200, ['enabled' => true, 'keep' => 1, 'days' => 30], $policyKey);
        $send('policy', $full, 409, ['enabled' => true, 'keep' => 2, 'days' => 30], $policyKey);
        checkBackupApi($send('', $read, 200)['policy']['keep'] === 1, 'Policy update was not applied.');
        $send('protect', $manage, 200, ['id' => $one['id'], 'protected' => true]);
        $selection = ['action' => 'delete', 'ids' => [$one['id']]];
        $send('preview', $full, 409, $selection);
        $send('protect', $manage, 200, ['id' => $one['id'], 'protected' => false]);
        $plan = $send('preview', $full, 200, $selection);
        checkBackupApi($plan['items'][0]['id'] === $one['id'] && $plan['count'] === 1 && $plan['bytes'] > 0, 'Preview must identify the exact selection.');
        $confirm = ['confirmation' => $plan['confirmation'], 'confirm' => true, 'ids' => $selection['ids']];
        $confirmationFile = $paths->dataPath('integrations/backup-previews/' . $owner['access']['id'] . '.json');
        $files->mutateJson($confirmationFile, static fn(array $record): array => ['expires' => time() - 1] + $record);
        $send('delete', $full, 409, $confirm);
        $confirm['confirmation'] = $send('preview', $full, 200, $selection)['confirmation'];
        $send('delete', $full, 422, ['confirm' => false] + $confirm);
        $send('delete', $manage, 409, $confirm);
        $send('cleanup', $full, 409, ['ids' => []] + $confirm);
        $send('delete', $full, 409, ['ids' => [$two['id']]] + $confirm);
        $send('protect', $manage, 200, ['id' => $one['id'], 'protected' => true]);
        $send('delete', $full, 409, $confirm);
        $send('protect', $manage, 200, ['id' => $one['id'], 'protected' => false]);
        $confirm['confirmation'] = $send('preview', $full, 200, $selection)['confirmation'];
        $key = ['HTTP_IDEMPOTENCY_KEY' => 'remove-fixture-01'];
        $deleted = $send('delete', $full, 200, $confirm, $key);
        checkBackupApi($deleted['count'] === 1 && $deleted['bytes'] === $plan['bytes'], 'Expected one archive removed.');
        checkBackupApi($send('delete', $full, 200, $confirm, $key)['idempotent_replay'], 'Retry must return the recorded result.');
        $send('delete', $full, 409, $confirm);
        checkBackupApi(count($send('', $read, 200)['backups']) === 2, 'Unexpected backup count after deletion.');

        $maker = new BackupManager($paths);
        $aged = $maker->create('pre_update');
        $zip = new ZipArchive();
        checkBackupApi($aged['ok'] && $zip->open($aged['path']) === true, 'Older upgrade fixture missing.');
        $manifest = json_decode($zip->getFromName('backup-manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        $manifest['created_at'] = gmdate(DATE_ATOM, time() - 40 * 86400);
        checkBackupApi($zip->addFromString('backup-manifest.json', json_encode($manifest)) && $zip->close(), 'Unable to age upgrade fixture.');
        $recent = $maker->create('pre_update');
        checkBackupApi($recent['ok'] && $send('', $read, 200)['eligible_count'] === 1, 'Incorrect cleanup candidates.');
        $review = $send('preview', $manage, 200, ['action' => 'cleanup', 'ids' => []]);
        checkBackupApi($review['count'] === 1 && is_file($aged['path']), 'Cleanup preview changed archives.');
        $cleanup = $send('cleanup', $manage, 200, ['ids' => [], 'confirm' => true, 'confirmation' => $review['confirmation']]);
        checkBackupApi($cleanup['count'] === 1 && $cleanup['ids'] === [$review['items'][0]['id']]
            && is_file($recent['path']) && !is_file($aged['path'])
            && count($send('', $read, 200)['backups']) === 3 && is_file($paths->dataPath('backups/unrecognized.zip')),
            'Cleanup must preserve recent, manual and foreign files.');
        $audit = $files->read($paths->dataPath('log/audit.jsonl'));
        checkBackupApi(str_contains($audit, 'machine.api.backup.delete') && str_contains($audit, '"outcome":"failed"')
            && !str_contains($audit, $confirm['confirmation']) && !str_contains($audit, $full) && !str_contains($audit, $root), 'Audit attribution or redaction failed.');
    }

    $rotated = $tokens->rotate($owner['access']['id']);
    $send('', $full, 401);
    $send('', $rotated['token'], 200);
    $tokens->revoke($owner['access']['id']);
    $send('', $rotated['token'], 401);
    $users['users'][0]['role'] = 'admin';
    $files->writeJson($configDir . '/users.json', $users);
    $send('', $read, 401);
    $users['users'][0]['role'] = 'owner';
    $files->writeJson($configDir . '/users.json', $users);
    $files->writeJson($configDir . '/security.json', ['machine_allowed_scopes' => ['site:read']]);
    $send('', $read, 401);
    $files->writeJson($configDir . '/security.json', []);
    $files->writeJson($configDir . '/site.json', ['base_url' => 'https://press.example.org/clone'] + $site);
    $send('', $read, 401, [], ['REQUEST_URI' => '/clone' . $base]);
    $files->writeJson($configDir . '/site.json', $site);
    (new HealthIdentity($paths))->initialize(true);
    $send('', $read, 401);
    echo "Backup API authorization, inventory and confirmation checks passed.\n";
} finally {
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($tree as $item) {
        if ($item->isLink() || !$item->isDir()) unlink($item->getPathname());
        else rmdir($item->getPathname());
    }
    rmdir($root);
}
