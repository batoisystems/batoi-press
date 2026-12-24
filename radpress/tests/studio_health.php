<?php
declare(strict_types=1);

use Batoi\Press\Admin\{ConnectionController, HealthController, HealthEditor};
use Batoi\Press\Application\{ContentMutationException, HealthIdentity, HealthReports, HealthRules};
use Batoi\Press\Core\{App, AuditLog, Config, FileStore, Request, Response};
use Batoi\Press\Security\{AccessTokenRepository, Csrf, Password, Session};

require __DIR__ . '/../autoload.php';
require __DIR__ . '/../helpers/esc.php';
require __DIR__ . '/../helpers/url.php';
require __DIR__ . '/../helpers/date.php';

function healthCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function healthJson(Response $response): array
{
    return json_decode($response->content(), true, 64, JSON_THROW_ON_ERROR);
}

$examples = json_decode(file_get_contents(__DIR__ . '/../docs/examples/studio-health.json'), true, 64, JSON_THROW_ON_ERROR);
healthCheck($examples['complete_summary']['body']['data']['schema_version'] === 1
    && $examples['complete_summary']['body']['data']['rule_version'] === 3
    && $examples['complete_summary']['body']['data']['comparison']['resolved'] === 1
    && strlen($examples['complete_coverage']['body']['data']['assessment_id']) === 32
    && $examples['complete_coverage']['body']['data']['assessment_id'] === $examples['complete_summary']['body']['data']['assessment_id']
    && $examples['complete_coverage']['body']['data']['items'][1]['changes']['resolved'] === ['page:pg_home:local_render:missing_image_alt']
    && $examples['complete_findings']['body']['data']['end'] === true
    && $examples['partial_summary']['body']['data']['state'] === 'partial'
    && $examples['expired_assessment']['status'] === 410 && $examples['unauthorized']['status'] === 401,
    'Studio fixture envelopes match the reporting contract');

