<?php
declare(strict_types=1);
require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/helpers/esc.php';
require dirname(__DIR__) . '/helpers/url.php';

use Batoi\Press\Application\ContactController;
use Batoi\Press\Application\Recaptcha;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\Request;

$root = sys_get_temp_dir() . '/press-contact-security-' . bin2hex(random_bytes(6));
$files = new FileStore();
try {
    $files->writeJson($root . '/radpress/config/paths.json', ['config' => 'radpress/config', 'data' => 'radpress/data', 'content' => 'radpress/content']);
    $controller = new ContactController(Config::load($root));
    $verify = new ReflectionMethod(ContactController::class, 'verifyRecaptcha');
    foreach ([
        [[], '', true],
        [['recaptcha_custom_theme' => true], '', true],
        [['recaptcha_custom_theme' => true, 'recaptcha_site_key' => 'configured'], '', false],
        [['recaptcha_site_key' => 'configured'], '', false],
        [['recaptcha_secret_key' => 'invalid'], '', false],
        [['recaptcha_secret_key' => 'invalid'], 'fake-token', false],
    ] as [$config, $token, $expected]) {
        if ($verify->invoke($controller, $token, '127.0.0.1', $config, 'contact') !== $expected) throw new RuntimeException('CAPTCHA configuration did not fail closed');
    }
    $legacyKeys = ['recaptcha_site_key' => 'legacy-key', 'recaptcha_secret_key' => 'encrypted-fixture'];
    foreach ([
        [[], 'v3'],
        [['recaptcha_custom_theme' => true], 'v3'],
        [$legacyKeys, 'v2'],
        [['recaptcha_version' => 'v2'], 'v2'],
        [['recaptcha_version' => 'v3'] + $legacyKeys, 'v3'],
        [['recaptcha_version' => ''] + $legacyKeys, 'v3'],
    ] as [$settings, $version]) {
        if (Recaptcha::version($settings) !== $version) throw new RuntimeException('Incorrect default or legacy CAPTCHA version');
    }
    $legacyMarkup = '<div class="g-recaptcha" data-sitekey="legacy-key"></div>'
        . '<script src="https://www.google.com/recaptcha/api.js" async defer></script>';
    $adapted = Recaptcha::upgradeBundledContactMarkup($legacyMarkup, ['recaptcha_version' => 'v3'] + $legacyKeys);
    if (!str_contains($adapted, 'data-bp-recaptcha-action="contact"') || str_contains($adapted, 'class="g-recaptcha"')
        || Recaptcha::upgradeBundledContactMarkup($legacyMarkup, $legacyKeys) !== $legacyMarkup
        || Recaptcha::upgradeBundledContactMarkup('<div>Custom form</div>', ['recaptcha_version' => 'v3'] + $legacyKeys) !== '<div>Custom form</div>') {
        throw new RuntimeException('Preserved bundled Contact templates should use the selected version while independent integrations stay intact');
    }
    $valid = ['success' => true, 'score' => 0.9, 'action' => 'contact', 'hostname' => 'example.test'];
    if (!Recaptcha::accepts($valid, 'v3', 'contact', 'https://example.test/site')
        || !Recaptcha::accepts(['success' => true], 'v2', 'contact', 'https://example.test')) {
        throw new RuntimeException('Valid v2 or v3 response was rejected');
    }
    foreach (['success' => false, 'score' => 0.3, 'action' => 'form_submit', 'hostname' => 'other.test'] as $field => $value) {
        if (Recaptcha::accepts(array_replace($valid, [$field => $value]), 'v3', 'contact', 'https://example.test')) {
            throw new RuntimeException('Invalid v3 response accepted for ' . $field);
        }
    }
    $request = new Request('POST', '/contact/submit', [], ['name' => 'Test', 'email' => 'test@example.invalid', 'message' => 'private enquiry marker'], ['REMOTE_ADDR' => '127.0.0.1']);
    // Mail is disabled: this exercises failure without sending an enquiry.
    $response = $controller->submit($request);
    if ($response->status() !== 503 || !str_contains($response->content(), $request->requestId) || str_contains($response->content(), 'delivery is disabled')) throw new RuntimeException('Public mail failure must be neutral and correlated');
    $log = (string)file_get_contents($root . '/radpress/data/log/audit.jsonl');
    if (!str_contains($log, $request->requestId) || str_contains($log, 'private enquiry marker') || str_contains($log, 'test@example.invalid')) throw new RuntimeException('Private audit must contain correlation, not enquiry data');
    $files->writeJson($root . '/radpress/config/integrations.json', ['recaptcha_site_key' => 'partial']);
    $response = (new ContactController(Config::load($root)))->submit($request);
    if ($response->status() !== 422) throw new RuntimeException('Partial CAPTCHA configuration reached mail delivery');
    echo "Contact security checks passed\n";
} finally {
    if (is_dir($root)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? rmdir((string)$item) : unlink((string)$item);
        rmdir($root);
    }
}
