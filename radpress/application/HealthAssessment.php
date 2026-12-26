<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Content\{PageRepository, PostRepository, PublicationState};
use Batoi\Press\Core\{Config, FileStore, HtmlContent, MaintenanceMode, Request, Router, RuntimeCapabilities, Theme, ThemeManager};
use Batoi\Press\Security\{CspManager, CspMigration, CspReports, SecurityHeaders};
use Batoi\Press\Update\UpdateHealthCheck;
use Throwable;

final class HealthAssessment
{
    public const MAX_RECORDS = 200;
    private const MAX_BODY = 262144;
    private const TIME_BUDGET = 8;
    private readonly PageRepository $pages;
    private readonly PostRepository $posts;
    private readonly Router $router;
    private readonly string $mount;

    public function __construct(private readonly Config $config)
    {
        $paths = $config->paths();
        $files = new FileStore();
        $html = new HtmlContent($paths, $config->site());
        $this->pages = new PageRepository($paths, $files, $html);
        $this->posts = new PostRepository($paths, $files, $html, snapshotReads: true);
        $this->router = new Router(new Theme($paths, $config->site()), $this->pages, $this->posts, $config);
        $this->mount = (string)parse_url(HealthIdentity::base($config->site()) ?? '', PHP_URL_PATH);
    }

