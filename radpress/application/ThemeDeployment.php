<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\WebsiteDocumentStore;
use Batoi\Press\Core\{BrandAssetManager, Config, FileStore, ThemeCompatibilityInspector, ThemeInstaller, ThemeManager};
use Batoi\Press\Security\CspManager;
use Batoi\Press\Update\ReleaseSignature;
use RuntimeException;

/** Server-side lifecycle for approved Build and native theme artifacts. */
final class ThemeDeployment
{
    private const CONTRACT = 'batoi-press-theme-result-signature/v1';
    private const NATIVE_CONTRACT = 'theme-artifact';
    public const MAX_ARCHIVE = 10 * 1024 * 1024;
    public const MAX_SIGNATURE = 65536;
    public const DRAFT_FILES = ['header' => 'partials/header.php', 'blog' => 'layouts/blog.php'];
    private const MAX_DRAFT_SOURCE = 524288;

    public function __construct(private readonly Config $config, private readonly FileStore $files = new FileStore()) {}

    public function stage(string $archive, string $signature): string
    {
        return $this->locked(function () use ($archive, $signature): string {
            if (!is_file($archive) || is_link($archive)) throw new RuntimeException('Use a local theme ZIP file.');
            $pack = fopen($archive, 'rb');
            $copy = tmpfile();
            if ($pack === false || $copy === false) {
                if (is_resource($pack)) fclose($pack);
                if (is_resource($copy)) fclose($copy);
                throw new RuntimeException('Unable to open theme staging files.');
            }
            try {
                $bytes = stream_copy_to_stream($pack, $copy, self::MAX_ARCHIVE + 1);
                if ($bytes === false || $bytes < 1 || $bytes > self::MAX_ARCHIVE || !fflush($copy)) {
                    throw new RuntimeException('Theme ZIP must be between 1 byte and 10 MiB.');
                }
                $path = stream_get_meta_data($copy)['uri'];
                $digest = hash_file('sha256', $path);
                if ($digest === false) throw new RuntimeException('Unable to hash staged ZIP.');
                $envelope = $this->readSmallJson($signature, self::MAX_SIGNATURE);
                $proof = $this->verify($envelope, $digest, $bytes);
                $report = (new ThemeCompatibilityInspector())->inspect($path, basename($archive));
                if (!$report['installable']) throw new RuntimeException('Signed theme failed compatibility inspection (' . $report['classification'] . ').');
                $paths = $this->config->paths();
                $site = (new WebsiteDocumentStore($paths, $this->files))->read('site');
                $configuredSlug = (new ThemeManager($paths, $this->files))->sanitizeSlug((string)($site['theme'] ?? 'default'));
                return (new ThemeInstaller($paths, $this->files))->install(
                    $path, basename($archive), $proof + ['envelope' => $envelope, 'archive_size' => $bytes], $configuredSlug
                );
            } finally {
                fclose($copy);
                fclose($pack);
            }
        });
    }

