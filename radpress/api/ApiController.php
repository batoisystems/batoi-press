<?php
declare(strict_types=1);

namespace Batoi\Press\Api;

use Batoi\Press\Application\ContentMutationException;
use Batoi\Press\Application\ActivityReadService;
use Batoi\Press\Application\ContentMutationService;
use Batoi\Press\Application\HealthIdentity;
use Batoi\Press\Application\HealthReports;
use Batoi\Press\Application\IdempotencyStore;
use Batoi\Press\Application\SiteReadService;
use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\FileStore;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\MachineAccessException;
use Batoi\Press\Security\MachineAuthenticator;
use Batoi\Press\Security\AccessTokenRepository;
use Batoi\Press\Security\{CspMigration, RateLimiter, StudioPairing, StudioResolver};

final class ApiController
{
    private SiteReadService $reads;
    private ContentMutationService $mutations;
    private AuditLog $audit;

    public function __construct(
        private readonly Config $config,
        PageRepository $pages,
        PostRepository $posts,
        private readonly StudioResolver $resolver = new StudioResolver()
    ) {
        $this->reads = SiteReadService::create($config, $pages, $posts);
        $this->audit = new AuditLog($config->paths(), new FileStore());
        $this->mutations = new ContentMutationService($config, $pages, $posts, $this->audit, new IdempotencyStore($config->paths()));
    }

    public function handle(Request $request): Response
    {
        if (str_starts_with($request->path, '/api/v2/csp/')) return $this->csp($request);
        if (BackupApi::handles($request->path)) return $this->backups($request);
        if (in_array($request->path, [StudioPairing::EXCHANGE, StudioPairing::CONFIRM], true)) return $this->pairing($request);
        $health = HealthReports::isRoute($request->path);
        $requestId = $health ? $request->requestId : $this->requestId($request);
        if ($health && ($https = strtolower((string)($request->server['HTTPS'] ?? ''))) !== 'on' && $https !== '1') {
            $this->auditHealth($request, $requestId, 400);
            return $this->error('https_required', 'Use the installation HTTPS endpoint.', 400, $requestId);
        }
        $requiredScope = $this->requiredScope($request);
        if ($requiredScope === null) {
            if ($health) $this->auditHealth($request, $requestId, 405);
            return $this->error('method_not_allowed', 'This method is not available for the requested API route.', 405, $requestId, ['Allow' => $health ? 'GET' : 'GET, POST, PATCH']);
        }
        try {
            $access = (new MachineAuthenticator($this->config))->authorize(
                $request,
                $requiredScope === 'media:read' ? [] : [$requiredScope],
                anyScopes: $requiredScope === 'media:read' ? ['media:read', 'content:read'] : [],
                allowOAuth: !$health
            );
        } catch (MachineAccessException $exception) {
            if ($health) $this->auditHealth($request, $requestId, $exception->status());
            return $this->error($exception->errorCode(), $exception->getMessage(), $exception->status(), $requestId, $exception->headers());
        }

        try {
            $response = $this->route($request, $requestId, $access);
            if ($health && $response->status() === 200) {
                (new AccessTokenRepository($this->config->paths()))->markHealthRead($access);
            }
        } catch (MachineAccessException $exception) {
            $response = $this->error($exception->errorCode(), $exception->getMessage(), $exception->status(), $requestId);
        } catch (ContentMutationException $exception) {
            $response = $this->error($exception->errorCode(), $exception->getMessage(), $exception->httpStatus(), $requestId, [], $exception->details());
        } catch (\Throwable $exception) {
            $response = $this->error('operation_failed', $health ? 'The installation health report could not be read.' : 'The operation could not be completed. Check proposal status before retrying a mutation.', 500, $requestId);
        }
        if ($health) {
            $this->auditHealth($request, $requestId, $response->status(), (string)$access['id']);
            return $response;
        }
        $this->audit->record(
            'token:' . (string)($access['id'] ?? 'unknown'),
            'machine.api.' . strtolower($request->method),
            $request->path,
            (string)($request->server['REMOTE_ADDR'] ?? ''),
            $response->status() < 400 ? 'success' : 'failed',
            ['request_id' => $requestId, 'method' => $request->method, 'status' => $response->status()]
        );
        return $response;
    }

