<?php
declare(strict_types=1);

use Batoi\Press\Update\VersionChecker;
use Batoi\Press\Update\ReleaseSignature;

require dirname(__DIR__) . '/autoload.php';

$manifest = json_encode([
    'version' => '1.8.0',
    'download_url' => 'https://www.batoi.com/pub/press/releases/batoi-press-1.8.0.zip',
], JSON_UNESCAPED_SLASHES);

$requestedUrl = '';
$transport = new ReflectionMethod(VersionChecker::class, 'requiresDirectDns');
foreach ([['Darwin','cgi-fcgi',true],['Darwin','apache2handler',true],['Darwin','cli',false],['Linux','cgi-fcgi',false],['Windows','cgi-fcgi',false]] as [$os,$sapi,$expected]) {
    assertVersion($transport->invoke(null,$os,$sapi) === $expected, 'Platform transport selection must isolate macOS web workers.');
}
$available = (new VersionChecker('https://example.test/latest.json', static function (string $url) use (&$requestedUrl, $manifest): string {
    $requestedUrl = $url;
    return (string)$manifest;
}))->check('1.7.0');
assertVersion($requestedUrl === 'https://example.test/latest.json', 'The configured manifest URL should be fetched.');
foreach (['https://www.batoi.com/pub/press/latest.json', 'https://batoi.com/pub/press/latest.json'] as $feed) {
    $requests = [];
    $checker = new VersionChecker($feed, static function (string $url) use (&$requests, $manifest, $feed): string {
        $requests[] = $url;
        return $url === $feed ? '{"version":"1.7.0"}' : (string)$manifest;
    });
    foreach ([1, 2] as $attempt) {
        $result = $checker->check('1.7.0');
        assertVersion($result['update_available'] && $result['manifest_url'] === $feed && $checker->manifestUrl() === $feed, 'Bypass a stale cached response without changing the configured URL.');
    }
    assertVersion(count(array_unique($requests)) === 2, 'Repeated checks must use distinct request URLs.');
}
$custom = 'https://www.batoi.com/pub/press/latest.json?channel=private&sig=a%2Bb';
assertVersion(VersionChecker::manifestRequestUrl($custom) === $custom, 'Do not rewrite signed or customized endpoints.');
assertVersion(($available['ok'] ?? false) === true, 'A valid update manifest should pass.');
assertVersion(($available['update_available'] ?? false) === true, 'A newer manifest version should be reported.');

$current = (new VersionChecker('https://example.test/latest.json', static fn (): string => (string)$manifest))->check('1.8.0');
assertVersion(($current['update_available'] ?? true) === false, 'The current release should not report an update.');
assertVersion(($current['manifest_behind'] ?? true) === false, 'An equal release must not be labelled an older manifest.');
$ahead = (new VersionChecker('https://example.test/latest.json', static fn (): string => (string)$manifest))->check('2.3.0');
assertVersion(($ahead['manifest_behind'] ?? false) === true && $ahead['update_available'] === false, 'An older stable manifest must be distinguished from an equal release and never offered as an update.');
foreach ([['not'=>'a version'], 123, 'invalid', '1.2'] as $version) {
    $badVersion = (new VersionChecker('https://example.test/latest.json', static fn (): string => (string)json_encode(['version'=>$version])))->check('2.3.0');
    assertVersion($badVersion['ok'] === false && $badVersion['error'] === 'Update manifest is invalid.', 'Malformed version values should fail without PHP warnings.');
}
foreach ([new RuntimeException('private transport detail'), new ValueError('private transport detail')] as $failure) {
    $failed = (new VersionChecker('https://example.test/latest.json', static function () use ($failure): never { throw $failure; }))->check('2.3.0');
    assertVersion($failed['ok'] === false && !str_contains(json_encode($failed), 'private transport detail'), 'Transport exceptions should become safe actionable failures.');
}

$invalid = (new VersionChecker('https://example.test/latest.json', static fn (): string => '<html>not json</html>'))->check('1.7.0');
assertVersion(($invalid['ok'] ?? true) === false && ($invalid['error'] ?? '') === 'Update manifest is invalid.', 'Invalid manifest content should fail clearly.');

$unavailable = (new VersionChecker('https://example.test/latest.json', static fn (): bool => false))->check('1.7.0');
assertVersion(($unavailable['ok'] ?? true) === false, 'An unavailable manifest should fail.');
assertVersion(str_contains((string)($unavailable['error'] ?? ''), 'fetch update manifest'), 'A failed check should include actionable hosting diagnostics.');

$source = (string)file_get_contents(dirname(__DIR__) . '/updates/VersionChecker.php');
assertVersion(str_contains($source, 'curl_init'), 'The version checker should use PHP cURL for remote manifest checks.');
assertVersion(str_contains($source, 'streamTransportAvailable'), 'The version checker should guard stream fallback behind allow_url_fopen availability.');
assertVersion(str_contains($source, 'allow_url_fopen is not required when PHP cURL is available'), 'Diagnostics should state that allow_url_fopen is not required when cURL is available.');

$keypair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($keypair);
$public = base64_encode(sodium_crypto_sign_publickey($keypair));
$signedManifest = ReleaseSignature::sign([
    'version' => '2.0.0', 'download_url' => 'https://example.test/batoi-press-2.0.0.zip', 'checksum_sha256' => str_repeat('a', 64),
], $secret, 'version-test', 'release-index');
$signed = (new VersionChecker('https://example.test/latest.json', static fn (): string => (string)json_encode($signedManifest), ['version-test' => $public], true))->check('1.8.0');
assertVersion(($signed['ok'] ?? false) === true && ($signed['update_available'] ?? false) === true, 'valid signed release indexes should pass');
$tamperedManifest = $signedManifest;
$tamperedManifest['version'] = '2.0.1';
$tampered = (new VersionChecker('https://example.test/latest.json', static fn (): string => (string)json_encode($tamperedManifest), ['version-test' => $public], true))->check('1.8.0');
assertVersion(($tampered['ok'] ?? true) === false && str_contains((string)($tampered['error'] ?? ''), 'verification failed'), 'tampered signed release indexes should fail closed');

echo "Version checker checks passed\n";

function assertVersion(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
