<?php
declare(strict_types=1);

use Batoi\Press\Application\{ContentMutationException, HealthReports};
use Batoi\Press\Core\{App, Config, FileStore, Request};

require __DIR__ . '/../autoload.php';
require __DIR__ . '/../helpers/esc.php';
require __DIR__ . '/../helpers/url.php';
require __DIR__ . '/../helpers/date.php';

function checkRefresh(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/press-refresh-' . bin2hex(random_bytes(8));
$files = new FileStore();
try {
    foreach (['config', 'content/media', 'data/cache', 'data/log', 'data/tmp', 'data/sessions'] as $dir) {
        mkdir($root . '/radpress/' . $dir, 0700, true);
    }
    $default = realpath(__DIR__ . '/../theme/default');
    $brand = $root . '/radpress/theme/brand';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($default, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' || $file->getFilename() === 'theme.json') {
            $files->write($brand . '/' . substr($file->getPathname(), strlen($default) + 1), file_get_contents($file->getPathname()));
        }
    }
    $files->writeJson($brand . '/theme.json', ['name' => 'Brand', 'slug' => 'brand'] + $files->readJson($brand . '/theme.json'));
    $files->writeJson($root . '/radpress/config/paths.json', ['config' => 'radpress/config', 'content' => 'radpress/content',
        'data' => 'radpress/data', 'theme' => 'radpress/theme', 'public_root' => 'public_html']);
    $settings = $root . '/radpress/config/site.json';
    $site = ['name' => 'Example Press', 'homepage' => 'home', 'theme' => 'brand', 'base_url' => 'https://example.org/press'];
    $files->writeJson($settings, $site);
    $files->writeJson($root . '/radpress/config/security.json', ['headers' => ['csp_mode' => 'report-only']]);
    $files->writeJson($root . '/radpress/config/update.json', ['current_version' => '4.11.0']);
    $write = static function (string $slug, string $body, array $meta = [], string $type = 'page') use ($root, $files): void {
        $dir = $root . '/radpress/content/' . $type . 's/' . $slug;
        $files->writeJson($dir . '/meta.json', $meta + ['slug' => $slug, 'id' => 'id_' . $slug, 'title' => $slug,
            'status' => 'published', 'post_type' => 'blog', 'seo_description' => 'Description ' . $slug]);
        $files->write($dir . '/body.html', $body);
    };
    $reports = static fn () => new HealthReports(Config::load($root));
    $write('home', '<h1>Double</h1><h1>Heading</h1>');
    $write('withdrawn', '<p>No heading</p>');
    $first = $reports()->refresh(true);
    checkRefresh($first['state'] === 'complete' && $first['homepage']['render']['method'] === 'verified_theme'
        && $first['comparison']['reason'] === 'no_comparable_assessment', 'A rebranded copy uses verified templates');
    checkRefresh($reports()->refresh(true)['assessment_id'] === $first['assessment_id'], 'Due checks skip fresh snapshots');
    $directory = $root . '/radpress/data/integrations/studio-health/';
    $snapshot = $files->readJson($directory . 'latest.json');
    $snapshot['summary']['refresh_after'] = gmdate(DATE_ATOM, time() - 1);
    $files->writeJson($directory . 'latest.json', $snapshot);
    $due = $reports()->refresh(true);
    checkRefresh($due['assessment_id'] !== $first['assessment_id'] && $due['comparison']['persistent'] > 0,
        'The automatic refresh interval is enforced');
    $files->writeJson($settings, ['maintenance_enabled' => true] + $site);
    checkRefresh($reports()->refresh(true)['comparison']['reason'] === 'maintenance', 'Maintenance preserves the previous baseline');
    $files->writeJson($settings, $site);
    $write('home', '<h1>Heading</h1>');
    $write('withdrawn', '<p>No heading</p>', ['status' => 'draft']);
    $second = $reports()->refresh(true);
    $coverage = $reports()->coverage(['assessment_id' => $second['assessment_id']]);
    checkRefresh($second['comparison']['baseline_assessment_id'] === $due['assessment_id']
        && $second['comparison']['out_of_scope'] >= 1 && $second['comparison']['resolved'] === 1
        && !str_contains(json_encode($coverage), 'withdrawn')
        && $coverage['items'][1]['changes']['resolved'] === ['page:id_home:local_render:h1_multiple'],
        'A fix is confirmed on a still-public record, while withdrawn records remain private');
    $layout = $brand . '/layouts/page.php';
    $original = file_get_contents($layout);
    $files->write($layout, '<h1>Custom heading sentinel</h1>');
    checkRefresh($reports()->summary()['reason'] === 'assessment_changed', 'Same-slug template edits invalidate reports');
    $partial = $reports()->refresh(true);
    checkRefresh($partial['content']['reason'] === 'awaiting_public_response' && $partial['comparison']['state'] === 'unavailable',
        'Arbitrary custom templates are never rendered by the scanner');
    $visit = static fn (array $extra = [], array $query = []) => (new App($root))->handle(new Request('GET', '/', $query, [],
        $extra + ['HTTPS' => 'on', 'HTTP_HOST' => 'example.org', 'REQUEST_URI' => '/press/', 'SCRIPT_NAME' => '/press/index.php']));
    $visit(['HTTP_COOKIE' => 'session=private']);
    $visit(['HTTP_AUTHORIZATION' => 'Bearer private']);
    $visit([], ['preview' => '1']);
    $visit(['HTTP_HOST' => 'mirror.example.org']);
    checkRefresh(!is_file($directory . 'sample-0.json'), 'Private, preview and alternate-origin requests are excluded');
    $public = $visit();
    checkRefresh($public->status() === 200 && str_contains($public->content(), 'Custom heading sentinel')
        && is_file($directory . 'sample-0.json'), 'Canonical anonymous traffic supplies rendering evidence');
    $sample = file_get_contents($directory . 'sample-0.json');
    checkRefresh(!str_contains($sample, 'sentinel') && !str_contains($sample, 'example.org'), 'Only structural facts are retained');
    $complete = $reports()->refresh(true);
    checkRefresh($complete['state'] === 'complete' && $complete['content']['public_response_evaluated'] === 1
        && $complete['homepage']['render']['method'] === 'public_response'
        && $complete['comparison']['baseline_assessment_id'] === $second['assessment_id'], 'New evidence advances a partial assessment');
    $sampleRow = $reports()->coverage(['assessment_id'=>$complete['assessment_id']])['items'][1];
    checkRefresh($sampleRow['evaluation'] === 'public_response' && $sampleRow['observed_at'] && $sampleRow['seo']['in_sitemap'], 'Anonymous observation attribution');
    $expired = json_decode($sample, true);
    $expired['at'] = time() - 43201;
    $files->writeJson($directory . 'sample-0.json', $expired);
    checkRefresh($reports()->refresh()['content']['public_response_evaluated'] === 0, 'Expired samples are not reused');
    $visit();
    $write('home', '<h1>Changed</h1>');
    checkRefresh($reports()->refresh(true)['content']['public_response_evaluated'] === 0, 'Old observations cannot survive an edit');
    $files->write($layout, $original);

    for ($i = 1; $i <= 800; ++$i) {
        $write('item-' . $i, '<h1>Item</h1>', in_array($i, [1, 800], true) ? ['title' => 'Repeated', 'seo_description' => 'Duplicate effective summary'] : [], $i > 400 ? 'post' : 'page');
    }
    $batch = $reports()->refresh(true);
    checkRefresh($batch['in_progress'] && $batch['content']['eligible'] === 801 && $batch['content']['evaluated'] <= 200
        && $batch['comparison']['state'] === 'unavailable', 'Large sites use bounded resumable batches');
    $write('home', '<p>Changed during scan</p>');
    $next = $reports()->refresh(true);
    checkRefresh($next['content']['evaluated'] <= 200 && $next['homepage']['render']['facts']['h1_count'] === 0,
        'Edits restart rather than mix generations');
    for ($i = 0; $next['in_progress'] && $i < 20; ++$i) {
        $before = $next['content']['evaluated'];
        $next = $reports()->refresh(true);
        checkRefresh($next['content']['evaluated'] > $before && $next['content']['evaluated'] <= $before + 200,
            'Each tick advances the assessment');
    }
    checkRefresh($next['state'] === 'complete' && $next['content']['local_render_evaluated'] === 801
        && $next['content']['by_code']->description_duplicate === 2 && $next['content']['by_code']->title_duplicate === 2 && $next['comparison']['new'] >= 3,
        'Cross-batch titles and new findings are included');
    $query = ['assessment_id' => $next['assessment_id'], 'limit' => '100'];
    $rows = [];
    do {
        $page = $reports()->coverage($query);
        foreach ($page['items'] as $row) $rows[$row['entity_type'] . ':' . $row['entity_id']] = true;
        $query['cursor'] = $page['next_cursor'];
        if (count($rows) === 100) {
            try {
                $reports()->findings($query);
                throw new RuntimeException('Cursor accepted on wrong resource');
            } catch (ContentMutationException $error) {
                checkRefresh($error->httpStatus() === 400 && $error->errorCode() === 'invalid_cursor', 'Wrong resource rejected');
            }
        }
    } while (!$page['end']);
    checkRefresh(count($rows) === 802, 'Pagination includes healthy entities once');
    echo "Health refresh, custom theme, comparison and large-site checks passed\n";
} finally {
    $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($tree as $file) {
        if ($file->isFile() || $file->isLink()) unlink($file->getPathname());
        else rmdir($file->getPathname());
    }
    rmdir($root);
}
