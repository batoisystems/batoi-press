<?php
declare(strict_types=1);

use Batoi\Press\Application\{HealthIdentity, HealthReports};
use Batoi\Press\Core\{App, Config, FileStore, Request, Response};
use Batoi\Press\Security\{AccessTokenRepository, MfaRepository, StudioPairing as Pair};

require __DIR__ . '/../autoload.php';
require __DIR__ . '/../helpers/esc.php';
require __DIR__ . '/../helpers/url.php';
require __DIR__ . '/../helpers/date.php';
require __DIR__ . '/fixtures/StudioSimulator.php';

function checkPair(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function fieldPair(Response $response, string $name): string
{
    checkPair((bool)preg_match('/name="' . $name . '" value="([^"]+)"/', $response->content(), $m), 'Missing field ' . $name . ' status ' . $response->status());
    return $m[1];
}

function pairCall(string $path, array $post = [], array $query = [], array $headers = [], ?array $json = null): Response
{
    global $root, $studio, $browser;
    $server = $headers + ['REMOTE_ADDR' => '192.0.2.17', 'HTTPS' => 'on', 'HTTP_HOST' => 'example.org',
        'REQUEST_URI' => '/testsite/public_html' . $path, 'CONTENT_TYPE' => 'application/json'];
    $response = (new App($root, $studio))->handle(new Request($post || $json !== null ? 'POST' : 'GET', $path,
        $query, $post, $server, $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR)));
    if (str_starts_with($path, '/admin')) $browser .= $response->content() . json_encode($response->headers());
    return $response;
}

function reviewPair(): Response
{
    global $studio;
    return pairCall(Pair::REVIEW, [], ['request' => $studio->descriptor['request_id']]);
}

function decisionPair(string $choice = 'approve', string $principal = 'admin'): array
{
    global $pass;
    $r = reviewPair();
    return ['csrf_token' => fieldPair($r, 'csrf_token'), 'review' => fieldPair($r, 'review'), 'current_password' => $pass,
        'days' => '30', 'principal' => $principal, 'decision' => $choice];
}

function backendPair(int $status, ?string $id = null, string $choice = 'confirm', array $override = [], array $headers = []): array
{
    global $studio;
    $r = pairCall($id === null ? Pair::EXCHANGE : Pair::CONFIRM, [], [], $headers,
        $override + $studio->proof() + ($id === null ? [] : ['decision' => $choice, 'connection_id' => $id]));
    $json = json_decode($r->content(), true, 10, JSON_THROW_ON_ERROR);
    checkPair($r->status() === $status, 'Expected ' . $status . ', got ' . $r->status() . ' ' . ($json['error']['code'] ?? $json['data']['status'] ?? ''));
    checkPair($r->headers()['Cache-Control'] === 'private, no-store' && !empty($json['request_id']), 'Private envelope');
    if ($status === 202) checkPair($r->headers()['Retry-After'] === '3', 'Retry hint');
    return $json['data'] ?? $json['error'];
}

function readPair(string $token, int $status = 200, string $path = HealthReports::SUMMARY): array
{
    static $client = 0;
    $r = pairCall($path, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'REMOTE_ADDR' => '192.0.2.' . (100 + intdiv($client++, 9))]);
    checkPair($r->status() === $status, 'Health expected ' . $status . ', got ' . $r->status() . ' ' . $path);
    return json_decode($r->content(), true, 64, JSON_THROW_ON_ERROR)['data'] ?? [];
}

function approvePair(string $op): void
{
    global $studio, $tokens;
    $studio = new StudioSimulator($op, $tokens->studioStatus()['binding']);
    checkPair(pairCall(Pair::DECISION, decisionPair())->status() === 303, $op . ' approved');
}

$contract = json_decode(file_get_contents(__DIR__ . '/../docs/examples/studio-health.json'), true, 64, JSON_THROW_ON_ERROR)['pairing_v1'];
checkPair($contract['exchange']['path'] === Pair::EXCHANGE && $contract['confirm']['path'] === Pair::CONFIRM
    && $contract['decision']['path'] === Pair::DECISION && str_starts_with($contract['review']['path'], Pair::REVIEW . '?request=')
    && $contract['identity']['path'] === HealthReports::SUMMARY && $contract['exchange']['pending']['headers']['Retry-After'] === '3', 'Final v1 routes');
