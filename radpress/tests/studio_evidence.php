<?php
declare(strict_types=1);

use Batoi\Press\Application\{HealthComparison, HealthOperations, HealthReports, HealthRules, HealthSamples};
use Batoi\Press\Core\{Config, FileStore, Request, Response};

require __DIR__ . '/../autoload.php';
require __DIR__ . '/../helpers/esc.php';
require __DIR__ . '/../helpers/url.php';
require __DIR__ . '/../helpers/date.php';

function evidenceCheck(bool $pass, string $message): void
{
    if (!$pass) throw new RuntimeException($message);
}

$ld = static fn (string $body) => '<script type="application/ld+json">' . $body . '</script>';
$graph = $ld(<<<'JSON'
{"@graph":[
 {"@type":["Article","Article"],"headline":"Example","author":{"name":"private-sentinel"},"datePublished":"2024-02-29","dateModified":"2025-04-05T12:00:00Z"},
 {"@type":"https://schema.org/Organization","name":"Example","url":"https://example.org/"},
 {"@type":"FAQPage","mainEntity":[{"@type":"Question","name":"Example?","acceptedAnswer":{"@type":"Answer","text":"Yes"}}]},
 {"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"item":"/","name":"Home"},{"@type":"ListItem","position":2,"name":"Here"}]}
]}
JSON);
$tag = '<script src="https://www.googletagmanager.com/gtag/js?id=G-TEST1234"></script>';
$markup = '<html><head><meta name="robots" content="noindex,nofollow">' . $graph . $tag . '</head>'
    . '<body><main><h1>Sample</h1><details><summary>Why?</summary>Because.</details></main></body></html>';
$facts = HealthRules::inspect($markup, 'https://example.org/');
evidenceCheck($facts['robots'] === 'noindex' && $facts['nofollow'] && $facts['schema_state'] === 'complete'
    && count($facts['checks']) === 4 && array_sum(array_column($facts['checks'], 'evaluated')) === 4
    && $facts['tag_output'] && $facts['qa_pairs'] === 1 && $facts['qa_details'] === 1
    && $facts['author'] && $facts['published'] && $facts['modified'], 'Supported graph, visible details and tag loader');
evidenceCheck(!preg_match('/TEST1234|sentinel|example\.org/', json_encode($facts)), 'No identifiers, URLs or author names');
evidenceCheck(HealthRules::inspect($markup, '', false, 'index')['robots'] === 'conflict'
    && HealthRules::inspect('', '', false, 'googlebot: noindex')['robots'] === 'unspecified', 'Only global indexing intent');
foreach (['missing'=>'', 'malformed'=>$ld('null'), 'unsupported'=>$ld('{"@type":"WebSite"}'),
    'incomplete'=>$ld('[{"@type":"BlogPosting","datePublished":"2025-02-29"},{"@type":"FAQPage","mainEntity":[null]},{"@type":"BreadcrumbList"},{"@type":"Organization"}]')] as $state => $html) {
    $result = HealthRules::inspect($html, '');
    evidenceCheck($result['schema_state'] === $state && !$result['published'], 'Distinguish ' . $state);
    if ($state === 'incomplete') evidenceCheck(HealthRules::renderIssues($result)['schema_fields'] === [4,0], 'Incomplete typed nodes');
}
$fixture = ['summary'=>['installation_id'=>'same','base_url'=>'https://example.org','state'=>'complete',
    'maintenance'=>false,'assessment_id'=>'old','rule_version'=>2], 'population'=>[], 'findings'=>[]];
HealthComparison::attach($fixture, null);
$new = $fixture;
$new['summary']['rule_version'] = 3;
HealthComparison::attach($new, $fixture);
evidenceCheck($new['summary']['comparison']['reason'] === 'no_comparable_assessment', 'No resolution across rules');

$root = sys_get_temp_dir() . '/press-evidence-' . bin2hex(random_bytes(8));
$files = new FileStore();
try {
    foreach (['config','content/media','data/cache','data/log','data/tmp','data/sessions','theme/custom'] as $dir) {
        mkdir($root . '/radpress/' . $dir, 0700, true);
    }
    $files->writeJson($root . '/radpress/config/paths.json', ['config'=>'radpress/config','content'=>'radpress/content',
        'data'=>'radpress/data','theme'=>'radpress/theme','public_root'=>'public_html']);
    $files->writeJson($root . '/radpress/config/site.json', ['name'=>'Example','base_url'=>'https://example.org',
        'theme'=>'custom','homepage'=>'home']);
    $files->writeJson($root . '/radpress/theme/custom/theme.json', ['name'=>'Custom','slug'=>'custom']);
    $files->writeJson($root . '/radpress/config/integrations.json', ['analytics_measurement_id'=>'G-TEST1234']);
    $config = Config::load($root);
    $paths = $config->paths();
    $reports = new HealthReports($config);
    $empty = $reports->refresh();
    evidenceCheck($empty['reporting']['aeo']['state'] === 'inapplicable' && $empty['reporting']['aeo']['qa_records'] === null,
        'No pages means no denominator');
    $files->writeJson($paths->contentPath('pages/home/meta.json'), ['slug'=>'home','title'=>'Home','status'=>'published','id'=>'p_home']);
    $files->write($paths->contentPath('pages/home/body.html'), '<p>Page</p>');
    $before = $reports->refresh();
    evidenceCheck($before['reporting']['analytics']['configured'] && $before['reporting']['analytics']['tag_records'] === null,
        'Configuration cannot prove output');
    HealthSamples::observe($config, new Request('GET', '/', [], [], ['HTTPS'=>'on','HTTP_HOST'=>'example.org','REQUEST_URI'=>'/']),
        Response::html($markup));
    $after = $reports->refresh();
    $query = ['assessment_id'=>$after['assessment_id']];
    $codes = array_column($reports->findings($query)['items'], 'code');
    $row = $reports->coverage($query)['items'][1];
    evidenceCheck($row['public_path'] === '/' && $row['evaluation'] === 'public_response'
        && $after['reporting']['seo']['noindex'] === 1 && $after['reporting']['analytics']['tag_records'] === 1
        && $after['reporting']['analytics']['delivery'] === null && $row['aeo']['qa_pairs'] === 1
        && in_array('sitemap_noindex', $codes, true) && !array_intersect(['description_missing','missing_seo_description','canonical_missing'], $codes),
        'Root sample respects intentional exclusion and flags sitemap conflict');
    evidenceCheck(!preg_match('/sentinel|TEST1234|googletagmanager|_description_key|_title_key/', json_encode([$after,$row])), 'Safe export');
    $files->writeJson($root . '/radpress/config/integrations.json', []);
    evidenceCheck((new HealthReports(Config::load($root)))->summary()['state'] === 'unavailable', 'Analytics changes invalidate evidence');

    $files->writeJson($paths->contentPath('pages/home/meta.json'), ['slug'=>'home','title'=>'Home','status'=>'published',
        'id'=>'p_home','visibility'=>'private']);
    $withdrawn = (new HealthReports(Config::load($root)))->refresh();
    evidenceCheck($withdrawn['homepage']['public_path'] === null && $withdrawn['content']['eligible'] === 0
        && !str_contains(json_encode($withdrawn), 'p_home'), 'Restricted home leaves reporting scope');
    $now = strtotime('2026-06-16T18:00:00Z');
    $event = static fn ($date, $action, $target) => json_encode(['time'=>$date . 'T02:00:00Z','action'=>$action,
        'target'=>$target,'user'=>'private-sentinel','ip'=>'192.0.2.1']) . "\n";
    $files->write($paths->dataPath('log/audit.jsonl'), str_repeat('x', 1048577) . "\n"
        . $event('2026-06-12','admin.view','/') . $event('2026-06-13','auth.login_failed','credentials')
        . $event('2026-06-13','auth.mfa_failed','rate_limit') . $event('2026-06-13','update.applied','version')
        . $event('2026-06-13','update.apply_failed','version') . $event('2026-06-16','auth.login_failed','credentials'));
    $files->write($paths->dataPath('backups/batoi-press-backup-20260615-000000-abcdef.zip'), 'invalid');
    $files->writeJson($paths->dataPath('integrations/studio-health/form-counts.json'), ['since'=>$now - 33 * 86400,
        'days'=>['2026-06-14'=>['accepted'=>2,'sent'=>1], '2026-06-15'=>['failed'=>1]]]);
    $ops = HealthOperations::collect($paths, $now);
    evidenceCheck($ops['security']['reason'] === 'audit_truncated' && count($ops['security']['daily']) === 3
        && array_values($ops['security']['daily'][0]) === ['2026-06-13',1,1,1,1]
        && !preg_match('/sentinel|192\.0\.2|abcdef/', json_encode($ops)), 'Bounded retained events only');
    evidenceCheck($ops['forms']['state'] === 'complete' && count($ops['forms']['daily']) === 31
        && $ops['forms']['daily'][29]['accepted'] === 2 && $ops['forms']['daily'][30]['failed'] === 1
        && $ops['forms']['daily'][30]['accepted'] === 0, 'UTC acceptance and transport days differ');
    evidenceCheck($ops['backups']['reason'] === 'archive_unverified' && $ops['backups']['latest_success_at'] === null
        && $ops['backups']['restore_test'] === null, 'An archive filename cannot establish success');
    $files->write($paths->dataPath('log/audit.jsonl'), "\n" . $event('2026-06-16','admin.view','/'));
    $recent = HealthOperations::collect($paths, $now)['security'];
    evidenceCheck($recent['reason'] === 'short_history' && $recent['daily'] === null, 'Blank lines are not lost history');
    $files->write($paths->dataPath('log/audit.jsonl'), "\n");
    evidenceCheck(HealthOperations::collect($paths, $now)['security']['reason'] === 'no_audit_history', 'Blank log has no measurements');
    echo "Professional reporting evidence checks passed\n";
} finally {
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($tree as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($root);
}
