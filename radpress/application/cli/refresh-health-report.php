<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 3);
require $root . '/radpress/autoload.php';
require $root . '/radpress/helpers/url.php';
require $root . '/radpress/helpers/esc.php';
require $root . '/radpress/helpers/date.php';
try {
    $config = \Batoi\Press\Core\Config::load($root);
    if ($argc === 2 && $argv[1] === '--clone-reset') {
        $identity = new \Batoi\Press\Application\HealthIdentity($config->paths());
        $identity->initialize(true);
        echo "Installation identity changed. Refresh Health and issue a new reporting token.\n";
    } elseif ($argc === 1 || ($argc === 2 && $argv[1] === '--due')) {
        $summary = (new \Batoi\Press\Application\HealthReports($config))->refresh($argc === 2);
        echo 'Health assessment ' . $summary['assessment_id'] . ' · ' . $summary['state']
            . ($summary['in_progress'] ? ' · more batches pending' : '') . PHP_EOL;
    } else {
        fwrite(STDERR, "Usage: php radpress/application/cli/refresh-health-report.php [--due|--clone-reset]\n");
        exit(2);
    }
} catch (\Throwable) {
    fwrite(STDERR, "Health reporting failed. Check storage permissions and retry when the installation is idle.\n");
    exit(1);
}
