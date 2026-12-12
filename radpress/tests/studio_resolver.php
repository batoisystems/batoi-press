<?php
declare(strict_types=1);

// Simulate a forked macOS worker without DNS or network traffic.
namespace Batoi\Press\Update {
    const PHP_OS_FAMILY = 'Darwin';
    const PHP_SAPI = 'cgi-fcgi';
    function getenv(string $key): string|false { return $GLOBALS['proxy'][$key] ?? false; }
    function dns_get_record(string $host, int $type): array { return $GLOBALS['records']; }
}

namespace Batoi\Press\Security {
    require dirname(__DIR__) . '/autoload.php';

    function curl_init(string $url): object {
        $GLOBALS['endpoint'] = $url;
        return new \stdClass();
    }
    function curl_setopt_array(object $handle, array $options): bool {
        $handle->options = $options;
        return true;
    }
    function curl_exec(object $handle): bool {
        $options = $handle->options;
        if ($GLOBALS['endpoint'] !== 'https://www.batoi.com/api/press-studio/pairing/resolve/'
            || $options[CURLOPT_RESOLVE] !== ['www.batoi.com:443:192.0.2.1,[2001:db8::1]']
            || $options[CURLOPT_FOLLOWLOCATION] || $options[CURLOPT_SSL_VERIFYHOST] !== 2
            || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_PROTOCOLS] !== CURLPROTO_HTTPS
            || $options[CURLOPT_TIMEOUT] !== 5 || $options[CURLOPT_CONNECTTIMEOUT] !== 2
            || json_decode($options[CURLOPT_POSTFIELDS], true) !== ['request_id' => $GLOBALS['id']]) {
            throw new \RuntimeException('Invalid Studio transport options');
        }
        $body = $GLOBALS['body'];
        return $options[CURLOPT_WRITEFUNCTION]($handle, $body) === strlen($body);
    }
    function curl_getinfo(object $handle, int $option): int|string {
        return $option === CURLINFO_RESPONSE_CODE ? $GLOBALS['status'] : 'application/json';
    }
    function expectFailure(StudioResolver $resolver, int $status): void {
        try { $resolver->resolve($GLOBALS['id']); }
        catch (MachineAccessException $e) {
            if ($e->status() === $status) return;
        }
        throw new \RuntimeException('Expected resolver status ' . $status);
    }

    if (!function_exists('curl_init') || !function_exists('dns_get_record')) {
        echo "Skipping transport simulation without cURL and DNS\n";
        return;
    }
    $id = bin2hex(random_bytes(32));
    $resolver = new StudioResolver();
    $records = [];
    expectFailure($resolver, 503);
    $records = [['ip' => '192.0.2.1'], ['ipv6' => '2001:db8::1']];
    $proxy = ['HTTPS_PROXY' => 'https://example.test'];
    expectFailure($resolver, 503);
    if (isset($endpoint)) throw new \RuntimeException('Unsafe transport attempted');
    $proxy = [];
    $body = '{"data":{"version":1}}';
    $status = 200;
    if ($resolver->resolve($id) !== ['version' => 1]) throw new \RuntimeException('Resolver compatibility');
    $status = 404;
    expectFailure($resolver, 410);
    $status = 302;
    expectFailure($resolver, 503);
    $status = 200;
    $body .= str_repeat(' ', 8192);
    expectFailure($resolver, 503);
    echo "Studio resolver checks passed\n";
}
