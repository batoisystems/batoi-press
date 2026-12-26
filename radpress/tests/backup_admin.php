<?php
declare(strict_types=1);

use Batoi\Press\Core\{App, Config, Request, Response};
use Batoi\Press\Security\{Csrf, Session};
use Batoi\Press\Update\BackupService;

require dirname(__DIR__) . '/autoload.php';
foreach (['url', 'esc', 'date'] as $helper) require dirname(__DIR__) . "/helpers/$helper.php";

function backupAdminCheck(bool $success, string $label): void
{
    if (!$success) throw new RuntimeException($label);
}

function backupConfirmation(Response $response): string
{
    backupAdminCheck($response->status() === 200 && preg_match('/name="confirmation" value="([a-f0-9]+)"/', $response->content(), $m) === 1,
        'A review must precede a destructive operation.');
    return $m[1];
}

$root = sys_get_temp_dir() . '/press-admin-backups-' . bin2hex(random_bytes(8));
try {
    foreach (['public_html','radpress/config','radpress/theme/default','radpress/content','radpress/app',
        'radpress/data/backups','radpress/data/cache','radpress/data/log','radpress/data/sessions','radpress/data/tmp'] as $dir) {
        mkdir($root . '/' . $dir, 0700, true);
    }
    $config = $root . '/radpress/config';
    file_put_contents($config . '/paths.json', json_encode([
        'public_root'=>'public_html', 'config'=>'radpress/config', 'content'=>'radpress/content',
        'data'=>'radpress/data', 'theme'=>'radpress/theme', 'app'=>'radpress/app',
    ]));
    file_put_contents($config . '/update.json', '{"current_version":"4.20.0"}');
    file_put_contents($config . '/security.json', '{}');
    file_put_contents($config . '/site.json', '{"name":"Backup test","theme":"default","homepage":"home"}');
    file_put_contents($root . '/radpress/theme/default/theme.json', '{"slug":"default","name":"Test"}');
    file_put_contents($config . '/users.json', json_encode(['users'=>[
        ['role'=>'owner','username'=>'owner'], ['role'=>'admin','username'=>'admin'], ['role'=>'editor','username'=>'editor'],
    ]]));
    file_put_contents($root . '/radpress/autoload.php', '<?php');
    file_put_contents($root . '/public_html/index.php', '<?php');
    file_put_contents($root . '/public_html/admin.php', '<?php');
    $sentinel = $root . '/radpress/content/sample.txt';
    file_put_contents($sentinel, 'original');
    $paths = Config::load($root)->paths();
    $session = new Session('batoi_press_backup_test', $paths->dataPath('sessions'));
    $csrf = (new Csrf($session))->token();
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['REQUEST_URI'] = '/admin/backups';
    $app = new App($root);
    $send = static fn(string $method = 'GET', array $fields = [], array $query = [], string $url = '/admin/backups') =>
        $app->handle(new Request($method, $url, $query, $fields, ['REMOTE_ADDR'=>'127.0.0.1']));
    $post = static fn(string $action, array $fields = []) => $send('POST', $fields + ['action'=>$action, 'csrf_token'=>$csrf]);
    $confirm = static fn(string $nonce) => $post('confirm', ['confirmation'=>$nonce]);

    backupAdminCheck(($send()->headers()['Location'] ?? '') === '/admin/login', 'Login required.');
    $session->set('auth_user', 'editor');
    backupAdminCheck($send()->status() === 403 && $post('create')->status() === 403, 'Editors have no backup access.');
    $session->set('auth_user', 'owner');
    backupAdminCheck($send('DELETE')->status() === 405, 'Unsupported method rejected.');
    backupAdminCheck($send('POST', ['action'=>'create'], ['csrf_token'=>$csrf])->status() === 400, 'No query token for POST.');
    backupAdminCheck($post('policy', ['keep'=>'0','days'=>'10'])->status() === 422, 'Zero retention minimum rejected.');
    backupAdminCheck($post('delete', ['ids'=>['../backup.zip']])->status() === 422, 'No paths as backup IDs.');
    backupAdminCheck($post('verify', ['ids'=>[['invalid']]])->status() === 422, 'Scalar backup ID required.');
    backupAdminCheck($post('delete')->status() === 422 && $confirm('missing')->status() === 409, 'No empty selection or direct confirmation.');
    $page = $send();
    backupAdminCheck(str_contains($page->content(), 'Automatic cleanup off') && str_contains($page->content(), 'Create backup')
        && str_contains($page->content(), 'value="30"') && $page->headers()['Cache-Control'] === 'private, no-store', 'Private opt-in management page.');
    if (!\Batoi\Press\Update\BackupArchive::available()) {
        backupAdminCheck(str_contains($page->content(), 'Enable PHP ZIP'), 'Explain missing ZIP extension.');
        echo "Backup admin checks passed without PHP ZIP.\n";
        return;
    }

    $_SERVER['SCRIPT_NAME'] = '/mounted/index.php';
    $_SERVER['REQUEST_URI'] = '/mounted/admin/backups';
    $service = new BackupService($paths);
    $inventory = static fn() => $service->inventory()['backups'];
    $create = $post('create');
    backupAdminCheck($create->status() === 303 && $create->headers()['Location'] === '/mounted/admin/backups', 'Creation redirects under mount.');
    $first = $inventory()[0];
    $one = ['ids'=>[$first['id']]];
    $page = $send()->content();
    backupAdminCheck(str_contains($page, 'action="/mounted/admin/backups"') && str_contains($page, 'Manual backup created.')
        && str_contains($page, 'Press 4.20.0') && str_contains($page, 'name="action" value="download"'), 'Mounted owner actions and version.');
    backupAdminCheck($post('verify', $one)->status() === 303, 'Verify archive.');
    $download = $post('download', $one);
    backupAdminCheck($download->status() === 200 && $download->headers()['Content-Type'] === 'application/zip'
        && $download->headers()['Content-Length'] === (string)$first['bytes']
        && $download->headers()['Content-Disposition'] === 'attachment; filename="' . $first['name'] . '"'
        && $download->headers()['X-Content-Type-Options'] === 'nosniff'
        && $download->headers()['Cache-Control'] === 'private, no-store' && $download->content() === '', 'Private streamed download.');
    ob_start();
    $download->send();
    $bytes = ob_get_clean();
    backupAdminCheck($bytes === file_get_contents($paths->dataPath('backups/' . $first['name'])), 'Download preserves bytes.');
    unset($download);
    $session->set('auth_user', 'admin');
    $page = $send()->content();
    backupAdminCheck(!str_contains($page, 'value="restore"') && !str_contains($page, 'value="download"')
        && $post('download', $one)->status() === 403 && $post('restore', $one)->status() === 403, 'Owner-only download and restore.');
    backupAdminCheck($post('protect', $one)->status() === 303 && $post('delete', $one)->status() === 409, 'Protected archive blocked.');
    $page = $send('GET', [], ['kind'=>'manual','status'=>'protected'])->content();
    backupAdminCheck(str_contains($page, 'value="unprotect"') && !str_contains($page, 'form="bp-backup-selection"'),
        'Protected items have no bulk checkbox.');
    $page = $send('GET', [], ['q'=>'<b>'])->content();
    backupAdminCheck(str_contains($page, 'value="&lt;b&gt;"') && str_contains($page, 'No matching backups'), 'Escape search terms.');
    backupAdminCheck($post('unprotect', $one)->status() === 303, 'Remove protection.');
    backupAdminCheck($post('policy', ['keep'=>'2','days'=>'45','enabled'=>'1'])->status() === 303
        && str_contains($send()->content(), 'Automatic cleanup on'), 'Explicit policy opt-in.');
    backupAdminCheck($post('policy', ['keep'=>'2','days'=>'30'])->status() === 303, 'Cleanup can be turned off.');
    backupAdminCheck($post('cleanup')->status() === 303 && count($inventory()) === 1,
        'No cleanup confirmation offered for manual-only inventory.');
    backupAdminCheck($post('create')->status() === 303 && $post('create')->status() === 303, 'Two additional manual copies.');
    $others = array_values(array_diff(array_column($inventory(), 'id'), $one['ids']));
    foreach ($others as $id) backupAdminCheck($post('verify', ['ids'=>[$id]])->status() === 303, 'Verify extra backup.');
    backupAdminCheck(count($others) === 2, 'Two unique additional backups.');
    $nonce = backupConfirmation($post('delete', $one));
    backupAdminCheck($post('protect', $one)->status() === 303 && $confirm($nonce)->status() === 409
        && count($inventory()) === 3 && $post('unprotect', $one)->status() === 303, 'Protection after review blocks deletion.');
    $batch = ['ids'=>$others];
    $nonce = backupConfirmation($post('delete', $batch));
    backupAdminCheck(count($inventory()) === 3, 'Preview is read-only.');
    backupAdminCheck($post('cancel', ['confirmation'=>$nonce])->status() === 303 && $confirm($nonce)->status() === 409,
        'Cancellation invalidates the review.');
    $nonce = backupConfirmation($post('delete', $batch));
    backupAdminCheck($post('confirm', $one + ['confirmation'=>$nonce])->status() === 409, 'Cannot swap targets on confirmation.');
    $nonce = backupConfirmation($post('delete', $batch));
    $session->set('auth_user', 'owner');
    backupAdminCheck($confirm($nonce)->status() === 409, 'Reviewer identity must match.');
    $nonce = backupConfirmation($post('delete', $batch));
    backupAdminCheck($confirm($nonce)->status() === 303 && count($inventory()) === 1 && $confirm($nonce)->status() === 409,
        'Bulk removal requires a fresh one-use review.');
    backupAdminCheck($post('delete', $one)->status() === 409, 'Protect last recovery option.');

    file_put_contents($sentinel, 'changed');
    $nonce = backupConfirmation($post('restore', $one));
    $session->set('backup_review', ['expires'=>time()-1] + $session->get('backup_review'));
    backupAdminCheck($confirm($nonce)->status() === 409 && file_get_contents($sentinel) === 'changed',
        'Expired restore reviews do not write site files.');
    if (function_exists('symlink') && @symlink($sentinel, $root . '/public_html/unavailable')) {
        $nonce = backupConfirmation($post('restore', $one));
        backupAdminCheck($confirm($nonce)->status() === 409 && count($inventory()) === 1
            && file_get_contents($sentinel) === 'changed' && !file_exists($paths->dataPath('maintenance.json')),
            'Failure to take a safety backup cancels recovery before replacing any file.');
        unlink($root . '/public_html/unavailable');
    }
    $preview = $post('restore', $one);
    $nonce = backupConfirmation($preview);
    backupAdminCheck(str_contains($preview->content(), 'safety copy') && str_contains($preview->content(), $first['name'])
        && file_get_contents($sentinel) === 'changed', 'Review restore before replacing files.');
    $restored = $confirm($nonce);
    backupAdminCheck($restored->status() === 303 && $restored->headers()['Location'] === '/mounted/admin/updates'
        && file_get_contents($sentinel) === 'original' && in_array('pre_restore', array_column($inventory(), 'kind'), true),
        'Confirmed restore creates a safety backup and returns to Updates.');
    $nonce = backupConfirmation($post('delete', $one));
    backupAdminCheck($confirm($nonce)->status() === 303 && count($inventory()) === 1 && $inventory()[0]['kind'] === 'pre_restore',
        'Single deletion keeps the independent safety backup.');
    $audit = file_get_contents($paths->dataPath('log/audit.jsonl'));
    backupAdminCheck(str_contains($audit, 'backup.delete') && str_contains($audit, 'backup.restore')
        && !str_contains($audit, $csrf) && !str_contains($audit, $nonce), 'Audit must exclude confirmation and CSRF secrets.');

    file_put_contents($paths->dataPath('backups/staff & records.zip'), 'unidentified');
    $page = $send()->content();
    backupAdminCheck(str_contains($page, 'Other ZIP files') && str_contains($page, 'staff &amp; records.zip')
        && substr_count($page, 'name="action" value="verify"') === 1, 'Unknown ZIP files remain outside managed actions.');
    for ($i = 0; $i < 50; $i++) {
        file_put_contents($paths->dataPath(sprintf('backups/batoi-press-backup-20261225-111111-%06x.zip', $i)), $bytes);
    }
    $page = $send()->content();
    backupAdminCheck(substr_count($page, 'name="action" value="verify"') === 50
        && preg_match('/data-bp-list="([a-f0-9]{64})"/', $page, $m), 'Paginate the recognized inventory.');
    $next = new Request('GET', '/admin/backups', ['page'=>'2'], [], ['HTTP_X_PRESS_LIST'=>$m[1]]);
    $fragment = json_decode($app->handle($next)->content(), true);
    backupAdminCheck($fragment['start'] === 50 && $fragment['end'] === 51 && $fragment['next'] === null
        && str_contains($fragment['rows'], 'action="/mounted/admin/backups"')
        && str_contains($fragment['rows'], 'form="bp-backup-selection"')
        && str_contains($fragment['rows'], 'data-bp-column="Backup"'), 'Load More preserves mounted forms and mobile labels.');
    if (function_exists('symlink')) {
        mkdir($root . '/radpress/content/media', 0700, true);
        if (@symlink($sentinel, $root . '/radpress/content/media/linked.txt')) {
            backupAdminCheck($post('create')->status() === 303 && str_contains($send()->content(), 'Linked media omitted (1)')
                && $app->handle($next)->status() === 409, 'Warn about linked media and block stale pagination.');
        }
    }
    echo "Backup admin permissions, mounted forms, paging, streamed ZIP, reviews, deletion and restore passed.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (is_dir($root)) {
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $path) $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        rmdir($root);
    }
}