$root = sys_get_temp_dir() . '/batoi-press-studio-health-' . bin2hex(random_bytes(6));
$files = new FileStore();
try {
    foreach (['radpress/config', 'radpress/content/media', 'radpress/data/cache', 'radpress/data/sessions', 'radpress/data/tmp', 'radpress/data/log'] as $path) {
        mkdir($root . '/' . $path, 0700, true);
    }
    $theme = realpath(__DIR__ . '/../theme/default');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($theme, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file->getFilename(), '.php') || $file->getFilename() === 'theme.json') {
            $files->write($root . '/radpress/theme/default/' . substr($file->getPathname(), strlen($theme) + 1), file_get_contents($file->getPathname()));
        }
    }
    $password = bin2hex(random_bytes(16));
    $owner = ['role' => 'owner', 'username' => 'owner-health-fixture', 'password_hash' => Password::hash($password)];
    $admin = ['role' => 'admin', 'username' => 'admin-health-fixture'];
    $users = $root . '/radpress/config/users.json';
    $files->writeJson($users, ['users' => [$owner, $admin]]);
    $files->writeJson($root . '/radpress/config/paths.json', ['config' => 'radpress/config', 'content' => 'radpress/content',
        'data' => 'radpress/data', 'theme' => 'radpress/theme', 'public_root' => 'public_html']);
    $settings = $root . '/radpress/config/site.json';
    $site = ['name' => 'Example Press', 'homepage' => 'home', 'theme' => 'default', 'base_url' => 'https://example.org/press',
        'private_config' => 'private-config-sentinel'];
    $files->writeJson($settings, $site);
    $security = $root . '/radpress/config/security.json';
    $files->writeJson($security, ['headers' => ['csp_mode' => 'report-only']]);
    $files->writeJson($root . '/radpress/config/update.json', ['current_version' => '4.11.0']);
    $files->write($root . '/radpress/content/media/test.txt', '0123456789');
    $files->write($root . '/radpress/data/cache/demo.txt', '12345');
    $files->write($root . '/radpress/content/assets/images/2026/example.png', 'abc');
    link($root . '/radpress/content/media/test.txt', $root . '/radpress/data/cache/hard-link');
    symlink($settings, $root . '/radpress/content/media/ignore-link');
    $write = static function (string $type, string $slug, array $meta, string $html = '<p>Saved fixture body.</p>') use ($root, $files): void {
        $directory = $root . '/radpress/content/' . $type . 's/' . $slug;
        $files->writeJson($directory . '/meta.json', $meta + ['slug' => $slug, 'id' => $type . '_' . $slug,
            'status' => 'published', 'title' => $slug, 'seo_description' => 'Synthetic description.']);
        $files->write($directory . '/body.html', $html);
    };
    $write('page', 'home', ['seo_description' => ''], '<h2>Overview</h2><img src="/media/test.png" alt=""><img src="/media/missing-alt.png">');
    $write('page', 'two-headings', ['title' => 'Same title'], '<h1>One</h1><h1>Two</h1>');
    $write('page', 'same-title', ['title' => 'Same title'], '<h1>Another page</h1>');
    $write('page', 'archive-shadow', ['parent_slug' => 'blog']);
    $write('page', 'blog', []);
    $write('page', 'draft-secret', ['status' => 'draft'], '<p>private-body-sentinel.</p>');
    $write('page', 'restricted-secret', ['visibility' => 'private']);
    $write('page', 'expired', ['unpublish_at' => gmdate(DATE_ATOM, time() - 86400)]);
    $write('page', 'future', ['status' => 'scheduled', 'publish_at' => gmdate(DATE_ATOM, time() + 604800)]);
    $write('post', 'published', ['status' => 'scheduled', 'publish_at' => gmdate(DATE_ATOM, time() - 86400), 'post_type' => 'blog']);
    $write('post', 'trash-secret', ['status' => 'trashed', 'post_type' => 'news']);
    for ($index = 1; $index <= 105; ++$index) $write('page', 'extra-' . $index, [], '<h1>Page heading</h1>');
    $inspect = HealthRules::inspect('<main><h2>Overview</h2><img src="decorative" alt=""><img src="unknown"></main>'
        . '<script type="application/ld+json">{"@graph":[{"@type":"Organization"},{"@type":"https://schema.org/WebPage"}]}</script>'
        . '<script type="application/ld+json">{bad}</script>', 'https://example.org/press/');
    healthCheck($inspect['json_ld_invalid'] === 1 && $inspect['json_ld_types'] === ['Organization', 'WebPage']
        && $inspect['images_missing_alt'] === 1, 'structured data and intentional empty alt are distinguished');
    $app = new App($root);
    $api = static function (string $method, string $path, string $token = '', array $query = [], array $server = []) use ($app): Response {
        return $app->handle(new Request($method, $path, $query, [], $server + ['HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.10',
            'HTTP_AUTHORIZATION' => $token === '' ? '' : 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], '{}'));
    };
    $load = static fn (): Config => Config::load($root);
    $reports = static fn (): HealthReports => new HealthReports($load());
    $config = $load();
    $tokenRepo = new AccessTokenRepository($config->paths());
    $csrf = new Csrf(new Session('studio_health_fixture', $config->paths()->dataPath('sessions')));
    $connections = new ConnectionController($config, $tokenRepo, $csrf, new AuditLog($config->paths(), $files), $owner);
    $issued = $connections->issue(new Request('POST', '/admin/connections/issue', [], ['csrf_token' => $csrf->token(),
        'name' => 'Studio reporting', 'profile' => 'reporting', 'scopes' => ['site:write'], 'current_password' => $password,
        'principal' => $admin['username']], ['REMOTE_ADDR' => '127.0.0.9']));
    preg_match('/bp2_[a-f0-9]{24}_[A-Za-z0-9_-]{43}/', $issued->content(), $match);
    $token = $match[0] ?? '';
    $grant = $tokenRepo->authenticate($token);
    healthCheck($grant !== null && $grant['scopes'] === ['health:read'], 'preset issues health only');
    healthCheck(str_contains($connections->index()->content(), 'No authorized read recorded'), 'initial connection state is honest');
    $unavailable = $api('GET', HealthReports::SUMMARY, $token);
    healthCheck($unavailable->status() === 200 && healthJson($unavailable)['data']['reason'] === 'assessment_missing'
        && $unavailable->headers()['Cache-Control'] === 'private, no-store', 'direct scoped discovery without a report');
    healthCheck($tokenRepo->authenticate($token)['last_health_read_at'] !== null, 'successful API read time recorded');
    healthCheck($api('GET', HealthReports::SUMMARY, $token, [], ['HTTP_HOST' => 'sandbox.example.org'])->status() === 421,
        'a different host cannot claim the canonical installation');
    $oldGrant = $tokenRepo->issue('API discovery', ['site:read'], $owner['username'])['token'];
    healthCheck(healthJson($api('GET', '/api/v2', $oldGrant))['data']['links']['health'] === HealthReports::SUMMARY, 'feature advertised in authorized discovery');
    healthCheck($api('GET', HealthReports::SUMMARY, $oldGrant)->status() === 403, 'existing site read scope does not expand');
    healthCheck($api('GET', HealthReports::FINDINGS)->status() === 401, 'missing credentials fail before query parsing');
    healthCheck($api('POST', HealthReports::SUMMARY, $token)->headers()['Allow'] === 'GET', 'health endpoints reject mutations');
    healthCheck($api('GET', HealthReports::SUMMARY, $token, [], ['HTTPS' => 'off'])->status() === 400, 'cleartext rejected');
    foreach (['/api/v2', '/api/v2/site', '/api/v2/pages', '/api/v2/posts', '/api/v2/media', '/api/v2/activity', '/api/v2/public-settings', '/mcp'] as $path) {
        healthCheck($api('GET', $path, $token)->status() === 403, 'reporting cannot access ' . $path);
    }
    healthCheck($api('POST', '/api/v2/pages', $token)->status() === 403, 'reporting cannot mutate documents');
    $controller = new HealthController($config, $admin);
    $badPost = new Request('POST', '/admin/health/refresh', [], ['csrf_token' => 'bad'], []);
    healthCheck($controller->refresh($badPost, $csrf)->status() === 400, 'refresh enforces CSRF');
    healthCheck((new HealthController($config, ['role' => 'editor']))->refresh($badPost, $csrf)->status() === 403, 'refresh enforces role');
    $publicBefore = $api('GET', '/')->content();
    $report = $reports()->refresh();
    healthCheck($report['state'] === 'complete' && $report['content']['eligible'] === 109
        && $report['content']['local_render_evaluated'] === 109, 'known inventory and render coverage above 100: ' . json_encode([$report['state'], $report['content'], $report['homepage']]));
    healthCheck($report['homepage']['in_sitemap'] && $report['homepage']['render']['facts']['h1_count'] === 0
        && $report['homepage']['render']['facts']['h2_present'] && $report['homepage']['render']['facts']['images_missing_alt'] === 1
        && $report['security']['configured_csp_mode'] === 'report-only', 'homepage facts distinguish structural and configured policy observations');
    healthCheck($report['content']['structure']['h1_missing'] === 1 && $report['content']['structure']['h1_multiple'] === 1
        && $report['content']['structure']['h1_single'] === 107, 'structure aggregates cover evaluated renders');
    healthCheck($report['storage']['media']['bytes'] === 13 && $report['cache']['file_count'] === 1, 'bounded disk usage excludes symlinks');
    healthCheck($report['content']['by_code']->title_duplicate === 2 && $report['content']['affected'] < array_sum((array)$report['content']['by_code']), 'duplicates and unique affected records counted correctly');
    healthCheck($api('GET', '/')->content() === $publicBefore, 'refresh preserves published markup');
    healthCheck(str_contains($api('GET', '/sitemap.xml')->content(), '<loc>https://example.org/press/</loc>'), 'sitemap contains home');
    $id = $report['assessment_id'];
    $coverage = healthJson($api('GET', HealthReports::COVERAGE, $token, ['assessment_id' => $id]));
    healthCheck(($coverage['data']['total'] ?? 0) === 110 && $coverage['data']['items'][0]['entity_type'] === 'site'
        && $api('GET', HealthReports::COVERAGE, $oldGrant)->status() === 403
        && $api('POST', HealthReports::COVERAGE, $token)->status() === 405, 'coverage is scoped and read-only');
    healthCheck($report['capabilities']['reporting_version'] === 1 && $report['reporting']['seo']['in_sitemap'] === 109
        && $report['reporting']['analytics']['configured'] === false && $report['reporting']['analytics']['tag_records'] === 0
        && healthJson($api('GET', HealthReports::SUMMARY, $token))['data']['reporting']['forms']['reason'] === 'sharing_disabled'
        && $coverage['data']['items'][1]['public_path'] === '/press/' && $coverage['data']['items'][1]['seo']['in_sitemap']
        && $coverage['data']['items'][1]['aeo']['main_present'], 'Mounted coverage and privacy defaults');
    $all = [];
    $query = ['assessment_id' => $id, 'limit' => '29'];
    do {
        $response = $api('GET', HealthReports::FINDINGS, $token, $query);
        $page = healthJson($response)['data'] ?? [];
        healthCheck($response->status() === 200, 'findings page resolves: ' . $response->content());
        array_push($all, ...$page['items']);
        if ($page['next_cursor'] !== null) $query['cursor'] = $page['next_cursor'];
    } while (!$page['end']);
    healthCheck(count($all) > 100 && count(array_unique(array_column($all, 'key'))) === count($all), 'pagination is stable across >100 findings');
    $first = $reports()->findings(['assessment_id' => $id, 'limit' => 1]);
    healthCheck($api('GET', HealthReports::FINDINGS, $token, ['assessment_id' => $id, 'cursor' => $first['next_cursor'], 'type' => 'post'])->status() === 400, 'cursor tied to filters');
    healthCheck($api('GET', HealthReports::FINDINGS, $token, ['assessment_id' => $id, 'severity' => 'critical'])->status() === 400, 'unsupported filter rejected');
    $byKey = array_column($all, null, 'key');
    healthCheck(isset($byKey['page:page_two-headings:local_render:h1_multiple']) && !isset($byKey['post:post_published:local_render:h1_missing']),
        'multiple H1s flagged and theme-supplied H1 recognized');
    $homeKey = 'page:page_home:local_render:h1_missing';
    healthCheck($byKey[$homeKey]['public_path'] === '/press/' && $byKey[$homeKey]['admin_path'] === '/press/admin/pages/edit/home', 'findings preserve mount');
    healthCheck(isset($report['content']['by_code']->description_duplicate), 'Effective description collisions');
    $redacted = json_encode([$report, $coverage, $all], JSON_THROW_ON_ERROR);
    foreach ([$token, $root, 'draft-secret', 'restricted-secret', '_description_key', '_title_key', 'trash-secret', 'private-config-sentinel', 'private-body-sentinel', $admin['username']] as $private) {
        healthCheck(!str_contains($redacted, $private), 'private report value omitted');
    }
    $healthUi = $controller->index(new Request('GET', '/admin/health', ['code' => 'h1_missing'], [], []), $csrf);
    healthCheck(str_contains($healthUi->content(), 'Refresh assessment') && str_contains($healthUi->content(), 'Edit page'), 'health UI filters and actions');
    healthCheck(substr_count($healthUi->content(), '<meter ') === 4
        && str_contains($healthUi->content(), '109 / 109') && str_contains($healthUi->content(), '0 / 109')
        && preg_match('/<meter\b(?=[^>]*\bmax="109")(?=[^>]*\bvalue="0")/', $healthUi->content()),
        'Content and evidence meters distinguish an observed zero from missing data and retain exact counts');
    healthCheck(str_contains($healthUi->content(), 'data-severity="' . $byKey[$homeKey]['severity'] . '"')
        && !str_contains($healthUi->content(), '<div class="bp-form-actions"></div>'), 'A single findings page shows severity without empty pagination');
    $unfiltered = $controller->index(new Request('GET', '/admin/health', [], [], []), $csrf);
    healthCheck(str_contains($unfiltered->content(), 'Next page'), 'A long findings list remains pageable');
    $public = $files->readJson($root . '/radpress/content/pages/home/meta.json');
    $editor = HealthEditor::fields($config, 'page', $public);
    healthCheck(str_contains($editor['body'], 'Local public rendering') && str_contains($editor['seo'], 'Saved fields'), 'editor source labels and preview');
    rename($root . '/radpress/content/pages/home', $root . '/radpress/content/pages/renamed');
    $write('page', 'renamed', ['id' => 'page_home']);
    $site['homepage'] = 'renamed';
    $files->writeJson($settings, $site);
    healthCheck($api('GET', HealthReports::FINDINGS, $token, ['assessment_id' => $id, 'cursor' => $first['next_cursor']])->status() === 410, 'interrupted pagination expires after rename');
    $new = $reports()->refresh();
    $renamed = $reports()->findings(['assessment_id' => $new['assessment_id'], 'code' => 'h1_missing']);
    healthCheck(in_array($homeKey, array_column($renamed['items'], 'key'), true), 'finding key survives rename');
    $write('page', 'renamed', ['id' => 'page_home', 'status' => 'draft']);
    healthCheck(healthJson($api('GET', HealthReports::SUMMARY, $token))['data']['content'] === null
        && $api('GET', HealthReports::COVERAGE, $token, ['assessment_id' => $new['assessment_id']])->status() === 410
        && $api('GET', HealthReports::FINDINGS, $token, ['assessment_id' => $new['assessment_id']])->status() === 410, 'newly private record invalidates summary and pages');
    $draftHome = $reports()->refresh();
    healthCheck($draftHome['homepage']['state'] === 'unpublished' && $draftHome['homepage']['public_path'] === null
        && $api('GET', '/blog')->status() === 200, 'unpublished home leaves the blog public');
    $site['homepage'] = 'missing';
    $files->writeJson($settings, $site);
    healthCheck($reports()->refresh()['homepage']['state'] === 'missing', 'missing home state');
    $site['maintenance_enabled'] = true;
    $files->writeJson($settings, $site);
    $maintenance = $reports()->refresh();
    healthCheck($maintenance['homepage']['state'] === 'maintenance' && $maintenance['content']['eligible'] === 0
        && $api('GET', HealthReports::SUMMARY, $token)->status() === 200 && $api('GET', '/blog')->status() === 503, 'maintenance split preserves monitoring');
    $maintenanceUi = (new HealthController($load(), $admin))->index(new Request('GET', '/admin/health', [], [], []), $csrf)->content();
    healthCheck(str_contains($maintenanceUi, 'No eligible records') && !str_contains($maintenanceUi, '<meter'),
        'No coverage is implied when maintenance leaves no eligible records');
    $site['maintenance_enabled'] = false;
    $files->writeJson($settings, $site);
    rename($root . '/radpress/data/cache', $root . '/radpress/data/cache-offline');
    $files->write($root . '/radpress/theme/default/layouts/page.php', '<?php throw new RuntimeException("unsafe theme must not execute");');
    for ($index = 106; $index <= 205; ++$index) $write('page', 'extra-' . $index, []);
    $partial = $reports()->refresh();
    healthCheck($partial['state'] === 'partial' && $partial['content']['local_render_evaluated'] === 0
        && $partial['storage']['cache']['state'] === 'unavailable' && $partial['content']['eligible'] > 200
        && $partial['content']['evaluated'] === 200 && $partial['content']['coverage'] < 1, 'modified PHP is skipped and unavailable storage explicit');
    $partialUi = (new HealthController($load(), $admin))->index(new Request('GET', '/admin/health', [], [], []), $csrf)->content();
    healthCheck(str_contains($partialUi, 'Public response checks') && str_contains($partialUi, '0 / ' . $partial['content']['public_response_targets'])
        && str_contains($partialUi, '200 / ' . $partial['content']['eligible']),
        'Pending public responses remain separate from saved content coverage');
    $snapshot = $root . '/radpress/data/integrations/studio-health/latest.json';
    $stale = $files->readJson($snapshot);
    $stale['summary']['expires_at'] = '2000-01-01T00:00:00Z';
    $files->writeJson($snapshot, $stale);
    healthCheck($api('GET', HealthReports::FINDINGS, $token, ['assessment_id' => $partial['assessment_id']])->status() === 410, 'stale assessment returns 410');
    $files->writeJson($users, ['users' => [$owner, array_replace($admin, ['role' => 'editor'])]]);
    healthCheck($api('GET', HealthReports::SUMMARY, $token)->status() === 401, 'downgraded principal denied');
    $files->writeJson($users, ['users' => [$owner, array_replace($admin, ['status' => 'disabled'])]]);
    healthCheck($api('GET', HealthReports::SUMMARY, $token)->status() === 401, 'disabled principal denied');
    $files->writeJson($users, ['users' => [$owner, $admin]]);
    $files->writeJson($security, ['machine_allowed_scopes' => ['site:read']]);
    healthCheck($api('GET', HealthReports::SUMMARY, $token)->status() === 401, 'installation policy enforced on every request');
    $files->writeJson($security, []);
    $exp = $tokenRepo->issue('Expires', ['health:read'], $owner['username']);
    $tokenFile = $config->paths()->dataPath('integrations/access-tokens.json');
    $stored = $files->readJson($tokenFile);
    foreach ($stored['tokens'] as &$item) {
        if ($item['id'] === $exp['access']['id']) $item['expires_at'] = '2000-01-01T00:00:00Z';
    }
    unset($item);
    $files->writeJson($tokenFile, $stored);
    healthCheck($api('GET', HealthReports::SUMMARY, $exp['token'])->status() === 401, 'expired credential denied');
    $rev = $tokenRepo->issue('Revokes', ['health:read'], $owner['username']);
    $tokenRepo->revoke($rev['access']['id']);
    healthCheck($api('GET', HealthReports::SUMMARY, $rev['token'])->status() === 401, 'revoked credential denied');
    // Seed the rolling window once so fixture I/O cannot age out earlier attempts.
    $bucket = $config->paths()->dataPath('tmp/rate/' . hash('sha256', 'machine-token:' . $grant['id']) . '.json');
    $attempts = [];
    $now = time();
    for ($i = 0; $i < 239; ++$i) $attempts[] = ['time' => $now, 'id' => bin2hex(random_bytes(12))];
    $files->writeJson($bucket, $attempts);
    healthCheck($api('GET', HealthReports::SUMMARY, $token)->status() === 200, 'last allowed machine request succeeds');
    healthCheck($api('GET', HealthReports::SUMMARY, $token)->status() === 429, 'machine request budget enforced');
    $before = (new HealthIdentity($config->paths()))->current();
    $backup = (new \Batoi\Press\Update\BackupManager($config->paths()))->create();
    healthCheck($backup['ok'], 'create a normal update backup with the installation UUID');
    $evidence = \Batoi\Press\Application\HealthOperations::collect($config->paths(), time())['backups'];
    healthCheck($evidence['archive_check'] === 'structure_and_manifest' && $evidence['latest_success_at']
        && $evidence['restore_test'] === null && $evidence['provider_backup'] === null, 'Archive metadata is distinct from a restore test');
    $archive = new ZipArchive();
    $archive->open($backup['path']);
    healthCheck($archive->locateName('radpress/data/' . HealthIdentity::STORAGE) !== false
        && $archive->locateName('radpress/data/integrations/access-tokens.json') === false, 'backup preserves identity independently of credentials');
    $archive->close();
    $after = (new HealthIdentity($config->paths()))->initialize(true);
    healthCheck($before !== $after && $api('GET', HealthReports::SUMMARY, $token, [], ['REMOTE_ADDR' => '127.0.0.11'])->status() === 401,
        'clone reset invalidates inherited reporting credentials');
    healthCheck((new \Batoi\Press\Update\RollbackManager($config->paths()))->restore($backup['path'])['ok']
        && (new HealthIdentity($config->paths()))->current() === $after, 'rollback does not resurrect a pre-clone identity');
    $logs = implode('', array_map('file_get_contents', glob($root . '/radpress/data/log/*.jsonl') ?: []));
    healthCheck(str_contains($logs, 'machine.api.health') && !str_contains($logs, $token), 'health requests audited without credentials');
    $due = $controller->refresh(new Request('POST', '/admin/health/refresh', [], ['mode' => 'due', 'csrf_token' => $csrf->token()], []), $csrf);
    healthCheck($due->status() === 200 && isset(healthJson($due)['in_progress']), 'authorized automatic refresh returns progress');
    echo "Studio health reporting checks passed\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $file) {
        if ($file->isLink() || $file->isFile()) unlink($file->getPathname());
        else rmdir($file->getPathname());
    }
    rmdir($root);
}