    private function csp(Request $request): Response
    {
        $id = $request->requestId;
        $operation = match ($request->path) {
            '/api/v2/csp/validate' => 'validate',
            '/api/v2/csp/rebuild' => 'rebuild',
            default => null,
        };
        if (!$operation) return $this->error('not_found', 'Unknown CSP operation.', 404, $id);
        if ($request->method !== 'POST') return $this->error('method_not_allowed', 'Use POST.', 405, $id, ['Allow'=>'POST']);
        $actor = 'anonymous';
        try {
            StudioPairing::origin($this->config, $request);
            $access = (new MachineAuthenticator($this->config))->authorize($request, [AccessTokenRepository::CSP_SCOPE],
                validateOrigin: true, allowOAuth: false);
            $actor = 'token:' . $access['id'];
            if (!(new RateLimiter($this->config->paths(), 6, 60))->consume('csp-maintenance')) {
                $response = $this->error('rate_limited', 'Wait a minute before retrying.', 429, $id, ['Retry-After'=>'60']);
            } elseif (!$this->isEmptyCspRequest($request)) {
                $response = $this->error('invalid_request', 'Send only an empty JSON object.', 400, $id);
            } else {
                $result = (new CspMigration($this->config))->run($operation);
                $response = $result['ok'] ? $this->success($result, $id)
                    : $this->error('csp_review_required', 'Review Content Security Policy in Press Admin.', 409, $id);
            }
        } catch (MachineAccessException $error) {
            $response = $this->error($error->errorCode(), $error->getMessage(), $error->status(), $id, $error->headers());
        } catch (\Throwable) {
            $response = $this->error('operation_failed', 'CSP maintenance is unavailable.', 503, $id);
        }
        $this->audit->record($actor, 'machine.csp.' . $operation, 'csp', '', $response->status() < 400 ? 'success' : 'failed',
            ['request_id'=>$id, 'status'=>$response->status()]);
        return $response;
    }

    private function isEmptyCspRequest(Request $request): bool
    {
        return !$request->query && !$request->post && strlen($request->rawBody) <= 2048
            && strtolower(trim(explode(';', $request->header('Content-Type'))[0])) === 'application/json'
            && str_starts_with(ltrim($request->rawBody), '{') && json_decode($request->rawBody, true, 2) === [];
    }

    private function backups(Request $request): Response
    {
        $id = $request->requestId;
        $operation = BackupApi::operation($request->path);
        $actor = 'anonymous';
        $target = 'backups';
        $details = ['request_id' => $id];
        try {
            StudioPairing::origin($this->config, $request);
            $scope = BackupApi::scope($operation, $request->method);
            $access = (new MachineAuthenticator($this->config))->authorize($request, [$scope], validateOrigin: true, allowOAuth: false);
            $actor = 'token:' . $access['id'];
            $data = (new BackupApi($this->config->paths()))->run($request, $operation, $access);
            $target = $data['id'] ?? $target;
            $details += array_intersect_key($data, array_flip(['count', 'bytes', 'idempotent_replay', 'ids', 'policy', 'protected']));
            $response = $this->success($data, $id, false, $operation === 'create' ? 201 : 200);
        } catch (MachineAccessException $error) {
            $response = $this->error($error->errorCode(), $error->getMessage(), $error->status(), $id, $error->headers());
        } catch (ContentMutationException $error) {
            $counts = array_intersect_key($error->details(), ['count' => true, 'bytes' => true]);
            $details += $counts;
            $response = $this->error($error->errorCode(), $error->getMessage(), $error->httpStatus(), $id, [], $counts);
        } catch (\Throwable) {
            $response = $this->error('operation_failed', 'Check the backup inventory before retrying this request.', 500, $id);
        }
        $status = $response->status();
        $this->audit->record($actor, 'machine.api.backup.' . $operation, $target, '', $status < 400 ? 'success' : 'failed', $details + ['status' => $status]);
        return $response;
    }