$root = sys_get_temp_dir() . '/press-pairing-' . bin2hex(random_bytes(8));
$files = new FileStore();
$browser = '';
$studio = new StudioSimulator();
$pass = bin2hex(random_bytes(16));
$_SERVER['SCRIPT_NAME'] = '/testsite/public_html/index.php';
unset($_SERVER['DOCUMENT_ROOT']);
try {
    foreach (['config', 'content/media', 'data/cache', 'data/sessions', 'data/log', 'data/tmp'] as $dir) mkdir($root . '/radpress/' . $dir, 0700, true);
    $users = $root . '/radpress/config/users.json';
    $accounts = [['username' => 'owner', 'role' => 'owner', 'password_hash' => password_hash($pass, PASSWORD_BCRYPT, ['cost' => 5])],
        ['username' => 'admin', 'role' => 'admin'], ['username' => 'writer', 'role' => 'editor']];
    $files->writeJson($users, ['users' => $accounts]);
    $files->writeJson($root . '/radpress/config/site.json', ['name' => 'Local testsite', 'base_url' => $studio->descriptor['base_url']]);
    $files->writeJson($root . '/radpress/config/paths.json', ['config' => 'radpress/config', 'content' => 'radpress/content',
        'data' => 'radpress/data', 'theme' => 'radpress/theme', 'public_root' => 'public_html']);
    $paths = Config::load($root)->paths();
    $tokens = new AccessTokenRepository($paths);
    $storage = $paths->dataPath('integrations/access-tokens.json');
    checkPair(backendPair(202)['status'] === 'pending' && $studio->calls === 0 && !is_file($storage), 'No unapproved issue or lookup');
    checkPair(reviewPair()->status() === 302, 'Sign in');
    $csrf = fieldPair(pairCall('/admin/login'), 'csrf_token');
    $login = pairCall('/admin/login', ['csrf_token' => $csrf, 'username' => 'owner', 'password' => $pass]);
    checkPair(($login->headers()['Location'] ?? '') === '/testsite/public_html' . Pair::REVIEW . '?request=' . $studio->descriptor['request_id'], 'Safe mounted login return');
    pairCall('/admin/connections');
    pairCall('/admin/health');
    checkPair(!$studio->calls && !$tokens->studioStatus()['binding'], 'Ordinary visits are standalone');
    $_SESSION['auth_user'] = 'admin';
    checkPair(reviewPair()->status() === 403 && !$studio->calls, 'Admin cannot approve');
    $_SESSION['auth_user'] = 'owner';
    $decision = decisionPair();
    checkPair(str_contains($browser, 'Test Workspace') && str_contains($browser, '>Live<') && str_contains($browser, 'value="owner" selected'), 'Verified labels and default owner');
    checkPair(pairCall(Pair::DECISION, ['csrf_token' => 'invalid'] + $decision)->status() === 409, 'CSRF required');
    checkPair(pairCall(Pair::DECISION, ['current_password' => 'wrong'] + $decision)->status() === 403, 'Password required');
    $mfa = new MfaRepository($paths);
    $mfa->enable('owner', 'JBSWY3DPEHPK3PXP', ['DAA01122', 'BAA02233']);
    unset($_SESSION['auth_user']);
    checkPair(reviewPair()->status() === 302, 'Review prompts for sign-in again');
    $login = pairCall('/admin/login', ['csrf_token' => $csrf, 'username' => 'owner', 'password' => $pass]);
    checkPair(str_ends_with($login->headers()['Location'] ?? '', '/admin/login/mfa'), 'Sign-in requires MFA');
    $mfaLogin = pairCall('/admin/login/mfa', ['csrf_token' => fieldPair(pairCall('/admin/login/mfa'), 'csrf_token'), 'mfa_code' => 'BAA02233']);
    checkPair(($mfaLogin->headers()['Location'] ?? '') === '/testsite/public_html' . Pair::REVIEW . '?request=' . $studio->descriptor['request_id'], 'MFA sign-in preserves exact request');
    checkPair(pairCall(Pair::DECISION, $decision)->status() === 409, 'Previous session cannot approve');
    $decision = decisionPair();
    checkPair(pairCall(Pair::DECISION, $decision)->status() === 403, 'MFA required');
    checkPair(pairCall(Pair::DECISION, ['mfa_code' => 'DAA01122'] + $decision)->status() === 303, 'Approve with MFA');
    $mfa->disable('owner');
    checkPair(pairCall(Pair::DECISION, $decision)->status() === 409, 'Double click');
    checkPair(backendPair(401, override: ['code_verifier' => bin2hex(random_bytes(32))])['code'] === 'invalid_proof', 'Wrong verifier');
    backendPair(400, override: ['scope' => 'site:read']);
    backendPair(403, headers: ['HTTP_ORIGIN' => 'https://example.org']);
    backendPair(421, headers: ['REQUEST_URI' => Pair::EXCHANGE]);
    backendPair(400, headers: ['HTTPS' => 'off']);
    checkPair(pairCall(Pair::EXCHANGE, query: ['request_id' => $studio->descriptor['request_id']], json: $studio->proof())->status() === 400, 'Query parameters forbidden');
    $grant = backendPair(200);
    $example = $contract['exchange']['claimed']['body']['data'];
    checkPair(count($example) === count($grant) && !array_diff_key($grant, $example)
        && !array_diff_key($studio->descriptor, $contract['resolver']['response']['body']['data']), 'Fixture shape');
    $id = $grant['connection_id'];
    $token = $grant['access_token'];
    checkPair(backendPair(409)['code'] === 'already_claimed', 'No secret replay');
    checkPair(backendPair(409, $id)['code'] === 'identity_unverified', 'Verify before commit');
    readPair($token, 401, HealthReports::COVERAGE);
    $identity = readPair($token);
    checkPair($identity['state'] === 'identity_only' && $identity['installation_id'] === $grant['installation_id']
        && $identity['connection_id'] === $id && count($identity) === 5 && !isset($identity['content']), 'No report until confirmed');
    checkPair($tokens->studioStatus()['status'] === 'Connecting', 'Verification alone is insufficient');
    $poll = pairCall('/admin/connections', headers: ['HTTP_X_PRESS_STUDIO_STATUS' => '1']);
    checkPair(json_decode($poll->content(), true) === ['status' => 'Connecting'], 'Browser poll receives status only');
    checkPair(backendPair(200, $id) === ['status' => 'confirmed'] && backendPair(200, $id) === ['status' => 'confirmed']
        && backendPair(200) === ['status' => 'confirmed'], 'Lost confirmation response is recoverable');
    checkPair(readPair($token)['state'] === 'unavailable' && $tokens->studioStatus()['binding']['last_read'], 'Read without assessment');
    checkPair(!$tokens->revoke($id) && !$tokens->all(), 'Manual management isolated');
    checkPair(str_contains(pairCall('/admin/connections')->content(), 'Connected'), 'Connected panel');
    foreach ([$studio->verifier, $studio->descriptor['code_challenge'], $token, $pass] as $sensitive) {
        checkPair(!str_contains($browser . file_get_contents($storage) . file_get_contents($paths->dataPath('log/audit.jsonl')), $sensitive), 'No secret in browser, repository or audit');
    }
    $manual = $tokens->issue('Independent manual grant', ['health:read'], 'owner', new DateTimeImmutable('+7 days'))['token'];
    (new HealthReports(Config::load($root)))->refresh();
    $baseReport = readPair($token);
    checkPair($baseReport['capabilities']['reporting_version'] === 1 && $baseReport['reporting']['forms']['reason'] === 'sharing_disabled', 'Existing paired scope remains public only');
    $controls = ['connection_id' => $id, 'csrf_token' => fieldPair(pairCall('/admin/connections'), 'csrf_token'), 'current_password' => $pass];
    checkPair(pairCall(Pair::DECISION, ['decision'=>'share_operations', 'csrf_token'=>'invalid'] + $controls)->status() === 409, 'Sharing requires CSRF');
    checkPair(pairCall(Pair::DECISION, ['decision'=>'share_operations', 'current_password'=>''] + $controls)->status() === 403, 'Sharing requires password');
    checkPair(pairCall(Pair::DECISION, ['decision'=>'share_operations'] + $controls)->status() === 303, 'Owner opts in');
    $shared = readPair($token);
    checkPair(isset($shared['reporting']['forms']['queue']) && $shared['assessment_id'] === $baseReport['assessment_id']
        && readPair($manual)['reporting']['forms']['reason'] === 'sharing_disabled', 'Only managed grant can read aggregates');
    checkPair(pairCall(Pair::DECISION, ['decision'=>'hide_operations'] + $controls)->status() === 303
        && readPair($token)['reporting'] === $baseReport['reporting'], 'Withdrawal applies to cached reports');
    $tokens->shareOperations($id, true);
    $binding = $tokens->studioStatus()['binding'];
    checkPair($tokens->rotate($id) === null && count($tokens->all()) === 1, 'Manual rotation cannot change paired grant');
    readPair($token, 403, '/api/v2');
    foreach (['environment' => 'sandbox', 'site_uid' => 'site_other', 'workspace_uid' => 'other',
        'base_url' => 'https://example.org/other', 'installation_id' => 'wrong', 'connection_id' => str_repeat('f', 24),
        'scope' => 'site:read', 'version' => 2, 'code_challenge_method' => 'plain'] as $field => $value) {
        $studio = new StudioSimulator('renew', $binding);
        $studio->descriptor[$field] = $value;
        checkPair(in_array(reviewPair()->status(), [400, 409], true), 'Conflicting ' . $field);
    }
    $studio = new StudioSimulator('replace', $binding);
    $studio->descriptor['issued_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 601);
    $studio->descriptor['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 1);
    checkPair(reviewPair()->status() === 410, 'Expired request');
    $studio = new StudioSimulator('replace', $binding);
    $studio->offline = true;
    checkPair(reviewPair()->status() === 503, 'Resolver unavailable');
    $studio->offline = false;
    checkPair(pairCall(Pair::DECISION, decisionPair('decline'))->status() === 303 && backendPair(403)['code'] === 'access_denied', 'Owner declined');
    $studio = new StudioSimulator('replace', $binding);
    $reviewed = decisionPair();
    $studio->descriptor['workspace_name'] = 'Changed';
    checkPair(pairCall(Pair::DECISION, $reviewed)->status() === 409, 'Changed after review');
    approvePair('replace');
    $studio->cancelled = true;
    backendPair(410);
    $studio->cancelled = false;
    checkPair(backendPair(200) === ['status' => 'aborted'], 'Cancellation permanent');
    approvePair('replace');
    $studio->descriptor['site_name'] = 'Changed';
    backendPair(409);
    approvePair('replace');
    $studio->offline = true;
    backendPair(503);
    $studio->offline = false;
    $failed = backendPair(200);
    checkPair(backendPair(200, $failed['connection_id'], 'abort') === ['status' => 'aborted'], 'Vault failure');
    readPair($failed['access_token'], 401);
    readPair($token);
    approvePair('replace');
    $pending = backendPair(200);
    readPair($pending['access_token']);
    $studio->cancelled = true;
    backendPair(410, $pending['connection_id']);
    readPair($pending['access_token'], 401);
    readPair($token);
    for ($i = 0; $i < 20 && reviewPair()->status() !== 429; ++$i) {}
    checkPair($i < 20, 'Owner lookup throttled');
    (new Batoi\Press\Security\RateLimiter($paths, 20, 300))->clear('studio-review:owner');

    approvePair('replace');
    $state = $files->readJson($storage);
    $state['studio']['requests'][$state['studio']['latest']]['until'] = time() - 1;
    $files->writeJson($storage, $state);
    backendPair(410);
    approvePair('replace');
    $lost = backendPair(200);
    $state = $files->readJson($storage);
    $state['studio']['requests'][$state['studio']['latest']]['until'] = time() - 1;
    foreach ($state['tokens'] as &$record) {
        if ($record['id'] === $lost['connection_id']) $record['studio']['pending_until'] = time() - 1;
    }
    unset($record);
    $files->writeJson($storage, $state);
    readPair($lost['access_token'], 401);
    backendPair(410, $lost['connection_id']);
    approvePair('replace');
    if (function_exists('pcntl_fork')) {
        // Two independent backend workers race for one approval. Neither persists its response.
        session_write_close();
        $pid = pcntl_fork();
        checkPair($pid >= 0, 'Worker started');
        $result = pairCall(Pair::EXCHANGE, json: $studio->proof());
        $status = $result->status();
        if ($pid === 0) exit($status === 200 ? 11 : ($status === 409 ? 12 : 13));
        pcntl_waitpid($pid, $wait);
        checkPair(pcntl_wifexited($wait) && (($status === 200 && pcntl_wexitstatus($wait) === 12)
            || ($status === 409 && pcntl_wexitstatus($wait) === 11)), 'Exactly one concurrent claim');
    } else {
        backendPair(200);
    }
    checkPair(backendPair(409)['code'] === 'already_claimed', 'Lost claim response never reissued');
    $state = $files->readJson($storage);
    $state['studio']['requests'][$state['studio']['latest']]['until'] = time() - 1;
    foreach ($state['tokens'] as &$record) {
        if (isset($record['studio']['pending_until'])) $record['studio']['pending_until'] = time() - 1;
    }
    unset($record);
    $files->writeJson($storage, $state);
    backendPair(410);
    readPair($token);

    approvePair('replace');
    $files->writeJson($users, ['users' => [array_replace($accounts[0], ['role' => 'admin']), $accounts[1]]]);
    backendPair(403);
    readPair($token, 401);
    $files->writeJson($users, ['users' => $accounts]);
    approvePair('replace');
    $replacement = backendPair(200);
    readPair($replacement['access_token']);
    $files->writeJson($users, ['users' => [$accounts[0], array_replace($accounts[1], ['role' => 'editor'])]]);
    checkPair($tokens->studioStatus()['binding']['status'] === 'Needs attention', 'Downgrade denies grant');
    backendPair(403, $replacement['connection_id']);
    $files->writeJson($users, ['users' => $accounts]);
    readPair($replacement['access_token'], 401);
    readPair($token);
    approvePair('renew');
    $verification = backendPair(200);
    $files->writeJson($users, ['users' => [$accounts[0], array_replace($accounts[1], ['status' => 'disabled'])]]);
    readPair($verification['access_token'], 401);
    $files->writeJson($users, ['users' => $accounts]);
    checkPair(backendPair(200) === ['status' => 'aborted'], 'Failed verification cannot revive');
    readPair($token);
    $studio = new StudioSimulator('renew', $binding);
    checkPair(pairCall(Pair::DECISION, decisionPair('approve', 'writer'))->status() === 403, 'Ineligible principal');
    $security = $paths->configPath('security.json');
    $files->writeJson($security, ['machine_allowed_scopes' => ['site:read']]);
    readPair($token, 401);
    $files->writeJson($security, []);
    foreach (['replace', 'renew'] as $operation) {
        approvePair($operation);
        $next = backendPair(200);
        readPair($token);
        readPair($next['access_token']);
        backendPair(409, $id);
        backendPair(200, $next['connection_id']);
        readPair($token, 401);
        $token = $next['access_token'];
        $id = $next['connection_id'];
        checkPair(readPair($token)['reporting']['forms']['reason'] === 'sharing_disabled', 'Replacement resets optional sharing');
    }
    (new HealthReports(Config::load($root)))->refresh();
    $snapshot = $paths->dataPath('integrations/studio-health/latest.json');
    $stale = $files->readJson($snapshot);
    $stale['summary']['expires_at'] = '2000-01-01T00:00:00Z';
    $files->writeJson($snapshot, $stale);
    checkPair(readPair($token)['reason'] === 'assessment_stale' && $tokens->studioStatus()['status'] === 'Connected', 'Stale report independent of grant');
    approvePair('renew');
    $pending = backendPair(200);
    approvePair('disconnect');
    checkPair(backendPair(200) === ['status' => 'disconnected'], 'Disconnect returns only status');
    readPair($pending['access_token'], 401);
    readPair($token, 401);
    readPair($manual);
    checkPair($tokens->studioStatus()['status'] === 'Revoked', 'Revoked');
    approvePair('connect');
    $new = backendPair(200);
    readPair($new['access_token']);
    backendPair(200, $new['connection_id']);
    $studio->offline = true;
    $calls = $studio->calls;
    $revoke = ['decision' => 'revoke', 'csrf_token' => fieldPair(pairCall('/admin/connections'), 'csrf_token'), 'current_password' => $pass];
    checkPair(pairCall(Pair::DECISION, $revoke + ['connection_id' => $id])->status() === 409, 'Stale revoke rejected');
    checkPair(pairCall(Pair::DECISION, $revoke + ['connection_id' => $new['connection_id']])->status() === 303 && $calls === $studio->calls, 'Offline revoke');
    readPair($manual);
    checkPair(!$tokens->authenticate($new['access_token']), 'Offline grant retired');
    approvePair('connect');
    $firstPending = backendPair(200);
    $studio->offline = true;
    checkPair(pairCall(Pair::DECISION, $revoke + ['connection_id' => $tokens->studioStatus()['pending']])->status() === 303, 'Offline cancellation of first pending grant');
    checkPair(!$tokens->authenticate($firstPending['access_token'], identityCheck: true), 'Staged credential revoked');
    approvePair('connect');
    $clone = backendPair(200);
    readPair($clone['access_token']);
    backendPair(200, $clone['connection_id']);
    (new HealthIdentity($paths))->initialize(true);
    checkPair($tokens->studioStatus()['status'] === 'Needs attention', 'Clone reset');
    backendPair(409);
    checkPair(pairCall(HealthReports::SUMMARY, headers: ['HTTP_AUTHORIZATION' => 'Bearer ' . $clone['access_token'], 'REMOTE_ADDR' => '192.0.2.48'])->status() === 401, 'Clone credential denied');
    for ($i = 0; $i < 11; ++$i) backendPair($i === 10 ? 429 : 401, override: ['code_verifier' => str_repeat('x', 43)], headers: ['REMOTE_ADDR' => '192.0.2.55']);

} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (is_dir($root)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isDir()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
echo "Studio pairing checks passed\n";
