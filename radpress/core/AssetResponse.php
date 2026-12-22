<?php
declare(strict_types=1);
namespace Batoi\Press\Core;

/** Public files only: callers must resolve and authorize the path first. */
final class AssetResponse
{
    public const CHECKLIST = '/assets/docs/batoi-website-health-checklist.pdf';
    public const CHECKLIST_DOWNLOAD = '/assets/batoi-press/website-health-checklist.pdf';

    public static function policy(array $settings, bool $fingerprinted = false): string
    {
        if ($fingerprinted) return 'public, max-age=31536000, immutable';
        return 'public, max-age=' . max(0, min(86400, (int)($settings['asset_cache_max_age'] ?? 3600))) . ', must-revalidate';
    }

    public static function make(string $path, Request $request, array $settings = [], bool $themeAsset = false): Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true)) return new Response('', 405, ['Allow' => 'GET, HEAD', 'Cache-Control' => 'no-store']);
        $stream = @fopen($path, 'rb');
        if ($stream === false) return new Response('', 404, ['Cache-Control' => 'no-store']);
        $stat = fstat($stream);
        if (!is_array($stat)) { fclose($stream); return new Response('', 500, ['Cache-Control' => 'no-store']); }
        // Hash the same open representation in bounded memory; timestamps alone miss same-second edits.
        // xxHash is a fast representation validator, never a security/signature check.
        // Theme URL fingerprints retain their existing SHA-256 contract.
        $algorithm = !$themeAsset && in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'sha256';
        $context = hash_init($algorithm);
        if (hash_update_stream($context, $stream) !== (int)$stat['size']) {
            fclose($stream);
            return new Response('', 500, ['Cache-Control' => 'no-store']);
        }
        $hash = hash_final($context);
        rewind($stream);
        $size = (int)$stat['size'];
        $mtime = (int)$stat['mtime'];
        $etag = '"' . $hash . '"';
        $fingerprint = is_string($request->query['h'] ?? null) ? $request->query['h'] : '';
        $immutable = $themeAsset && strlen($fingerprint) === 16 && hash_equals(substr($hash, 0, 16), $fingerprint);
        $cache = self::policy($settings, $immutable);
        $authenticated = $request->header('Authorization') !== '' || isset($request->server['PHP_AUTH_USER'])
            || isset($request->server['REMOTE_USER']) || isset($request->server['REDIRECT_HTTP_AUTHORIZATION']);
        $checklist = in_array($request->path, [self::CHECKLIST_DOWNLOAD, self::CHECKLIST], true);
        if ($authenticated || $request->header('Cookie') !== '' || $checklist) {
            // Only fixed public resources can be reused across page views with cookies.
            $themeFile = $themeAsset && str_starts_with($request->path, '/theme-assets/')
                && preg_match('/\.(?:css|m?js|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif|ico)$/iD', $path)
                && !array_diff_key($request->query, ['v' => true, 'h' => true])
                && (!array_key_exists('v', $request->query) || is_string($request->query['v']))
                && (!array_key_exists('h', $request->query) || $immutable);
            $publicMedia = !$request->query && PublicDelivery::analyticsOnly($request)
                && preg_match('~^/assets/(?:images|styles)/~D', $request->path)
                && preg_match('/\.(?:css|png|jpe?g|gif|webp|avif|ico)$/iD', $path);
            $ttl = min(600, (int)($settings['asset_cache_max_age'] ?? 600));
            $cache = !$authenticated && $ttl > 0 && ($themeFile || $publicMedia || ($checklist && !$request->query))
                ? 'private, max-age=' . $ttl . ', must-revalidate' : 'private, no-store';
            if (!$authenticated && $themeFile && $immutable && $ttl > 0 && PublicDelivery::analyticsOnly($request)) {
                $cache = 'private, max-age=31536000, immutable';
            }
        }
        $headers = ['Content-Type' => AssetManager::mimeType($path), 'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
            'Cache-Control' => $cache,
            'Vary' => 'Cookie, Authorization', 'Accept-Ranges' => 'bytes', 'X-Content-Type-Options' => 'nosniff'];
        // Only buffer small public styles and scripts. Byte ranges always use identity.
        $encoded = null;
        if ($size >= 1024 && $size <= 1048576 && ($settings['public_compression'] ?? true) !== false
            && function_exists('gzencode') && !(bool)ini_get('zlib.output_compression')
            && preg_match('/\.(?:css|m?js)$/iD', $path)) {
            $headers['Vary'] .= ', Accept-Encoding';
            if ($request->header('Range') === '' && PublicDelivery::acceptsGzip($request->header('Accept-Encoding'))) {
                $source = stream_get_contents($stream, $size);
                $gzip = is_string($source) && strlen($source) === $size ? gzencode($source, 5) : false;
                if ($gzip !== false && strlen($gzip) < $size) {
                    $encoded = $gzip;
                    $headers['Content-Encoding'] = 'gzip';
                    $headers['ETag'] = $etag = '"' . hash($algorithm, $gzip) . '"';
                    unset($headers['Accept-Ranges']);
                }
            }
        }
        $noneMatch = $request->header('If-None-Match');
        $notModified = $noneMatch !== '' ? ($noneMatch === '*' || in_array($etag, array_map(static fn($value) => preg_replace('/^W\//', '', trim($value)), explode(',', $noneMatch)), true))
            : ($request->header('If-Modified-Since') !== '' && ($date = strtotime($request->header('If-Modified-Since'))) !== false && $mtime <= $date);
        if ($notModified) { fclose($stream); return new Response('', 304, $headers); }
        if ($encoded !== null) {
            fclose($stream);
            $headers['Content-Length'] = (string)strlen($encoded);
            return new Response($request->method === 'HEAD' ? '' : $encoded, 200, $headers);
        }
        $offset = 0;
        $length = $size;
        $status = 200;
        $range = $request->method === 'GET' ? $request->header('Range') : '';
        $ifRange = $request->header('If-Range');
        if ($ifRange !== '' && $ifRange !== $etag && !(($date = strtotime($ifRange)) !== false && $mtime <= $date)) $range = '';
        // Unsupported multi-ranges or malformed syntax are ignored, per HTTP semantics.
        if (preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $match) && ($match[1] !== '' || $match[2] !== '')) {
            $start = $match[1] === '' ? max(0, $size - (int)$match[2]) : (int)$match[1];
            $end = $match[1] === '' || $match[2] === '' ? $size - 1 : min($size - 1, (int)$match[2]);
            if ($size === 0 || $start >= $size || $start > $end) {
                fclose($stream);
                return new Response('', 416, ['Cache-Control' => 'no-store', 'Content-Range' => 'bytes */' . $size, 'Content-Length' => '0'] + $headers);
            }
            $status = 206;
            $offset = $start;
            $length = $end - $start + 1;
            $headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
        }
        if ($request->path === self::CHECKLIST_DOWNLOAD) {
            $headers['Content-Disposition'] = 'attachment; filename="batoi-website-health-checklist.pdf"';
        }
        $headers['Content-Length'] = (string)$length;
        if ($request->method === 'HEAD') { fclose($stream); return new Response('', $status, $headers); }
        return new Response('', $status, $headers, [], new FileBody($stream, $offset, $length));
    }
}
