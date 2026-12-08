<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/autoload.php';

use Batoi\Press\Application\ThemeDeployment;
use Batoi\Press\Core\{AuditLog, Config, FileStore};

try {
    $config = Config::load(dirname(__DIR__, 2));
    $deployment = new ThemeDeployment($config);
    $command = $argv[1] ?? '';
    $result = match ([$command, $argc]) {
        ['prepare', 5], ['prepare', 6] => ['prepared' => $deployment->prepare($argv[2], $argv[3], array_slice($argv, 4))],
        ['stage', 4] => ['staged' => $deployment->stage($argv[2], $argv[3])],
        ['activate', 3] => $deployment->activate($argv[2]),
        ['rollback', 3] => $deployment->rollback($argv[2]),
        ['sign-native', 5] => $deployment->signNative($argv[2], $argv[3], $argv[4]),
        default => throw new InvalidArgumentException("Usage: php radpress/updates/deploy-theme.php prepare NEW_SLUG OUTPUT.zip DRAFT.json [DRAFT.json]\n       php radpress/updates/deploy-theme.php stage ZIP ENVELOPE.json\n       php radpress/updates/deploy-theme.php activate SLUG\n       php radpress/updates/deploy-theme.php rollback SLUG\n       php radpress/updates/deploy-theme.php sign-native ZIP KEY_ID OFFLINE_SEED_FILE"),
    };
    if (isset($result['staged'])) {
        $route = '/admin/themes/preview/' . rawurlencode($result['staged']) . '?layout=home';
        $base = parse_url((string)($config->site()['base_url'] ?? ''));
        $result['preview_path'] = rtrim((string)($base['path'] ?? ''), '/') . $route;
    }
    if (isset($result['staged']) || ($result['changed'] ?? false) === true) {
        try {
            (new AuditLog($config->paths(), new FileStore()))->record(
                'theme-cli', 'theme.deployment.' . $command, $result['staged'] ?? $argv[2],
                details: array_intersect_key($result, ['active' => true, 'previous' => true])
            );
        } catch (RuntimeException) {
            fwrite(STDERR, "Theme operation succeeded. The audit entry could not be recorded.\n");
        }
    }
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
