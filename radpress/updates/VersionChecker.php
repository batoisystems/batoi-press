<?php
declare(strict_types=1);

namespace Batoi\Press\Update;

final class VersionChecker
{
    private const MANIFEST_HEADERS = [
        'Accept: application/json',
        'Cache-Control: no-cache, no-store, max-age=0',
        'Pragma: no-cache',
    ];

    private readonly ?\Closure $fetcher;

    public function __construct(private readonly string $manifestUrl, ?callable $fetcher = null, private readonly array $publicKeys = [], private readonly bool $signatureRequired = false)
    {
        $this->fetcher = $fetcher !== null ? \Closure::fromCallable($fetcher) : null;
    }

    public function manifestUrl(): string
    {
        return $this->manifestUrl;
    }

    /** Bypass copies stored before the stable feed stopped advertising a 48-hour lifetime. */
    public static function manifestRequestUrl(string $url): string
    {
        // A custom endpoint may sign its exact URL, including any query parameters.
        if (!in_array($url, ['https://www.batoi.com/pub/press/latest.json', 'https://batoi.com/pub/press/latest.json'], true)) {
            return $url;
        }
        return $url . '?check=' . bin2hex(random_bytes(12));
    }

    public function check(string $currentVersion): array
    {
        try {
            $url = self::manifestRequestUrl($this->manifestUrl);
            $raw = $this->fetcher !== null
                ? ($this->fetcher)($url)
                : $this->fetchManifest($url);
        } catch (\Throwable) {
            // Transport diagnostics must not disclose credentials or internal exception details.
            $raw = false;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [
                'ok' => false,
                'error' => $this->transportFailureMessage(),
                'manifest_url' => $this->manifestUrl,
            ];
        }

        $manifest = json_decode($raw, true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D', $manifest['version'])) {
            return [
                'ok' => false,
                'error' => 'Update manifest is invalid.',
                'manifest_url' => $this->manifestUrl,
            ];
        }
        try {
            $signatureError = ReleaseSignature::verify($manifest, $this->publicKeys, $this->signatureRequired, 'release-index');
        } catch (\RuntimeException $exception) {
            $signatureError = $exception->getMessage();
        }
        if ($signatureError !== null) {
            return ['ok' => false, 'error' => $signatureError, 'manifest_url' => $this->manifestUrl];
        }

        $latest = (string)$manifest['version'];
        return [
            'ok' => true,
            'current_version' => $currentVersion,
            'latest_version' => $latest,
            'update_available' => version_compare($latest, $currentVersion, '>'),
            'manifest_behind' => version_compare($latest, $currentVersion, '<'),
            'manifest' => $manifest,
            'manifest_url' => $this->manifestUrl,
        ];
    }