    public function signNative(string $archive, string $keyId, string $keyFile): array
    {
        if (!function_exists('sodium_crypto_sign_seed_keypair')) throw new RuntimeException('PHP Sodium is required for theme signing.');
        $trust = $this->readSmallJson($this->config->paths()->configPath('theme-deployment.json'));
        $issued = time();
        $key = $this->trustedKey($trust, $keyId, 'native', $issued);
        $size = is_file($archive) && !is_link($archive) ? filesize($archive) : false;
        if ($size === false || $size < 1 || $size > self::MAX_ARCHIVE || !($trust['workspace_uid'] ?? '') || !($trust['app_uid'] ?? '')) {
            throw new RuntimeException('Native signing requires a scoped deployment config and a local theme ZIP up to 10 MiB.');
        }
        $digest = hash_file('sha256', $archive);
        if ($digest === false) throw new RuntimeException('Unable to hash native theme ZIP.');
        if (!is_file($keyFile) || is_link($keyFile) || filesize($keyFile) > 512 || (DIRECTORY_SEPARATOR === '/' && (fileperms($keyFile) & 0077) !== 0)) {
            throw new RuntimeException('Use an offline signing seed file with owner-only permissions.');
        }
        $seed = self::decodeUrl(trim((string)file_get_contents($keyFile)));
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) throw new RuntimeException('Expected a base64url Ed25519 seed.');
        $pair = sodium_crypto_sign_seed_keypair($seed);
        if (!hash_equals(self::decodeUrl((string)$key['public_key']), sodium_crypto_sign_publickey($pair))) {
            throw new RuntimeException('Signing seed does not match the pinned public key.');
        }
        return ReleaseSignature::sign([
            'workspace_uid' => $trust['workspace_uid'], 'app_uid' => $trust['app_uid'], 'signer_key_id' => $keyId,
            'artifact_sha256' => $digest, 'artifact_size' => $size,
            'issued_at' => gmdate(DATE_ATOM, $issued), 'expires_at' => gmdate(DATE_ATOM, $issued + 604800),
        ], sodium_crypto_sign_secretkey($pair), $keyId, self::NATIVE_CONTRACT);
    }

    public function activate(string $slug, ?string $expectedActive = null): array
    {
        return $this->locked(function () use ($slug, $expectedActive): array {
            $paths = $this->config->paths();
            $store = new WebsiteDocumentStore($paths, $this->files);
            $site = $store->read('site');
            $previous = (new ThemeManager($paths, $this->files))->activeSlug($site);
            if ($expectedActive !== null && $expectedActive !== $previous) {
                throw new RuntimeException('The active theme changed. Review the current selection before activating.');
            }
            $this->assertTheme($slug, true, $previous === $slug);
            if ($previous === $slug) return ['active' => $slug, 'changed' => false];
            (new ThemeManager($paths))->requirePolicy($slug);
            $revision = ContentRevision::for($site);
            $this->files->writeJson($paths->dataPath('theme-deployments/' . $slug . '.json'), ['deployment' => $slug, 'previous' => $previous]);
            BrandAssetManager::selectTheme($site, $slug);
            $store->commit('site', $site, $revision);
            (new CspManager($paths))->invalidate();
            return ['active' => $slug, 'previous' => $previous, 'changed' => true];
        }, publication: true);
    }

    public function checkStaged(string $slug): void
    {
        $this->verifiedReceipt($slug);
    }

    private function verifiedReceipt(string $slug): array
    {
        $site = (new WebsiteDocumentStore($this->config->paths(), $this->files))->read('site');
        return $this->assertTheme($slug, true, ($site['theme'] ?? null) === $slug);
    }

    public function templateDraft(string $slug, string $template): array
    {
        $receipt = $this->verifiedReceipt($slug);
        $path = self::DRAFT_FILES[$template] ?? '';
        if (!isset($receipt['files'][$path])) throw new RuntimeException('Template is missing from the verified theme.');
        return [
            'schema' => 1,
            'base_theme' => $slug,
            'base_archive_sha256' => $receipt['archive_sha256'],
            'template' => $template,
            'base_sha256' => $receipt['files'][$path],
            'source' => $this->readVerifiedFile($slug, $path, $receipt['files'][$path]),
        ];
    }

    public function prepare(string $slug, string $output, array $draftPaths): string
    {
        if (!preg_match('/^press-deploy-[a-z0-9][a-z0-9-]{0,78}$/D', $slug)
            || count($draftPaths) < 1 || count($draftPaths) > count(self::DRAFT_FILES)) {
            throw new RuntimeException('Use a new signed deployment slug and one or two template drafts.');
        }
        return $this->locked(function () use ($slug, $output, $draftPaths): string {
            $target = $this->config->paths()->themePath($slug);
            if (file_exists($target) || is_link($target)) throw new RuntimeException('Choose an unused deployment slug.');
            if (file_exists($output) || is_link($output)) throw new RuntimeException('Choose an unused output ZIP path.');
            $base = null;
            $receipt = [];
            $changes = [];
            foreach ($draftPaths as $draftPath) {
                $draft = $this->readSmallJson($draftPath, 6 * self::MAX_DRAFT_SOURCE + 4096);
                $theme = $draft['base_theme'] ?? null;
                $key = $draft['template'] ?? null;
                $path = is_string($key) ? (self::DRAFT_FILES[$key] ?? '') : '';
                $source = $draft['source'] ?? null;
                if (($draft['schema'] ?? null) !== 1 || !is_string($theme) || $theme === $slug || $path === ''
                    || isset($changes[$path]) || !is_string($source) || trim($source) === '' || strlen($source) > self::MAX_DRAFT_SOURCE) {
                    throw new RuntimeException('Invalid or duplicate template draft.');
                }
                if ($base === null) {
                    $base = $theme;
                    $receipt = $this->verifiedReceipt($base);
                }
                if ($base !== $theme || $receipt['archive_sha256'] !== ($draft['base_archive_sha256'] ?? null)
                    || !isset($receipt['files'][$path]) || $receipt['files'][$path] !== ($draft['base_sha256'] ?? null)) {
                    throw new RuntimeException('Template draft does not match the verified base version.');
                }
                $changes[$path] = $source;
            }
            return $this->writeDraftArchive($base, $receipt['files'], $changes, $slug, $output);
        });
    }

    private function readVerifiedFile(string $theme, string $path, string $digest): string
    {
        $source = $this->files->read($this->config->paths()->themePath($theme . '/' . $path));
        if (!hash_equals($digest, hash('sha256', $source))) throw new RuntimeException('The signed base changed while it was being read.');
        return $source;
    }

    private function writeDraftArchive(string $base, array $inventory, array $changes, string $slug, string $output): string
    {
        $directory = realpath(dirname($output));
        $temporary = $directory === false ? false : tempnam($directory, '.press-theme-');
        if ($temporary === false) throw new RuntimeException('Unable to create the output ZIP.');
        try {
            $zip = new \ZipArchive();
            if ($zip->open($temporary, \ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Unable to open the output ZIP.');
            try {
                foreach ($inventory as $path => $digest) {
                    $source = $changes[$path] ?? $this->readVerifiedFile($base, $path, $digest);
                    if ($path === 'theme.json') {
                        $manifest = json_decode($source, true, 32, JSON_THROW_ON_ERROR);
                        $manifest['slug'] = $slug;
                        $source = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
                    }
                    if (!$zip->addFromString($path, $source)) throw new RuntimeException('Unable to add a theme file to the ZIP.');
                }
            } finally {
                if (!$zip->close()) throw new RuntimeException('Unable to write the theme ZIP.');
            }
            $report = (new ThemeCompatibilityInspector())->inspect($temporary, basename($output));
            if (filesize($temporary) > self::MAX_ARCHIVE) throw new RuntimeException('Draft ZIP exceeds 10 MiB.');
            if (!$report['installable']) {
                $issues = array_filter($report['checks'], static fn (array $check): bool => $check['status'] === 'fail');
                throw new RuntimeException('Draft ZIP failed compatibility inspection. ' . implode(' ', array_column($issues, 'message')));
            }
            if (!link($temporary, $output)) throw new RuntimeException('Unable to publish the ZIP at the unused output path.');
            return $output;
        } finally {
            unlink($temporary);
        }
    }

    public function rollback(string $slug): array
    {
        return $this->locked(function () use ($slug): array {
            $paths = $this->config->paths();
            $store = new WebsiteDocumentStore($paths, $this->files);
            $site = $store->read('site');
            if (!preg_match('/^press-deploy-[a-z0-9][a-z0-9-]{0,78}$/D', $slug) || ($site['theme'] ?? null) !== $slug) {
                throw new RuntimeException('Rollback requires the currently active signed deployment.');
            }
            $rollback = $this->readSmallJson($paths->dataPath('theme-deployments/' . $slug . '.json'));
            if (($rollback['deployment'] ?? null) !== $slug) {
                throw new RuntimeException('Rollback requires the currently active deployment and its matching rollback record.');
            }
            $previous = (string)($rollback['previous'] ?? '');
            $this->assertTheme($previous, historical: true);
            (new ThemeManager($paths))->requirePolicy($previous);
            $revision = ContentRevision::for($site);
            BrandAssetManager::selectTheme($site, $previous);
            $store->commit('site', $site, $revision);
            (new CspManager($paths))->invalidate();
            return ['active' => $previous, 'previous' => $slug, 'changed' => true];
        }, publication: true);
    }

    private function assertTheme(string $slug, bool $requireSigned = false, bool $historical = false): array
    {
        $paths = $this->config->paths();
        $manager = new ThemeManager($paths, $this->files);
        if ($slug === '' || $manager->sanitizeSlug($slug) !== $slug || is_link($paths->themePath($slug))) {
            throw new RuntimeException('Invalid theme slug or linked theme.');
        }
        $signed = str_starts_with($slug, ThemeInstaller::DEPLOYMENT_PREFIX);
        if ($requireSigned && !$signed) throw new RuntimeException('Use the slug of a staged signed deployment.');
        $receipt = [];
        if ($signed) {
            $receipt = $this->readSmallJson($paths->themePath($slug . '/' . ThemeInstaller::RECEIPT), 524288);
            if (!in_array($receipt['contract'] ?? null, [self::CONTRACT, self::NATIVE_CONTRACT], true)
                || ($receipt['files'] ?? null) !== ThemeInstaller::inventory($paths->themePath($slug))) {
                throw new RuntimeException('Installed theme files differ from the signed deployment.');
            }
            if (!is_array($receipt['envelope'] ?? null) || !is_int($receipt['archive_size'] ?? null)) {
                throw new RuntimeException('Restage the original signed package to refresh its verification record.');
            }
            $proof = $this->verify($receipt['envelope'], (string)($receipt['archive_sha256'] ?? ''), $receipt['archive_size'], $historical);
            foreach ($proof as $field => $value) {
                if (($receipt[$field] ?? null) !== $value) throw new RuntimeException('Staged theme signature metadata does not match its receipt.');
            }
        }
        $result = $manager->validate($slug);
        if (!$result['ok']) throw new RuntimeException('Theme is incompatible: ' . implode(' ', $result['errors']));
        return $receipt;
    }

    private function verify(array $envelope, string $digest, int $bytes, bool $historical = false): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) throw new RuntimeException('PHP Sodium is required for theme signature verification.');
        $trust = $this->readSmallJson($this->config->paths()->configPath('theme-deployment.json'));
        if (($envelope['trust']['signed_payload'] ?? null) === self::NATIVE_CONTRACT) {
            return $this->verifyNative($trust, $envelope, $digest, $bytes, $historical);
        }
        $payload = $envelope['payload'] ?? null;
        if (($envelope['signature_encoding'] ?? null) !== 'base64url'
            || ($envelope['canonicalization'] ?? null) !== 'RFC8785'
            || ($envelope['signed_value'] ?? null) !== 'sha256(canonical_payload)'
            || !is_array($payload) || ($payload['schema'] ?? null) !== self::CONTRACT || ($payload['alg'] ?? null) !== 'EdDSA') {
            throw new RuntimeException('Unsupported Batoi Build theme signature.');
        }
        foreach (['conversion_uid','workspace_uid','app_uid','source_sha256','compatibility_report_sha256','artifact_sha256',
            'converter_contract_version','press_contract_version','uif_theme_kit_version','gate_set_sha256','approval_uid','issued_at','expires_at','nonce','kid'] as $field) {
            if (!is_string($payload[$field] ?? null) || trim($payload[$field]) === '') throw new RuntimeException('Incomplete theme signature payload.');
        }
        if (($trust['workspace_uid'] ?? '') !== $payload['workspace_uid'] || ($trust['app_uid'] ?? '') !== $payload['app_uid']) {
            throw new RuntimeException('Signed theme does not belong to the configured workspace and app.');
        }
        if ($payload['artifact_sha256'] !== $digest || ($payload['artifact_size'] ?? null) !== $bytes
            || $payload['press_contract_version'] !== 'press-theme-1+theme-schema-1') {
            throw new RuntimeException('Theme digest, size, or Press contract does not match.');
        }
        foreach (['source_sha256', 'compatibility_report_sha256', 'gate_set_sha256'] as $field) {
            if (!preg_match('/^[a-f0-9]{64}$/D', $payload[$field])) throw new RuntimeException('Invalid theme signature digest.');
        }
        $issued = strtotime($payload['issued_at']);
        $expires = strtotime($payload['expires_at']);
        $key = $this->trustedKey($trust, $payload['kid'], 'build', $issued, $expires, $historical);
        $public = self::decodeUrl((string)($key['public_key'] ?? ''));
        $signature = self::decodeUrl((string)($envelope['signature'] ?? ''));
        if (strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen(self::decodeUrl($payload['nonce'])) < 16) throw new RuntimeException('Invalid theme signature or key encoding.');
        // Build v1 emits a flat payload with indexed ASCII keys and scalar values.
        foreach ($payload as $name => $value) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/D', $name) || (!is_string($value) && $name !== 'artifact_size')) {
                throw new RuntimeException('Unsupported value in the signature payload.');
            }
        }
        ksort($payload, SORT_STRING);
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        if (!sodium_crypto_sign_verify_detached($signature, hash('sha256', $canonical), $public)) {
            throw new RuntimeException('Theme signature verification failed.');
        }
        return ['contract' => self::CONTRACT, 'archive_sha256' => $digest, 'workspace_uid' => $payload['workspace_uid'],
            'app_uid' => $payload['app_uid'], 'key_id' => $payload['kid'], 'approval_uid' => $payload['approval_uid']];
    }

    private function verifyNative(array $trust, array $envelope, string $digest, int $bytes, bool $historical): array
    {
        $keyId = (string)($envelope['trust']['key_id'] ?? '');
        if (($envelope['signer_key_id'] ?? null) !== $keyId) throw new RuntimeException('Native theme signature does not identify the pinned signing key.');
        $issued = strtotime((string)($envelope['issued_at'] ?? ''));
        $expires = strtotime((string)($envelope['expires_at'] ?? ''));
        $key = $this->trustedKey($trust, $keyId, 'native', $issued, $expires, $historical);
        foreach (['workspace_uid', 'app_uid'] as $field) {
            if (empty($trust[$field]) || $trust[$field] !== ($envelope[$field] ?? null)) {
                throw new RuntimeException('Signed theme does not belong to the configured workspace and app.');
            }
        }
        if (($envelope['artifact_sha256'] ?? null) !== $digest || ($envelope['artifact_size'] ?? null) !== $bytes) {
            throw new RuntimeException('Theme digest or size does not match.');
        }
        $error = ReleaseSignature::verify($envelope, [$keyId => base64_encode(self::decodeUrl((string)$key['public_key']))], true, self::NATIVE_CONTRACT);
        if ($error !== null) throw new RuntimeException($error);
        return ['contract' => self::NATIVE_CONTRACT, 'archive_sha256' => $digest, 'workspace_uid' => $trust['workspace_uid'],
            'app_uid' => $trust['app_uid'], 'key_id' => $keyId];
    }

    private function trustedKey(array $trust, string $keyId, string $source, int|false $issued, int|false|null $expires = null, bool $historical = false): array
    {
        $key = $trust['keys'][$keyId] ?? [];
        $keyStart = strtotime((string)($key['not_before'] ?? ''));
        $keyEnd = strtotime((string)($key['not_after'] ?? ''));
        $now = time();
        if (($key['status'] ?? null) !== 'active' || ($key['source'] ?? 'build') !== $source
            || $issued === false || $keyStart === false || $keyEnd === false || $issued < $keyStart || $issued >= $keyEnd || $issued > $now + 30
            || ($expires !== null && ($expires === false || (!$historical && $expires <= $now) || $expires <= $issued || $expires - $issued > 604800))) {
            throw new RuntimeException('Theme signature is expired or outside the trusted key lifetime or scope.');
        }
        return $key;
    }

    private static function decodeUrl(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) throw new RuntimeException('Malformed base64url signature value.');
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) throw new RuntimeException('Malformed base64url signature value.');
        return $decoded;
    }

    private function readSmallJson(string $path, int $limit = 65536): array
    {
        if (!is_file($path) || is_link($path)) throw new RuntimeException('Required deployment metadata is unavailable or linked.');
        $raw = file_get_contents($path, false, null, 0, $limit + 1);
        if ($raw === false || strlen($raw) > $limit) throw new RuntimeException('Deployment metadata exceeds its size limit.');
        $result = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($result) || array_is_list($result)) throw new RuntimeException('Deployment metadata must be a JSON object.');
        return $result;
    }

    private function locked(callable $operation, bool $publication = false): mixed
    {
        $dir = $this->config->paths()->dataPath('theme-deployments');
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || is_link($dir . '/operation.lock')) {
            throw new RuntimeException('Unable to prepare private theme deployment storage.');
        }
        $lock = fopen($dir . '/operation.lock', 'c');
        if ($lock === false) throw new RuntimeException('Unable to open the theme deployment lock.');
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Unable to lock theme deployment.');
            return $publication ? (new ThemeManager($this->config->paths()))->change($operation) : $operation();
        } finally {
            fclose($lock);
        }
    }
}