    private function pairing(Request $request): Response
    {
        $rid = $request->requestId;
        $outcome = 'temporarily_unavailable';
        try {
            $ip = (string)($request->server['REMOTE_ADDR'] ?? 'unknown');
            $paths = $this->config->paths();
            if (!(new RateLimiter($paths, 90, 60))->consume('studio-pair:' . $ip)) {
                throw new MachineAccessException('Retry later.', 429, 'rate_limited', ['Retry-After' => '60']);
            }
            StudioPairing::origin($this->config, $request);
            if ($request->method !== 'POST') throw new MachineAccessException('Use POST.', 405, 'method_not_allowed', ['Allow' => 'POST']);
            if ($request->header('Authorization') !== '' || $request->header('Cookie') !== '' || $request->header('Origin') !== ''
                || $request->header('Sec-Fetch-Site') !== '') throw new MachineAccessException('Use a backend request.', 403, 'backend_required');
            if (!preg_match('~^application/json(?:;|$)~i', $request->header('Content-Type'))) {
                throw new MachineAccessException('Use JSON.', 415, 'unsupported_media_type');
            }
            $input = strlen($request->rawBody) <= 2048 ? $request->json() : null;
            $confirm = $request->path === StudioPairing::CONFIRM;
            $fields = $confirm ? ['request_id', 'code_verifier', 'connection_id', 'decision'] : ['request_id', 'code_verifier'];
            if ($request->query || $request->post || !is_array($input) || count($input) !== count($fields)
                || array_diff($fields, array_keys($input)) || count(array_filter($input, 'is_string')) !== count($fields)
                || !StudioPairing::validId($input['request_id'])
                || ($confirm && (!preg_match('/^[a-f0-9]{24}$/D', $input['connection_id']) || !in_array($input['decision'], ['confirm', 'abort'], true)))) {
                throw new MachineAccessException('Invalid pairing body.', 400, 'invalid_request');
            }
            $limiter = new RateLimiter($paths, 10, 300);
            $key = 'studio-proof:' . $ip;
            $ticket = $limiter->reserve($key);
            if (!$ticket) throw new MachineAccessException('Retry later.', 429, 'rate_limited', ['Retry-After' => '300']);
            try {
                $data = (new AccessTokenRepository($paths))->studioExchange($input['request_id'], $input['code_verifier'],
                    $this->resolver, $input['connection_id'] ?? null, $input['decision'] ?? null);
            } catch (MachineAccessException $error) {
                if ($error->errorCode() !== 'invalid_proof') $limiter->refund($key, $ticket);
                throw $error;
            }
            $limiter->refund($key, $ticket);
            $outcome = $data['status'] ?? 'claimed';
            $response = $outcome === 'pending'
                ? $this->success($data + ['retry_after' => 3], $rid, false, 202)->withHeader('Retry-After', '3')
                : $this->success($data, $rid);
        } catch (MachineAccessException $error) {
            $outcome = $error->errorCode();
            $response = $this->error($outcome, $error->getMessage(), $error->status(), $rid, $error->headers());
        } catch (\Throwable) {
            $response = $this->error('temporarily_unavailable', 'Pairing is temporarily unavailable.', 503, $rid, ['Retry-After' => '5']);
        }
        $this->audit->record('studio', 'machine.api.pairing', $request->path, '', $response->status() < 400 ? 'success' : 'failed',
            ['request_id' => $rid, 'status' => $response->status(), 'result' => $outcome]);
        return $response;
    }

    private function auditHealth(Request $request, string $requestId, int $status, string $id = ''): void
    {
        $this->audit->record($id === '' ? 'anonymous' : 'token:' . $id, 'machine.api.health',
            $request->path, '', $status < 400 ? 'success' : 'failed', ['request_id' => $requestId, 'status' => $status]);
    }

