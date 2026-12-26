<?php
declare(strict_types=1);

use Batoi\Press\Application\{HealthIdentity, HealthReports};
use Batoi\Press\Core\{App, Config, FileStore, Request};
use Batoi\Press\Security\{AccessTokenRepository, CspManager, CspMigration, CspReports};

require dirname(__DIR__) . '/autoload.php';
foreach (['esc','date','url'] as $helper) require dirname(__DIR__) . '/helpers/' . $helper . '.php';

function governanceCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-governance-' . bin2hex(random_bytes(8));
$files = new FileStore();
try {
    mkdir($root, 0700);
    $config = $root . '/radpress/config/';
    $site = ['name'=>'Test', 'base_url'=>'https://press.example.org/mount', 'theme'=>'default','homepage'=>'home'];
    $users = ['users'=>[['role'=>'owner','username'=>'owner','created_at'=>'2021-01-01T00:00:00Z'],['role'=>'admin','username'=>'admin']]];
    $files->writeJson($config . 'site.json', $site);
    $files->writeJson($config . 'users.json', $users);
    $files->writeJson($config . 'update.json', ['current_version'=>'4.21.0']);
    $files->write($config . 'paths.json', $files->read(dirname(__DIR__) . '/config/paths.json'));
    $files->write($root . '/radpress/security/CspManager.php', '<?php throw new RuntimeException("Unexpected include.");');
    $theme = dirname(__DIR__) . '/theme/default';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($theme, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files->write($root . '/radpress/theme/default/' . substr($file->getPathname(), strlen($theme) + 1), $files->read($file->getPathname()));
    }
    $files->write($root . '/public_html/index.php', '<?php');
    $files->writeJson($root . '/radpress/content/pages/home/meta.json', ['id'=>'pg_123','slug'=>'home','title'=>'Home','status'=>'published']);
    $files->write($root . '/radpress/content/pages/home/body.html', '<p>Synthetic data</p>');
    $security = $config . 'security.json';
    $settings = ['secret'=>'hidden-secret','headers'=>['hsts'=>true]];
    $files->writeJson($security, $settings);
    $migration = static fn () => new CspMigration(Config::inspect($root));
    $assessment = $migration()->assess();
    governanceCheck($assessment['mode'] === 'implicit-report-only' && $assessment['ready'] && !$assessment['managed'], 'Implicit legacy mode.');
    $initial = hash_file('sha256', $security);
    $dry = $migration()->run('migrate', true);
    governanceCheck($dry['ok'] && !$dry['changed'] && $initial === hash_file('sha256', $security) && !is_dir($root . '/radpress/data'),
        'Dry run mutated data or default theme was incompatible. ' . json_encode($dry));
    $cli = static function (int $code, string ...$arguments) use ($root): array {
        $child = proc_open([PHP_BINARY,dirname(__DIR__) . '/security/csp-maintenance.php',...$arguments],
            [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        governanceCheck(proc_close($child) === $code && !str_contains($output, $root) && !str_contains($output, 'hidden-secret')
            && !str_contains($error, $root), 'Unexpected or sensitive CLI output. ' . $arguments[0]);
        return array_map(static fn (string $line) => json_decode($line, true, 12, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", $output)));
    };
    $batch = $cli(3, 'assess', '--root=' . $root, '--root=' . $root . '/absent');
    governanceCheck($batch[0]['ok'] && !$batch[1]['ok'] && !is_dir($root . '/radpress/data'), 'Batch dry run and missing installation.');
    $cli(2, 'migrate', '--dry-run', '--apply', '--root=' . $root);
    $hosting = "Header always set Content-Security-Policy \"default-src 'none'\"\n";
    $files->write($root . '/public_html/.htaccess', $hosting);
    $headers = ["HTTP/2 200","Set-Cookie: hidden-secret", "Content-Security-Policy: script-src 'self'", "Content-Security-Policy: default-src 'none'"];
    $files->write($root . '/private-headers.txt', implode("\r\n", $headers));
    $captured = $cli(1, 'assess', '--root=' . $root, '--headers=' . $root . '/private-headers.txt');
    governanceCheck($captured[0]['assessment']['observed'] === 'enforce', 'CLI detects host enforcement.');
    $report = $migration()->assess($headers);
    governanceCheck($report['apache_rules'] && !$report['ready'] && $report['observed'] === 'enforce'
        && count($report['conflicts']) === 3 && !str_contains(json_encode($report), 'hidden-secret'), 'Hosting conflict detection.');
    $files->writeJson($security, ['headers'=>['content_security_policy'=>"default-src 'none'",'csp_mode'=>'enforce']]);
    $custom = hash_file('sha256', $security);
    governanceCheck($migration()->assess()['custom'] && !$migration()->run('migrate')['ok']
        && $custom === hash_file('sha256', $security), 'Explicit policy preserved.');
    $settings['headers']['csp_mode'] = 'report-only';
    $files->writeJson($security, $settings);
    governanceCheck($migration()->assess()['mode'] === 'report-only', 'Explicit legacy mode.');
    $result = $migration()->run('migrate');
    governanceCheck($result['ok'] && $result['changed'] && $migration()->assess()['rollback'] && $migration()->assess()['managed']
        && !$migration()->run('migrate')['changed'] && file_get_contents($root . '/public_html/.htaccess') === $hosting, 'Repeatable migration.');
    $current = $files->readJson($security);
    $current['headers']['hsts'] = false;
    $files->writeJson($security, $current);
    governanceCheck($migration()->run('restore')['ok'] && $migration()->assess()['mode'] === 'report-only'
        && !$files->readJson($security)['headers']['hsts'] && !$migration()->assess()['rollback'], 'Restore preserved unrelated settings.');
    governanceCheck($cli(0, 'migrate', '--root=' . $root, '--apply')[0]['changed'], 'Reapply via CLI.');
    governanceCheck($cli(0, 'restore', '--root=' . $root, '--apply')[0]['changed'], 'Recover via CLI.');
    governanceCheck($migration()->run('migrate')['ok'], 'Reapply migration.');
    $loaded = Config::load($root);
    $policy = (new CspManager($loaded->paths()))->summary();
    $reports = new CspReports($loaded);
    $app = new App($root);
    $server = ['HTTP_HOST'=>'press.example.org','HTTPS'=>'on','REMOTE_ADDR'=>'192.0.2.2'];
    $report = static function (string $body, int $expected, string $type = 'application/csp-report', array $options = [], string $method = 'POST')
        use ($server, $app, $policy): void {
        $request = new Request($method, '/csp-report', ['revision'=>$policy['revision']], [],
            $options + ['CONTENT_TYPE'=>$type,'REQUEST_URI'=>'/mount/csp-report'] + $server, $body);
        $response = $app->handle($request);
        governanceCheck($response->status() === $expected && $response->content() === '',
            "CSP report returned " . $response->status() . " instead of $expected.");
    };
    $url = $site['base_url'] . '/contact?email=private@example.org#fragment';
    $sample = ['effective-directive'=>'script-src-elem','document-uri'=>$url,'blocked-uri'=>'https://cdn.example.org/private?token=hidden-secret',
        'script-sample'=>'secret-script','original-policy'=>'secret-policy','referrer'=>'secret-page'];
    $body = json_encode(['csp-report'=>$sample]);
    $report($body, 405, method:'GET');
    $report($body, 415, 'text/plain');
    $report($body, 403, options:['HTTP_SEC_FETCH_SITE'=>'cross-site']);
    $report(str_repeat('a', 16385), 413);
    $report('{', 400);
    $report(json_encode(['csp-report'=>['effective-directive'=>['script-src']] + $sample]), 400);
    $report(json_encode(['csp-report'=>['document-uri'=>'https://press.example.org/mount2/subject'] + $sample]), 400);
    $report($body, 204);
    $report(json_encode([['type'=>'csp-violation','url'=>$url,'body'=>['effectiveDirective'=>'script-src-elem',
        'blockedURL'=>'https://cdn.example.org/other']]]), 204, 'application/reports+json');
    $rows = $reports->recent();
    governanceCheck(count($rows) === 1 && $rows[0]['count'] === 2 && $rows[0]['origin'] === 'https://cdn.example.org'
        && $rows[0]['revision'] === $policy['revision'] && $rows[0]['theme'] === 'default', 'Reports grouped and attributed.');
    $report(json_encode(['csp-report'=>['blocked-uri'=>'https://owner:secret@origin.example.org/'] + $sample]), 204);
    governanceCheck($reports->recent()[0]['origin'] === 'other', 'Credentials stripped.');
    $storage = $loaded->paths()->dataPath('security/csp-reports.json');
    $raw = $files->read($storage);
    foreach (['private','secret','cookie','192.0.2.2','email','contact','@','fragment','script-sample'] as $unsafe) {
        governanceCheck(!str_contains($raw, $unsafe), 'Sensitive field retained.');
    }
    $rate = 0;
    do {
        $response = $reports->handle(new Request('POST','/csp-report',[],[], $server + ['CONTENT_TYPE'=>'application/csp-report'], $body));
        ++$rate;
    } while ($response->status() === 204 && $rate < 52);
    governanceCheck($response->status() === 429 && $rate <= 49, 'Rate cap including a possible minute rollover.');
    $health = new HealthReports($loaded);
    $health->refresh();
    $evidence = $health->summary(true)['reporting']['security']['csp'] ?? [];
    governanceCheck(($evidence['blocked_by_category']['script'] ?? 0) >= 3 && $evidence['external_mode'] === 'unknown'
        && !str_contains(json_encode($evidence), 'cdn.example.org')
        && !isset($health->summary(false)['reporting']['security']['csp']), 'Consent and safe reporting.');
    $state = $files->readJson($storage);
    foreach ($state['groups'] as &$group) $group['first_at'] = '2000-01-01T00:00:00Z';
    unset($group);
    $files->writeJson($storage, $state);
    governanceCheck(!$reports->recent(), 'Retention window.');
    $tokens = new AccessTokenRepository($loaded->paths());
    $expiry = new DateTimeImmutable('+1 day');
    foreach ([[['csp:manage','health:read'],'owner',$expiry],[['csp:manage','backup:manage'],'owner',$expiry],
              [['csp:manage'],'admin',$expiry],[['csp:manage'],'owner',null]] as [$scopes,$owner,$end]) {
        try {
            $tokens->issue('Reject', $scopes, $owner, $end);
            throw new RuntimeException('Incompatible scope or principal issued.');
        } catch (InvalidArgumentException) {}
    }
    $api = static function (string $path, string $token, int $status, string $body = '{}', array $options = [], string $method = 'POST')
        use ($app, $server, $root): void {
        $request = new Request($method, $path, [], [], $options + $server + ['CONTENT_TYPE'=>'application/json',
            'REQUEST_URI'=>'/mount' . $path,'HTTP_AUTHORIZATION'=>'Bearer ' . $token], $body);
        $response = $app->handle($request);
        governanceCheck($response->status() === $status && !str_contains($response->content(), 'hidden-secret')
            && !str_contains($response->content(), $root) && ($response->headers()['Cache-Control'] ?? '') === 'private, no-store',
            "CSP request $path returned " . $response->status() . " instead of $status.");
    };
    $access = $tokens->issue('Maintenance',['csp:manage'],'owner',$expiry);
    $token = $access['token'];
    $validate = '/api/v2/csp/validate';
    $api($validate, '', 401);
    $api($validate, $tokens->issue('Read',['health:read'],'owner',$expiry)['token'], 403);
    $api($validate, $token, 421, options:['REQUEST_URI'=>'/other' . $validate]);
    $api($validate, $token, 400, options:['HTTPS'=>'off']);
    $api($validate, $token, 400, '{"approve":true}');
    $api($validate, $token, 405, method:'GET');
    $api('/api/v2/csp/migrate', $token, 404);
    $api('/api/v2/health', $token, 403, method:'GET');
    $api('/api/v2/csp/rebuild', $token, 200);
    $api($validate, $token, 200);
    (new HealthIdentity($loaded->paths()))->initialize(true);
    $api($validate, $token, 401);
    echo "CSP migration, recovery, reporting privacy, consent, identity and maintenance checks passed.\n";
} finally {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $node) {
        $node->isFile() || $node->isLink() ? unlink($node->getPathname()) : rmdir($node->getPathname());
    }
    rmdir($root);
}
