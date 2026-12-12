<?php
declare(strict_types=1);

namespace Batoi\Press\Security;

use Batoi\Press\Update\VersionChecker;

/** The only outbound request in pairing. No installation information or credentials leave Press. */
class StudioResolver
{
    private const URL = 'https://www.batoi.com/api/press-studio/pairing/resolve/';

    public function resolve(string $id): array
    {
        $failure = new MachineAccessException('Studio is temporarily unavailable. Retry shortly.', 503, 'resolver_unavailable', ['Retry-After' => '5']);
        if (!function_exists('curl_init')) throw $failure;
        $dns = VersionChecker::curlDnsOptions(self::URL);
        if ($dns === false) throw $failure;
        $handle = curl_init(self::URL);
        if (!$handle) throw $failure;
        $body = '';
        if (!curl_setopt_array($handle, $dns + [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['request_id' => $id], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 5,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 8192) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]) || curl_exec($handle) !== true) throw $failure;
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (in_array($status, [403, 404, 410], true)) {
            throw new MachineAccessException('This request is no longer available. Start again in Studio.', 410, 'request_cancelled');
        }
        if ($status !== 200 || !preg_match('~^application/json(?:;|$)~i', (string)curl_getinfo($handle, CURLINFO_CONTENT_TYPE))) throw $failure;
        $data = json_decode($body, true, 5)['data'] ?? null;
        if (!is_array($data)) throw $failure;
        return $data;
    }
}