    private function fetchManifest(string $url): string|false
    {
        // Both cURL and streams can abort in macOS getaddrinfo after fork.
        // Resolve DNS records directly for these workers, retaining the original
        // HTTPS hostname for SNI and certificate verification. Fail closed if
        // this transport is unavailable; do not fall back to the crashing path.
        $dns = self::curlDnsOptions($url);
        if ($dns === false) return false;
        $nativeResolverUnsafe = $dns !== [];
        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle !== false) {
                if (!curl_setopt_array($handle, $dns + [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_FOLLOWLOCATION => !$nativeResolverUnsafe,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_HTTPHEADER => self::MANIFEST_HEADERS,
                    CURLOPT_USERAGENT => 'Batoi Press Update Checker',
                ])) return false;
                $raw = curl_exec($handle);
                $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                unset($handle); // PHP 8+ releases the handle automatically; curl_close is deprecated in 8.5.
                if (is_string($raw) && trim($raw) !== '' && $status >= 200 && $status < 300) {
                    return $raw;
                }
            }
        }

        if ($nativeResolverUnsafe) return false;
        return $this->fetchStreamManifest($url);
    }

    private static function requiresDirectDns(string $os, string $sapi): bool
    {
        return $os === 'Darwin' && !in_array($sapi, ['cli', 'phpdbg', 'cli-server'], true);
    }

    public static function isHttpsUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\\\\\x00-\x20\x7f]/', $url)) return false;
        $parts = parse_url($url);
        return strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    /** Keep the original TLS hostname on macOS web workers. Never bypass a configured proxy. */
    public static function curlDnsOptions(string $url): array|false
    {
        if (!self::requiresDirectDns(PHP_OS_FAMILY, PHP_SAPI)) return [];
        if (!defined('CURLOPT_RESOLVE')) return false;
        foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'] as $variable) {
            if (getenv($variable)) return false;
        }
        $entry = self::directDnsEntry($url);
        return $entry === null ? false : [CURLOPT_RESOLVE => [$entry]];
    }

    /** Stream a direct HTTPS response into a private file, stopping at the byte limit. */
    public static function downloadHttps(string $url, $file, int $maxBytes, int $timeout, bool $manifest = false): bool
    {
        if (!self::isHttpsUrl($url) || !function_exists('curl_init')) return false;
        $dns = self::curlDnsOptions($url);
        if ($dns === false) return false;
        $handle = curl_init($url);
        if ($handle === false) return false;
        $written = 0;
        $options = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Batoi Press Updater',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, $maxBytes, &$written): int {
                $length = strlen($chunk);
                if ($length > $maxBytes - $written || fwrite($file, $chunk) !== $length) return 0;
                $written += $length;
                return $length;
            },
        ];
        if ($manifest) $options[CURLOPT_HTTPHEADER] = self::MANIFEST_HEADERS;
        if (!curl_setopt_array($handle, $dns + $options) || curl_exec($handle) !== true) return false;
        return (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200 && $written > 0 && fflush($file);
    }

    private static function directDnsEntry(string $url): ?string
    {
        $parts = parse_url($url);
        $host = (string)($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || !preg_match('/^[a-z0-9.-]+$/iD', $host) || !function_exists('dns_get_record')) return null;
        $addresses = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? '';
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $addresses[] = $address;
            elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $addresses[] = '[' . $address . ']';
        }
        return $addresses === [] ? null : $host . ':' . (int)($parts['port'] ?? 443) . ':' . implode(',', $addresses);
    }

    private function fetchStreamManifest(string $url): string|false
    {
        if (!$this->streamTransportAvailable()) {
            return false;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'ignore_errors' => true,
                'max_redirects' => 3,
                'header' => implode("\r\n", self::MANIFEST_HEADERS) . "\r\nUser-Agent: Batoi Press Update Checker\r\n",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        $status = 0;
        foreach ($headers ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) $status = (int)$matches[1];
        }
        return $status >= 200 && $status < 300 && is_string($raw) && trim($raw) !== '' ? $raw : false;
    }

    private function streamTransportAvailable(): bool
    {
        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
    }

    private function transportFailureMessage(): string
    {
        if (self::requiresDirectDns(PHP_OS_FAMILY, PHP_SAPI)) {
            return 'Unable to fetch update manifest. macOS web workers require PHP cURL, DNS record lookup and direct outbound HTTPS to avoid native resolver crashes. Use the final HTTPS manifest URL without redirects, and confirm CA certificates. Signature verification remains required.';
        }
        if (!function_exists('curl_init')) {
            return $this->streamTransportAvailable()
                ? 'Unable to fetch update manifest. Enable PHP cURL, or confirm outbound HTTPS access and CA certificates for PHP HTTPS streams.'
                : 'Unable to fetch update manifest. PHP cURL is required when allow_url_fopen is disabled.';
        }

        return $this->streamTransportAvailable()
            ? 'Unable to fetch update manifest. Confirm outbound HTTPS access, DNS resolution, CA certificates, and PHP cURL support.'
            : 'Unable to fetch update manifest through PHP cURL. Confirm outbound HTTPS access, DNS resolution, and CA certificates. allow_url_fopen is not required when PHP cURL is available.';
    }
}