    private function route(Request $request, string $requestId, array $access): Response
    {
        if ($request->method !== 'GET') {
            return $this->mutate($request, $requestId, $access);
        }
        if (HealthReports::isRoute($request->path)) {
            $base = HealthIdentity::base($this->config->site());
            if ($base === null || strtolower((string)parse_url($base, PHP_URL_SCHEME)) !== 'https') {
                return $this->error('reporting_unavailable', 'Configure a valid HTTPS Base URL in Press Admin.', 503, $requestId);
            }
            $host = strtolower((string)parse_url($base, PHP_URL_HOST));
            $port = parse_url($base, PHP_URL_PORT);
            $requestHost = strtolower($request->header('Host'));
            $authority = $host . ($port === null || $port === 443 ? '' : ':' . $port);
            if ($requestHost !== '' && ($authority !== $requestHost && !(($port === null || $port === 443) && $host . ':443' === $requestHost))) {
                return $this->error('installation_host_mismatch', 'Use the configured installation hostname.', 421, $requestId);
            }
            if (isset($access['studio'])) {
                StudioPairing::origin($this->config, $request);
                if (isset($access['studio']['pending_until'])) {
                    return $this->success(['state' => 'identity_only', 'installation_id' => $access['reporting_installation_id'],
                        'base_url' => $base, 'scope' => 'health:read', 'connection_id' => $access['id']], $requestId);
                }
            }
            $reports = new HealthReports($this->config);
            return $this->success(match ($request->path) {
                HealthReports::SUMMARY => $reports->summary(($access['studio']['operations'] ?? false) === true),
                HealthReports::COVERAGE => $reports->coverage($request->query),
                HealthReports::FINDINGS => $reports->findings($request->query),
            }, $requestId);
        }
        if ($request->path === '/api/v2') {
            $discovery = $this->reads->discovery();
            $discovery['capabilities'][] = 'health_read';
            $discovery['capabilities'][] = 'health_pairing_v1';
            $discovery['capabilities'][] = 'backup_management_v1';
            $discovery['capabilities'][] = 'csp_maintenance_v1';
            return $this->success($discovery + [
                'links' => [
                    'site' => '/api/v2/site',
                    'pages' => '/api/v2/pages',
                    'posts' => '/api/v2/posts',
                    'taxonomies' => '/api/v2/taxonomies',
                    'media' => '/api/v2/media',
                    'content_health' => '/api/v2/content-health',
                    'health' => HealthReports::SUMMARY,
                    'health_findings' => HealthReports::FINDINGS,
                    'health_coverage' => HealthReports::COVERAGE,
                    'backups' => BackupApi::ROOT,
                    'csp_validate' => '/api/v2/csp/validate',
                    'csp_rebuild' => '/api/v2/csp/rebuild',
                    'menus' => '/api/v2/menus',
                    'activity' => '/api/v2/activity',
                    'widgets' => '/api/v2/widgets',
                    'public_settings' => '/api/v2/public-settings',
                    'theme_kit' => '/api/v2/theme-kit',
                    'theme_drafts' => '/api/v2/theme-drafts',
                    'mcp' => '/mcp',
                ],
            ], $requestId);
        }
        if ($request->path === '/api/v2/site') {
            return $this->success($this->reads->site(), $requestId, true);
        }
        if ($request->path === '/api/v2/theme-kit') return $this->success(\Batoi\Press\Application\ThemeDrafts::kit(),$requestId);
        if (preg_match('#^/api/v2/theme-drafts/(theme_[a-f0-9]{32})$#D',$request->path,$match)) return $this->success((new \Batoi\Press\Application\ThemeDrafts($this->config))->get($match[1],$access),$requestId);
        if ($request->path === '/api/v2/widgets') return $this->success((new \Batoi\Press\Content\WidgetRepository($this->config->paths()))->load(), $requestId, true);
        if (preg_match('#^/api/v2/media-proposals/(proposal_[a-f0-9]{32})$#D', $request->path, $match)) return $this->success($this->mutations->menuProposalSummary($match[1], $access, 'media'), $requestId);
        if ($request->path === '/api/v2/public-settings') return $this->success((new \Batoi\Press\Content\PublicSettingsRepository($this->config->paths()))->load(), $requestId, true);
        if (preg_match('#^/api/v2/settings-proposals/(proposal_[a-f0-9]{32})$#D', $request->path, $match)) return $this->success($this->mutations->menuProposalSummary($match[1], $access, 'site'), $requestId);
        if (preg_match('#^/api/v2/widget-proposals/(proposal_[a-f0-9]{32})$#D', $request->path, $match)) return $this->success($this->mutations->menuProposalSummary($match[1], $access, 'widgets'), $requestId);
        if (preg_match('#^/api/v2/menu-proposals/(proposal_[a-f0-9]{32})$#D', $request->path, $match)) {
            return $this->success($this->mutations->menuProposalSummary($match[1], $access), $requestId);
        }
        if ($request->path === '/api/v2/activity') {
            return $this->success((new ActivityReadService($this->config->paths()))->report($request->query), $requestId);
        }
        if (preg_match('#^/api/v2/proposals/(proposal_[a-f0-9]{32})$#D', $request->path, $match)) {
            return $this->success($this->mutations->proposalSummary($this->mutations->proposal($match[1], $access)), $requestId);
        }
        if ($request->path === '/api/v2/pages') {
            return $this->success($this->reads->listPages($request->query), $requestId);
        }
        if ($request->path === '/api/v2/posts') {
            return $this->success($this->reads->listPosts($request->query), $requestId);
        }
        if ($request->path === '/api/v2/taxonomies') {
            return $this->success($this->reads->taxonomies(), $requestId, true);
        }
        if ($request->path === '/api/v2/media') {
            return $this->success($this->reads->listMedia($request->query), $requestId);
        }
        if ($request->path === '/api/v2/content-health') {
            return $this->success($this->reads->contentHealth(trim((string)($request->query['id'] ?? ''))), $requestId);
        }
        if ($request->path === '/api/v2/menus') {
            return $this->success(['data' => $this->reads->listMenus()], $requestId);
        }

        foreach (['/api/v2/pages/' => 'page', '/api/v2/posts/' => 'post', '/api/v2/menus/' => 'menu', '/api/v2/media/' => 'media'] as $prefix => $kind) {
            if (!str_starts_with($request->path, $prefix)) {
                continue;
            }
            $identifier = rawurldecode(substr($request->path, strlen($prefix)));
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $identifier) !== 1) {
                return $this->error('invalid_identifier', 'The resource identifier is invalid.', 400, $requestId);
            }
            $record = $this->reads->{$kind}($identifier);
            return $record === null
                ? $this->error('not_found', 'The requested resource was not found.', 404, $requestId)
                : $this->success($record, $requestId, true);
        }

        return $this->error('not_found', 'The requested API route was not found.', 404, $requestId);
    }

    private function mutate(Request $request, string $requestId, array $access): Response
    {
        if (!str_contains(strtolower($request->header('Content-Type')), 'application/json')) {
            return $this->error('unsupported_media_type', 'Content-Type must be application/json.', 415, $requestId);
        }
        if (strlen($request->rawBody) > 1100000 || (int)$request->header('Content-Length', '0') > 1100000) {
            return $this->error('payload_too_large', 'Request body exceeds the API limit.', 413, $requestId);
        }
        $input = $request->json();
        if ($input === null || ($input !== [] && array_is_list($input))) {
            return $this->error('invalid_json', 'Request body must be a JSON object.', 400, $requestId);
        }
        $actor = 'token:' . (string)($access['id'] ?? 'unknown');
        if ($request->method === 'POST' && in_array($request->path,['/api/v2/theme-kit/validate','/api/v2/theme-drafts'],true)) {
            if (array_diff(array_keys($input),['definition']) || !is_array($input['definition'] ?? null) || array_is_list($input['definition'])) throw new ContentMutationException('Provide one definition object.','validation_failed',422);
            $drafts = new \Batoi\Press\Application\ThemeDrafts($this->config);
            return $request->path === '/api/v2/theme-kit/validate' ? $this->success($drafts->validate($input['definition']),$requestId) : $this->success($drafts->create($input['definition'],$access,$request->header('Idempotency-Key')),$requestId,false,202);
        }
        if ($request->method === 'POST' && $request->path === '/api/v2/media/uploads') return $this->success($this->mutations->proposeMediaUpload($input, $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        if ($request->method === 'POST' && preg_match('#^/api/v2/media/(asset_[a-f0-9]{24})/proposals$#D', $request->path, $match)) return $this->success($this->mutations->proposeMediaMetadata($match[1], $input, $request->header('If-Match'), $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        if ($request->method === 'POST' && $request->path === '/api/v2/public-settings/proposals') {
            return $this->success($this->mutations->proposePublicSettings($input, $request->header('If-Match'), $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        }
        if ($request->method === 'POST' && $request->path === '/api/v2/widgets/proposals') {
            if (array_keys($input) !== ['widgets'] || !is_array($input['widgets'])) return $this->error('validation_failed', 'Supply an ordered widgets list.', 422, $requestId);
            return $this->success($this->mutations->proposeWidgets($input['widgets'], $request->header('If-Match'), $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        }
        if ($request->method === 'POST' && preg_match('#^/api/v2/menus/([a-z][a-z0-9_-]{0,63})/proposals$#D', $request->path, $match)) {
            $revision = trim($request->header('If-Match'), '" ');
            if (!preg_match('/^[0-9]{1,9}$/D', $revision)) return $this->error('revision_required', 'If-Match must contain the integer menu revision.', 422, $requestId);
            return $this->success($this->mutations->proposeMenu($match[1], $input, (int)$revision, $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        }
        if ($request->method === 'POST' && preg_match('#^/api/v2/proposals/(proposal_[a-f0-9]{32})/restore$#D', $request->path, $match)) {
            if ($input !== []) return $this->error('validation_failed', 'Restoration accepts no content overrides.', 422, $requestId);
            return $this->success($this->mutations->proposeRestoration($match[1], $request->header('If-Match'), $access, $request->header('Idempotency-Key'), $requestId), $requestId, false, 202);
        }
        foreach (['page' => '/api/v2/pages', 'post' => '/api/v2/posts'] as $type => $collection) {
            if ($request->method === 'POST' && $request->path === $collection) {
                $result = $this->mutations->createDraft($type, $input, $actor, $request->header('Idempotency-Key'), $requestId);
                return $this->success($result, $requestId, false, 201);
            }
            if (!str_starts_with($request->path, $collection . '/')) {
                continue;
            }
            $tail = rawurldecode(substr($request->path, strlen($collection . '/')));
            $publish = str_ends_with($tail, '/publish');
            $propose = str_ends_with($tail, '/proposals');
            $identifier = $publish ? substr($tail, 0, -8) : ($propose ? substr($tail, 0, -10) : $tail);
            if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $identifier) !== 1) {
                return $this->error('invalid_identifier', 'The resource identifier is invalid.', 400, $requestId);
            }
            if ($request->method === 'PATCH' && !$publish && !$propose) {
                $result = $this->mutations->updateDraft($type, $identifier, $input, $request->header('If-Match'), $actor, $requestId);
                return $this->success($result, $requestId);
            }
            if ($request->method === 'POST' && $publish) {
                $result = $this->mutations->propose($type, $identifier, [], $request->header('If-Match'), $access, $request->header('Idempotency-Key'), 'publish', $requestId);
                return $this->success($result, $requestId, false, 202);
            }
            if ($request->method === 'POST' && $propose) {
                if (!is_array($input['changes'] ?? null) || array_diff(array_keys($input), ['changes', 'action']) !== []) return $this->error('validation_failed', 'Supply changes and an optional action.', 422, $requestId);
                $result = $this->mutations->propose($type, $identifier, $input['changes'], $request->header('If-Match'), $access, $request->header('Idempotency-Key'), (string)($input['action'] ?? 'retain'), $requestId);
                return $this->success($result, $requestId, false, 202);
            }
        }
        return $this->error('not_found', 'The requested mutation route was not found.', 404, $requestId);
    }

    private function success(array $data, string $requestId, bool $etag = false, int $status = 200): Response
    {
        $headers = $this->headers($requestId);
        if ($etag) {
            $revision = (string)($data['revision'] ?? ('sha256:' . hash('sha256', json_encode($data) ?: '')));
            $headers['ETag'] = '"' . str_replace(['"', '\\'], '', $revision) . '"';
        }
        return Response::json(['data' => $data, 'request_id' => $requestId], $status, $headers);
    }

    private function error(string $code, string $message, int $status, string $requestId, array $headers = [], array $details = []): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return Response::json([
            'error' => $error,
            'request_id' => $requestId,
        ], $status, $this->headers($requestId) + $headers);
    }

    private function requiredScope(Request $request): ?string
    {
        if (HealthReports::isRoute($request->path)) return $request->method === 'GET' ? 'health:read' : null;
        if ($request->path === '/api/v2/theme-kit/validate') return $request->method === 'POST' ? 'theme:read' : null;
        if ($request->path === '/api/v2/theme-drafts') return $request->method === 'POST' ? 'theme:write' : null;
        if ($request->path === '/api/v2/theme-kit' || preg_match('#^/api/v2/theme-drafts/theme_[a-f0-9]{32}$#D',$request->path)) return $request->method === 'GET' ? 'theme:read' : null;
        if ($request->path === '/api/v2/media/uploads' || preg_match('#^/api/v2/media/asset_[a-f0-9]{24}/proposals$#D', $request->path)) return $request->method === 'POST' ? 'media:write' : null;
        if ($request->path === '/api/v2/media' || str_starts_with($request->path, '/api/v2/media/') || str_starts_with($request->path, '/api/v2/media-proposals/')) return $request->method === 'GET' ? 'media:read' : null;
        if ($request->path === '/api/v2/public-settings/proposals') return $request->method === 'POST' ? 'site:write' : null;
        if ($request->path === '/api/v2/public-settings' || str_starts_with($request->path, '/api/v2/settings-proposals/')) return $request->method === 'GET' ? 'site:read' : null;
        if ($request->path === '/api/v2/widgets/proposals') return $request->method === 'POST' ? 'site:write' : null;
        if ($request->path === '/api/v2/widgets' || str_starts_with($request->path, '/api/v2/widget-proposals/')) return $request->method === 'GET' ? 'site:read' : null;
        if (str_starts_with($request->path, '/api/v2/menu-proposals/')) return $request->method === 'GET' ? 'site:read' : null;
        if (preg_match('#^/api/v2/menus/[a-z][a-z0-9_-]{0,63}/proposals$#D', $request->path)) return $request->method === 'POST' ? 'site:write' : null;
        if ($request->path === '/api/v2/activity') return $request->method === 'GET' ? 'audit:read' : null;
        if (str_starts_with($request->path, '/api/v2/proposals/') && $request->method === 'GET') return 'content:read';
        if (str_starts_with($request->path, '/api/v2/proposals/') && $request->method === 'POST') return 'content:write';
        $content = str_starts_with($request->path, '/api/v2/pages') || str_starts_with($request->path, '/api/v2/posts') || str_starts_with($request->path, '/api/v2/media') || $request->path === '/api/v2/taxonomies' || $request->path === '/api/v2/content-health';
        if ($request->method === 'GET') {
            return $content ? 'content:read' : 'site:read';
        }
        if ($content && $request->method === 'PATCH') {
            return 'content:write';
        }
        if ($content && $request->method === 'POST') {
            return str_ends_with($request->path, '/publish') ? 'content:publish' : 'content:write';
        }
        return null;
    }

    private function headers(string $requestId): array
    {
        return [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id' => $requestId,
        ];
    }

    private function requestId(Request $request): string
    {
        $provided = $request->header('X-Request-Id');
        return preg_match('/^[A-Za-z0-9._-]{8,128}$/D', $provided) === 1
            ? $provided
            : 'req_' . bin2hex(random_bytes(12));
    }
}
