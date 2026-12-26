<?php
declare(strict_types=1);

use Batoi\Press\Core\{AuditLog, Config, FileStore};
use Batoi\Press\Security\CspMigration;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/autoload.php';
ini_set('display_errors', '0');
umask(0077);

function cspUsage(): never
{
    fwrite(STDERR, "Usage: php radpress/security/csp-maintenance.php assess|validate|rebuild|migrate|restore [--root=DIR ...] [--headers=FILE] [--dry-run|--apply]\n");
    exit(2);
}

$action = $argv[1] ?? '';
if (!in_array($action, ['assess','validate','rebuild','migrate','restore'], true)) cspUsage();
$roots = [];
$headers = null;
$dryRun = null;
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--root=') && strlen($arg) > 7) $roots[] = substr($arg, 7);
    elseif ($headers === null && str_starts_with($arg, '--headers=')) {
        $file = realpath(substr($arg, 10));
        if (!$file || !is_file($file) || filesize($file) > 65536 || !is_readable($file)) cspUsage();
        $raw = file_get_contents($file, false, null, 0, 65537);
        if (!$raw || strlen($raw) > 65536) cspUsage();
        $headers = preg_split('/\r?\n/', $raw);
    } elseif ($dryRun === null && in_array($arg, ['--apply','--dry-run'], true)) $dryRun = $arg === '--dry-run';
    else cspUsage();
}
if ($headers !== null && count($roots) > 1) cspUsage();
if ($action === 'assess' && $dryRun === false) cspUsage();
$dryRun ??= true;
$roots = $roots ?: [dirname(__DIR__, 2)];
$exit = 0;
foreach ($roots as $i => $dir) {
    $result = ['installation'=>$i + 1,'action'=>$action,'dry_run'=>$dryRun];
    try {
        $root = realpath($dir);
        if (!$root || !is_file($root . '/radpress/config/paths.json') || !is_file($root . '/radpress/config/site.json')
            || !is_file($root . '/radpress/security/CspManager.php')) throw new RuntimeException();
        // Always use this installation's trusted maintenance code. Never include PHP from a supplied directory.
        $config = Config::inspect($root);
        $migration = new CspMigration($config);
        $status = $migration->assess($headers);
        $result += ['assessment'=>$status] + $migration->run($action, $dryRun);
        if (!$dryRun && CspMigration::privateData($config->paths())) {
            (new AuditLog($config->paths(), new FileStore()))->record('cli', 'security.csp.' . $action, 'csp', '',
                $result['ok'] ? 'success' : 'failed', ['changed'=>$result['changed']]);
        }
        if (!$result['ok'] || ($action === 'assess' && (!$status['ready'] || !$result['compatible']))) $exit = max($exit, 1);
    } catch (Throwable) {
        $result = ['ok'=>false, 'error'=>'Unable to inspect or maintain this installation. Check the release, storage permissions and audit log.'] + $result;
        $exit = 3;
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
exit($exit);