    public function currentFacts(?string $identity): array
    {
        $maintenance = !empty($this->config->site()['maintenance_enabled'])
            || (new MaintenanceMode($this->config->paths()))->active();
        $version = (string)($this->config->update()['current_version'] ?? '');
        return [
            'schema_version' => 1, 'rule_version' => 3, 'installation_id' => $identity,
            'base_url' => HealthIdentity::base($this->config->site()),
            'press_version' => preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][a-z0-9.-]{1,80})?$/iD', $version) ? $version : null,
            'theme_id' => (new ThemeManager($this->config->paths()))->activeSlug($this->config->site()),
            'capabilities' => ['reporting_version' => 1, 'csp_reporting_version' => 1, 'findings_path' => $this->mount . HealthReports::FINDINGS,
                'coverage_path' => $this->mount . HealthReports::COVERAGE, 'max_limit' => 100,
                'batch_limit' => self::MAX_RECORDS, 'inventory_limit' => HealthInventory::MAX_ENTRIES,
                'types' => ['site', 'page', 'post'], 'severities' => ['error', 'warning', 'info'], 'codes' => HealthRules::reportCodes()],
            'maintenance' => $maintenance,
        ];
    }

    public function fingerprint(array $facts, array $inventory): string
    {
        return ContentRevision::for([$facts, $inventory['fingerprint'], $this->config->site(), SecurityHeaders::configured($this->config),
            $inventory['theme_revision'] ?? null, CspManager::permissionStamp($this->config->paths()),
            $this->config->security()['headers'] ?? [], $this->config->integrations()]);
    }

    public function build(array $facts, array $inventory, int $now, array $work = []): array
    {
        $started = $work['started'] ?? $now;
        $expires = min($work['expires'] ?? PHP_INT_MAX, $inventory['next_change'] ?? ($now + 300));
        $progress = ['started' => $started, 'expires' => $expires, 'renders' => $work['renders'] ?? []];
        $population = [];
        $observe = [];
        $findings = [];
        $runtime = $this->runtime();
        $security = SecurityHeaders::configured($this->config);
        $areas = HealthStorage::measure($this->config->paths(), $now);
        if ($runtime['blocker_count'] > 0) {
            $findings[] = $this->finding('runtime_blocker', 'runtime', $runtime['blocker_count'], 0, null, '/admin/health');
        }
        if ($security['configured_csp_mode'] !== 'enforce') {
            $findings[] = $this->finding('csp_not_enforced', 'configuration', $security['configured_csp_mode'], 'review', null, '/admin/security');
        }

        $site = $this->config->site();
        $homeSlug = Router::homepageSlug($site);
        $records = $inventory['records'] ?? null;
        $home = $records['page'][$homeSlug] ?? null;
        $homeState = $records === null ? 'unknown' : $this->homeState($home, $facts['maintenance'], $now);
        $sitemap = $records === null ? null : $this->sitemapPaths($facts['base_url']);
        $rows = [];
        $homepage = [
            'state' => $homeState, 'reason' => $homeState === 'public' ? null : $homeState,
            'target_exists' => $records === null ? null : $home !== null,
            'resolves_public' => $records === null ? null : $homeState === 'public',
            'in_sitemap' => $sitemap === null ? null : isset($sitemap['/']),
            'public_path' => $homeState === 'public' ? $this->mount . '/' : null,
            'admin_path' => $this->mount . '/admin/settings',
            'render' => ['state' => 'unavailable', 'reason' => $homeState === 'public' ? 'render_not_evaluated' : $homeState],
        ];
        if (!in_array($homeState, ['public', 'unknown'], true)) {
            $findings[] = $this->finding('homepage_unavailable', 'routing', $homeState, 'public', null, '/admin/settings');
        }

        $coverage = ['state' => 'unavailable', 'reason' => 'inventory_unavailable', 'eligible' => null, 'evaluated' => 0,
            'affected' => null, 'by_code' => (object)[], 'by_type' => [], 'saved_evaluated' => 0, 'local_render_evaluated' => 0,
            'public_response_evaluated' => 0, 'public_response_targets' => 0,
            'coverage' => null, 'affected_fraction' => null, 'structure' => null, 'observed_at' => self::utc($now)];
        if ($records !== null) {
            $coverage = $this->evaluate($facts, $inventory, $now, $homepage, $findings, $progress, $population, $observe, $sitemap, $rows);
        }
        $sections = ['homepage' => $homepage, 'content' => $coverage, 'runtime' => $runtime, 'security' => $security] + $areas;
        $homeReason = match (true) {
            $records === null => 'inventory_unavailable',
            $homepage['in_sitemap'] === null => 'sitemap_unavailable',
            $homepage['resolves_public'] && $homepage['render']['state'] !== 'complete' => $homepage['render']['reason'],
            default => null,
        };
        $sections['homepage']['assessment_state'] = $records === null ? 'unavailable' : ($homeReason === null ? 'complete' : 'partial');
        $sections['homepage']['assessment_reason'] = $homeReason;
        $complete = $sections['homepage']['assessment_state'] === 'complete'
            && $coverage['state'] === 'complete'
            && $areas['storage']['media']['state'] === 'complete'
            && $areas['storage']['cache']['state'] === 'complete'
            && $facts['base_url'] !== null && $security['configured_csp_mode'] !== 'unknown';
        $summary = $facts + $sections + [
            'state' => $complete ? 'complete' : 'partial', 'reason' => $complete ? null : 'incomplete_sections',
            'assessment_id' => bin2hex(random_bytes(16)), 'observed_at' => self::utc($now),
            'expires_at' => self::utc($progress['expires']),
            'started_at' => self::utc($started), 'in_progress' => $coverage['reason'] === 'assessment_budget',
        ];
        $summary['reporting'] = HealthEvidence::summarize($this->config, $coverage, $rows, $now)
            + HealthOperations::collect($this->config->paths(), time());
        // Operational totals travel only with the owner's existing reporting consent.
        $summary['reporting']['security']['csp'] = $this->cspEvidence($now);
        $order = ['error' => 0, 'warning' => 1, 'info' => 2];
        usort($findings, static fn (array $a, array $b): int => $order[$a['severity']] <=> $order[$b['severity']] ?: strcmp($a['key'], $b['key']));
        $counts = ['error' => 0, 'warning' => 0, 'info' => 0];
        foreach ($findings as $finding) ++$counts[$finding['severity']];
        return ['summary' => $summary + ['finding_counts' => $counts], 'findings' => $findings,
            'work' => $summary['in_progress'] ? $progress : [], 'rows' => $rows, 'population' => $population, 'observe' => $observe];
    }

    private function cspEvidence(int $now): array
    {
        try {
            $manager = new CspManager($this->config->paths());
            $policy = $manager->summary(true);
            $migration = (new CspMigration($this->config))->assess();
            $status = CspMigration::status($policy);
            $blocked = [];
            foreach ((new CspReports($this->config))->recent() as $row) {
                $category = HealthRules::cspCategory($row['directive']);
                $blocked[$category] = ($blocked[$category] ?? 0) + $row['count'];
            }
            $timestamp = static function (mixed $value): ?string {
                return is_string($value) && ($time = strtotime($value)) ? self::utc($time) : null;
            };
            $version = $policy['version'] ?? '';
            $local = SecurityHeaders::configured($this->config)['configured_csp_mode'];
            return $status + [
                'state'=>'complete', 'source'=>'installation', 'observed_at'=>self::utc($now),
                'configured_mode'=>$migration['mode'], 'native_mode'=>$local, 'external_mode'=>'unknown',
                'managed'=>$migration['managed'], 'custom'=>$migration['custom'],
                'theme_version'=>is_string($version) && preg_match('/^\d+\.\d+(?:\.\d+)?(?:[-+][a-z0-9.-]{1,40})?$/iD', $version) ? $version : null,
                'generated_at'=>$timestamp($policy['generated_at'] ?? null),
                'validated_at'=>$timestamp($policy['validated_at'] ?? null),
                'violations_7d'=>array_sum($blocked), 'blocked_by_category'=>(object)$blocked,
                'hosting_review'=>!empty($migration['conflicts']), 'migration_ready'=>$migration['ready'] && $status['compatible'],
                'recommendation'=>$status['compatible'] ? $migration['recommendation'] : 'Review theme dependencies in Press Admin.',
            ];
        } catch (Throwable) {
            return HealthEvidence::unavailable('evidence_unavailable');
        }
    }

    private function evaluate(array $facts, array $inventory, int $now, array &$homepage, array &$findings,
        array &$progress, array &$population, array &$observe, ?array $sitemap, array &$rows): array
    {
        $types = PostRepository::typeKeys($inventory['records']['post']);
        $canRender = false;
        if (isset($inventory['theme_revision']) && !$facts['maintenance'] && $facts['base_url'] !== null && $inventory['renderable'] && class_exists(\DOMDocument::class)) {
            try {
                $canRender = HealthTheme::canRender($this->config->paths(), $facts['theme_id']);
            } catch (Throwable) {
                // An unreadable theme or plugin registry cannot be observed safely.
            }
        }
        $homeSlug = Router::homepageSlug($this->config->site());
        $eligible = ['page' => [], 'post' => []];
        $byType = [];
        $identities = ['page' => [], 'post' => []];
        foreach ($inventory['records'] as $type => $records) {
            $repo = $type === 'page' ? $this->pages : $this->posts;
            foreach ($records as $slug => $record) {
                $slug = (string)$slug;
                if ($facts['maintenance'] || !self::eligible($record, $now)) continue;
                $isHome = $type === 'page' && $slug === $homeSlug;
                $path = $isHome ? '/' : $repo->pathFromCatalog($record, $records);
                if ($type === 'page' && Router::shadowsPage($path, $types)) continue;
                if ($type === 'post' && (!in_array($record['post_type'] ?? 'blog', $types, true)
                    || Router::reservedPostPrefix((string)($record['post_type'] ?? 'blog')))) continue;
                if (strlen($path . $this->mount) > 1024 || !preg_match('~^/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]*$~D', $path)) continue;
                $id = (string)($record['id'] ?? '');
                if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)) $id = 'legacy_' . hash('sha256', $slug);
                $eligible[$type][$slug] = [$type, $slug, $id, $path, $isHome, $record];
                $identities[$type][$id] = ($identities[$type][$id] ?? 0) + 1;
            }
            $byType[$type] = ['eligible' => count($eligible[$type]), 'evaluated' => 0, 'affected' => 0,
                'saved_evaluated' => 0, 'local_render_evaluated' => 0];
        }
        $ordered = array_merge(array_values($eligible['page']), array_values($eligible['post']));
        usort($ordered, static fn (array $a, array $b): int => (int)$b[4] <=> (int)$a[4] ?: strcmp($a[0] . ':' . $a[2] . ':' . $a[1], $b[0] . ':' . $b[2] . ':' . $b[1]));
        $issueCounts = [];
        $affected = [];
        $titleGroups = $descriptionGroups = [];
        $attempted = $samplesUsed = 0;
        $deadline = microtime(true) + self::TIME_BUDGET;
        $samples = new HealthSamples($this->config);
        $revision = $this->fingerprint($facts, $inventory);
        $byCode = [];
        $structure = ['title_present' => 0, 'description_present' => 0, 'canonical_matches' => 0,
            'h1_missing' => 0, 'h1_single' => 0, 'h1_multiple' => 0, 'h2_present' => 0, 'main_present' => 0,
            'images_missing_alt' => 0, 'json_ld_blocks' => 0, 'json_ld_invalid' => 0];
        $jsonTypes = [];
        $reason = null;
        $canObserve = isset($inventory['theme_revision']) && str_starts_with($facts['base_url'] ?? '', 'https://')
            && class_exists(\DOMDocument::class);
        $renderReason = $canRender ? null : (!class_exists(\DOMDocument::class) ? 'parser_unavailable' :
            (!$inventory['renderable'] ? 'render_input_budget' : ($facts['base_url'] === null ? 'invalid_base_url' : 'theme_or_extensions_not_verified')));
        foreach ($ordered as $slot => [$type, $slug, $id, $path, $isHome, $saved]) {
            $key = $type . ':' . $id;
            if ($identities[$type][$id] > 1) {
                $reason ??= 'duplicate_record_identity';
                continue;
            }
            $population[$key] = 'pending';
            $rows[$key] = ['public_path' => $this->mount . $path, 'observed_at' => null, 'seo' => null, 'aeo' => null];
            if (!$canRender && $canObserve) $observe[$slot] = $path;
            $previous = $progress['renders'][$slot] ?? null;
            if (!$previous && ($attempted >= self::MAX_RECORDS || ($attempted > 0 && microtime(true) >= $deadline))) {
                $reason = 'assessment_budget';
                continue;
            }
            $entity = ['type' => $type, 'slug' => $slug, 'id' => $id, 'path' => $path];
            $recordIssues = [];
            ++$byType[$type]['evaluated'];
            ++$byType[$type]['saved_evaluated'];
            if (HealthRules::missingSavedDescription($saved)) {
                $recordIssues[] = $this->finding('missing_seo_description', 'saved_content', false, true, $entity);
            }
            $render = $previous ?? ['state' => 'unavailable', 'reason' => $renderReason ?? 'render_input_budget'];
            if (!$previous) {
                ++$attempted;
                if ($canRender && $saved['_body_bytes'] <= self::MAX_BODY && $this->boundedDependencies($saved, $type)) {
                    $render = $this->render($facts, $path);
                    $render['observed_at'] = self::utc(time());
                    if ($render['state'] === 'complete') $render['method'] = 'verified_theme';
                }
            }
            if (isset($observe[$slot])) {
                $sample = $samples->sample($slot, $path, $revision, $now);
                if ($sample) {
                    $render = ['state' => 'complete', 'reason' => null, 'method' => 'public_response',
                        'observed_at' => self::utc($sample['at']), 'facts' => $sample['facts']];
                    $progress['expires'] = min($progress['expires'], $sample['expires']);
                    ++$samplesUsed;
                } else {
                    $render['reason'] = 'awaiting_public_response';
                }
            }
            $progress['renders'][$slot] = $render;
            $population[$key] = $render['method'] ?? 'saved_only';
            $included = $sitemap === null ? null : isset($sitemap[$path]);
            $rows[$key] = HealthEvidence::row($this->mount . $path, $included, $render, !HealthRules::missingSavedDescription($saved));
            if ($render['state'] === 'complete') {
                ++$byType[$type]['local_render_evaluated'];
                $rendered = $render['facts'];
                foreach (['title_present', 'description_present', 'canonical_matches', 'h2_present', 'main_present',
                    'images_missing_alt', 'json_ld_blocks', 'json_ld_invalid'] as $metric) {
                    $structure[$metric] += (int)$rendered[$metric];
                }
                $headingMetric = match ($rendered['h1_count']) { 0 => 'h1_missing', 1 => 'h1_single', default => 'h1_multiple' };
                ++$structure[$headingMetric];
                foreach ($rendered['json_ld_types'] as $typeName) {
                    if (count($jsonTypes) >= 50 && !isset($jsonTypes[$typeName])) continue;
                    $jsonTypes[$typeName] = ($jsonTypes[$typeName] ?? 0) + 1;
                }
                $excluded = in_array($rendered['robots'], ['noindex','conflict'], true);
                $rows[$key]['tag_output'] = $rendered['tag_output'];
                if ($excluded) $recordIssues = [];
                if ($included && $excluded) $recordIssues[] = $this->finding('sitemap_noindex', 'routing', true, false, $entity);
                if ($included && $rendered['canonical_count'] && !$rendered['canonical_matches']) {
                    $recordIssues[] = $this->finding('sitemap_canonical', 'routing', 'mismatch', 'canonical_url', $entity);
                }
                if ($included === false && !$excluded && $rendered['canonical_matches']) {
                    $recordIssues[] = $this->finding('sitemap_missing', 'routing', false, true, $entity);
                }
                foreach (HealthRules::renderIssues($rendered) as $code => [$observed, $expected]) {
                    if ($excluded && in_array($code, ['canonical_missing','description_missing','json_ld_missing'], true)) continue;
                    $recordIssues[] = $this->finding($code, 'local_render', $observed, $expected, $entity);
                }
                if (!$excluded && $rendered['_description_key'] !== null) $descriptionGroups[$rendered['_description_key']][] = $entity;
                if (!$excluded && $rendered['_title_key'] !== null) $titleGroups[$rendered['_title_key']][] = $entity;
                unset($render['facts']['_title_key'], $render['facts']['_description_key']);
            }
            if ($render['state'] !== 'complete') $reason ??= $render['reason'];
            if ($isHome) {
                $homepage['admin_path'] = $this->adminPath($entity);
                $homepage['render'] = $render;
                if ($render['reason'] === 'render_failed') {
                    $homepage['state'] = 'render_failure';
                    $homepage['reason'] = 'render_failed';
                    $recordIssues[] = $this->finding('homepage_render_failed', 'local_render', 'failed', 'rendered', $entity, '/admin/themes');
                }
            }
            $issueCounts[$key] = $recordIssues;
        }
        foreach ($titleGroups as $group) {
            if (count($group) < 2) continue;
            foreach ($group as $entity) $issueCounts[$entity['type'] . ':' . $entity['id']][] =
                $this->finding('title_duplicate', 'local_render', count($group), 1, $entity);
        }
        foreach ($descriptionGroups as $group) {
            if (count($group) < 2) continue;
            foreach ($group as $entity) $issueCounts[$entity['type'] . ':' . $entity['id']][] =
                $this->finding('description_duplicate', 'local_render', count($group), 1, $entity);
        }
        foreach ($issueCounts as $key => $issues) {
            foreach ($issues as $finding) {
                if ($finding['source'] === 'local_render') $finding['evaluation'] = $population[$key];
                $findings[] = $finding;
                $code = $finding['code'];
                $byCode[$code] = ($byCode[$code] ?? 0) + 1;
                if ($finding['severity'] !== 'info') $affected[$key] = $finding['entity_type'];
            }
        }
        foreach ($affected as $type) ++$byType[$type]['affected'];
        ksort($byCode);
        $total = count($ordered);
        $evaluated = array_sum(array_column($byType, 'evaluated'));
        ksort($jsonTypes);
        $rendered = array_sum(array_column($byType, 'local_render_evaluated'));
        return [
            'state' => $reason === null ? 'complete' : 'partial', 'reason' => $reason,
            'eligible' => $total, 'evaluated' => $evaluated, 'affected' => $evaluated === 0 ? null : count($affected),
            'by_code' => (object)$byCode, 'by_type' => $byType,
            'saved_evaluated' => $evaluated, 'local_render_evaluated' => $rendered,
            'public_response_evaluated' => $samplesUsed, 'public_response_targets' => count($observe),
            'structure' => $rendered === 0 ? null : $structure + ['json_ld_types' => (object)$jsonTypes],
            'coverage' => $total === 0 ? null : $evaluated / $total,
            'affected_fraction' => $evaluated === 0 ? null : count($affected) / $evaluated,
            'observed_at' => self::utc($now),
        ];
    }

    private function sitemapPaths(?string $base): ?array
    {
        if ($base === null) return null;
        try {
            $response = $this->router->dispatch(new Request('GET', '/sitemap.xml', [], [], []));
            if ($response->status() !== 200 || strlen($response->content()) > 4194304) return null;
            preg_match_all('~<loc>([^<]+)</loc>~', $response->content(), $matches);
            $paths = [];
            foreach ($matches[1] as $encoded) {
                $url = html_entity_decode($encoded, ENT_XML1, 'UTF-8');
                if (str_starts_with($url, $base . '/')) $paths[substr($url, strlen($base))] = true;
            }
            return $paths;
        } catch (Throwable) {
            return null;
        }
    }

    private function render(array $facts, string $path): array
    {
        // This is the public route and active PHP theme, without HTTP, plugins, image warming or form actions.
        $original = $_SERVER;
        $level = ob_get_level();
        $_SERVER = ['SCRIPT_NAME' => $this->mount . '/index.php', 'REQUEST_URI' => $this->mount . $path,
            'REQUEST_METHOD' => 'GET', 'HTTPS' => 'on'];
        try {
            ob_start();
            $response = $this->router->dispatch(new Request('GET', $path, [], [], $_SERVER));
            if ($response->status() !== 200) return ['state' => 'unavailable', 'reason' => 'render_failed'];
            $structure = HealthRules::inspect($response->content(), $facts['base_url'] . $path, false,
                array_change_key_case($response->headers())['x-robots-tag'] ?? '');
            return $structure === null ? ['state' => 'unavailable', 'reason' => 'render_output_budget']
                : ['state' => 'complete', 'reason' => null, 'facts' => $structure];
        } catch (Throwable) {
            return ['state' => 'unavailable', 'reason' => 'render_failed'];
        } finally {
            while (ob_get_level() > $level) ob_end_clean();
            $_SERVER = $original;
        }
    }

    private function boundedDependencies(array $record, string $type): bool
    {
        if ($record['_has_blocks'] ?? false) {
            $file = $this->config->paths()->contentPath($type . 's/' . $record['slug'] . '/meta.json');
            if (is_link($file) || !is_file($file) || filesize($file) > 65536) return false;
            $record = (new FileStore())->readJson($file);
        }
        foreach ((array)($record['blocks'] ?? []) as $block) {
            if (!$this->boundedBlock($block)) return false;
        }
        if ($type === 'post' && !empty($this->config->site()['comments_enabled']) && empty($record['comments_closed'])) {
            $key = \Batoi\Press\Content\CommentRepository::postKey($record);
            $file = $this->config->paths()->contentPath('comments/' . $key . '.json');
            if (is_link($file) || (is_file($file) && (!is_readable($file) || filesize($file) > self::MAX_BODY))) return false;
        }
        return true;
    }

    private function boundedBlock(mixed $block): bool
    {
        if (!is_array($block) || !in_array($block['type'] ?? 'html', ['html', 'grid', 'gallery', 'posts', 'products', 'widget'], true)) return false;
        foreach ((array)($block['cells'] ?? []) as $cell) {
            if (!is_array($cell) || ($cell['type'] ?? '') === 'grid' || !$this->boundedBlock($cell)) return false;
        }
        return true;
    }

    private static function eligible(array $record, int $now): bool
    {
        return PublicationState::isPublic($record, $now) && empty($record['restricted']) && empty($record['password'])
            && ($record['visibility'] ?? 'public') === 'public';
    }

    private function homeState(?array $record, bool $maintenance, int $now): string
    {
        if ($maintenance) return 'maintenance';
        if ($record === null) return 'missing';
        if (self::eligible($record, $now)) return 'public';
        if (!in_array(PublicationState::normalize($record['status'] ?? ''), ['scheduled', 'published'], true)) return 'unpublished';
        $until = strtotime((string)($record['unpublish_at'] ?? ''));
        if ($until !== false && $until <= $now) return 'expired';
        $from = strtotime((string)($record['publish_at'] ?? $record['published_at'] ?? ''));
        return ($from !== false && $from > $now) || ($record['status'] ?? '') === 'scheduled' ? 'scheduled' : 'unpublished';
    }

    private function runtime(): array
    {
        $capabilities = [];
        $blockers = 0;
        foreach (RuntimeCapabilities::definitions() as $id => [, $requirement]) {
            $ok = RuntimeCapabilities::available($id);
            $capabilities[$id] = ['available' => $ok, 'requirement' => $requirement];
            if ($requirement === 'core' && !$ok) ++$blockers;
        }
        $writable = (new UpdateHealthCheck($this->config->paths()))->writableAreas();
        return ['state' => 'complete', 'reason' => null, 'capabilities' => $capabilities,
            'writable_areas' => $writable, 'blocker_count' => $blockers + count(array_filter($writable, static fn (bool $ok): bool => !$ok))];
    }

    private function finding(string $code, string $source, mixed $observed, mixed $expected, ?array $entity = null, ?string $destination = null): array
    {
        [$severity, $action] = HealthRules::RULES[$code];
        $type = $entity['type'] ?? 'site';
        return ['key' => $type . ':' . ($entity['id'] ?? '-') . ':' . $source . ':' . $code,
            'code' => $code, 'severity' => $severity, 'source' => $source, 'entity_type' => $type,
            'entity_id' => $entity['id'] ?? null, 'public_path' => $entity === null ? null : $this->mount . $entity['path'],
            'observed' => $observed, 'expected' => $expected, 'action' => $action,
            'admin_path' => $destination === null ? $this->adminPath($entity) : $this->mount . $destination];
    }

    private function adminPath(array $entity): string
    {
        return $this->mount . '/admin/' . $entity['type'] . 's/edit/' . rawurlencode($entity['slug']);
    }

    public static function utc(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
