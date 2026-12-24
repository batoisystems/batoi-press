<?php
declare(strict_types=1);
namespace Batoi\Press\Admin;

use Batoi\Press\Application\{ContentMutationException, HealthReports, HealthRules};
use Batoi\Press\Core\{Config, Request, Response, AssetResponse, View};
use Batoi\Press\Security\{AdminAccess, Csrf};
use Batoi\Press\Update\UpdateHealthCheck;

final class HealthController
{
    public function __construct(private readonly Config $config, private readonly array $user) {}
    public function index(?Request $request = null, ?Csrf $csrf = null): Response
    {
        if (!in_array(AdminAccess::role($this->user), ['owner', 'admin'], true)) return Response::html('Forbidden', 403)->withHeader('Cache-Control', 'private, no-store');
        $resources = AdminLayout::buttonLink('Read about the 13 checks', 'https://www.batoi.com/blogs/developers/website-health-checks-seo-aeo-security', 'file', true, newTab: true)
            . AdminLayout::buttonLink('Watch Learn in Two Minutes', 'https://www.youtube.com/watch?v=LwJfd1UNzxw', 'play', true, newTab: true)
            . AdminLayout::buttonLink('Download checklist (PDF)', AssetResponse::CHECKLIST_DOWNLOAD, 'download', true, download: true);
        $body = AdminLayout::pageHeader('Hosting Health', 'Review the installation and its public content.', $resources);
        if ($request !== null && $csrf !== null) $body .= $this->report($request, $csrf);
        if (AdminAccess::role($this->user) === 'owner') {
            $body .= '<p>Assessment freshness is independent of Studio access. <a href="/admin/connections">Check reporting in Connections</a>.</p>';
        }
        $body .= '<h2>Hosting diagnostics</h2>';
        $rows = (new UpdateHealthCheck($this->config->paths()))->hosting();
        $rows[] = ['name' => 'Public asset Cache-Control', 'status' => 'Application policy', 'help' => AssetResponse::policy($this->config->site())];
        $rows[] = ['name' => 'Verified theme fingerprint Cache-Control', 'status' => 'Application policy', 'help' => AssetResponse::policy($this->config->site(), true)];
        $rows[] = ['name' => 'Private asset requests', 'status' => 'Application policy', 'help' => 'Authorization disables storage. Selected public assets allow brief browser reuse with cookies.'];
        $rows[] = ['name' => 'Compression', 'status' => 'Not verified', 'help' => 'PHP compression setting: ' . ((bool)ini_get('zlib.output_compression') ? 'enabled' : 'disabled') . '. Inspect actual Content-Encoding and Vary headers in the browser; hosting/CDN behavior cannot be established locally.'];
        $body .= '<div class="bp-table-wrap bp-list-wrap"><table class="bp-table"><thead><tr><th scope="col">Check</th><th scope="col">Status</th><th scope="col">Action / result</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $body .= '<tr>';
            $body .= '<td>' . View::text($row['name']) . '</td><td data-label="Status">' . View::text($row['status'])
                . '</td><td>' . View::text($row['help']) . '</td>';
            $body .= '</tr>';
        }
        $body .= '</tbody></table></div><p>Application cache policies above apply to PHP-served public assets. Direct static files and reverse proxies may use different headers; verify those in your browser.</p>';
        return Response::html(AdminLayout::render('Hosting Health', $body))->withHeader('Cache-Control', 'private, no-store');
    }

    public function refresh(Request $request, Csrf $csrf): Response
    {
        if (!in_array(AdminAccess::role($this->user), ['owner', 'admin'], true)) return Response::html('Forbidden', 403);
        if (!$csrf->validate($request->input('csrf_token'))) return Response::html(AdminLayout::message('Hosting Health', 'Security token expired. Reload Hosting Health and try again.', true), 400);
        try {
            $automatic = ($request->post['mode'] ?? '') === 'due';
            if ($automatic && session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $summary = (new HealthReports($this->config))->refresh($automatic);
            if ($automatic) {
                return Response::json(['assessment_id' => $summary['assessment_id'], 'in_progress' => $summary['in_progress'],
                    'evaluated' => $summary['content']['evaluated'], 'eligible' => $summary['content']['eligible']])
                    ->withHeader('Cache-Control', 'private, no-store');
            }
            return Response::redirect('/admin/health', 303);
        } catch (\Throwable) {
            return Response::html(AdminLayout::message('Hosting Health', 'The assessment could not finish. Check storage permissions and retry after other updates finish.', true), 503);
        }
    }

    private function report(Request $request, Csrf $csrf): string
    {
        $reports = new HealthReports($this->config);
        try {
            $summary = $reports->summary(AdminAccess::role($this->user) === 'owner');
        } catch (\Throwable) {
            $summary = ['assessment_id' => null, 'reason' => 'snapshot_unavailable'];
        }
        $html = '<section class="bp-admin-section bp-health-overview"><header><div><h2>Public content assessment</h2><p>Local evidence for Studio and site editors.</p></div>'
            . '<form method="post" action="/admin/health/refresh" data-bp-health-tick data-assessment="'
            . View::text($summary['assessment_id'] ?? '') . '">' . $csrf->field()
            . AdminLayout::submitButton(!empty($summary['in_progress']) ? 'Continue assessment' : 'Refresh assessment', 'refresh', 'class="bp-button"')
            . '</form></header><p role="status" data-bp-health-progress></p>';
        $refresh = '<details><summary>Automatic refresh</summary><p>Opening Dashboard or Hosting Health checks for new work. '
            . 'Reports refresh after changes or six hours. For unattended checks, run this command every five minutes from the installation root.</p>'
            . '<code>php radpress/application/cli/refresh-health-report.php --due</code></details>';
        if ($summary['assessment_id'] === null) {
            return $html . '<p role="status" data-bp-health-outdated>' . View::text(match ($summary['reason']) {
                'assessment_missing' => 'No assessment has run yet.',
                'assessment_changed' => 'Content or settings changed. Refresh to see current findings.',
                'assessment_stale' => 'The last assessment expired. Refresh for current findings.',
                default => 'The current assessment is unavailable. Refresh or review the hosting diagnostics.',
            }) . '</p>' . $refresh . '</section>';
        }
        $content = $summary['content'];
        $home = $summary['homepage'];
        $targets = $content['public_response_targets'] ?? 0;
        $checked = $content['public_response_evaluated'] ?? null;
        $html .= '<p>Last assessment <time datetime="' . View::text($summary['observed_at']) . '">'
            . View::text(str_replace(['T', 'Z'], [' ', ' UTC'], $summary['observed_at'])) . '</time> · '
            . View::text(ucfirst($summary['state'])) . '</p><dl class="bp-admin-stats">'
            . AdminLayout::statCard('Home page', ucfirst(str_replace('_', ' ', $home['state'])),
                (($home['render']['method'] ?? '') === 'public_response' ? 'Public response ' : 'Local render ') . $home['render']['state'] . '.')
            . AdminLayout::statCard('Content coverage', match ($content['eligible']) {
                null => 'Unavailable',
                0 => 'No eligible records',
                default => $content['evaluated'] . ' / ' . $content['eligible'],
            }, $content['local_render_evaluated'] . ' rendered. ' . match ($content['reason']) {
                null => '',
                'assessment_budget' => 'More records pending.',
                'awaiting_public_response' => 'Waiting for public visits.',
                default => ucfirst(str_replace('_', ' ', $content['reason'])) . '.',
            }, coverage: [$content['evaluated'], $content['eligible']]);
        if ($targets > 0) {
            $html .= AdminLayout::statCard('Public response checks', $checked === null ? 'Unavailable' : "$checked / $targets", 'Routes checked during public visits.',
                coverage: [$checked, $targets]);
        }
        $html .= AdminLayout::statCard('Runtime blockers', (string)$summary['runtime']['blocker_count'], 'See hosting diagnostics.')
            . '</dl>';
        if ($summary['in_progress']) {
            $html .= '<p data-bp-health-outdated>Assessment in progress. Keep this page open to continue, or return later to resume.</p>';
        }
        if ($targets > 0) {
            $html .= '<p>' . ($checked < $targets
                ? 'To complete public response checks, open missing pages in a signed-out, cookie-free browser, then refresh the assessment. ' : '')
                . 'Press stores structural checks only.</p>';
        }
        $html .= $refresh . '</section>' . $this->evidence($summary['reporting']);
        $comparison = $summary['comparison'];
        if ($comparison['state'] === 'complete') {
            $html .= '<p><strong>Since the last complete assessment</strong> · ' . (int)$comparison['new'] . ' new · '
                . (int)$comparison['persistent'] . ' persistent · ' . (int)$comparison['resolved'] . ' resolved · '
                . (int)$comparison['out_of_scope'] . ' out of scope</p>';
        } else {
            $html .= '<p>Changes are compared after two complete assessments outside maintenance.</p>';
        }
        $html .= '<section class="bp-admin-section bp-health-findings"><header><div><h2>Findings</h2><p>'
            . (int)$summary['finding_counts']['error'] . ' errors · ' . (int)$summary['finding_counts']['warning'] . ' warnings · '
            . (int)$summary['finding_counts']['info'] . ' informational</p></div></header>';
        $query = array_intersect_key($request->query, array_flip(['type', 'severity', 'code', 'cursor']));
        try {
            $filters = HealthReports::filters($query);
            $page = $reports->findings($query + ['assessment_id' => $summary['assessment_id'], 'limit' => 20]);
        } catch (ContentMutationException $error) {
            return $html . '<p role="status">' . View::text($error->getMessage()) . '</p>'
                . AdminLayout::buttonLink('Reset filters', '/admin/health', 'back', true) . '</section>';
        }
        $html .= '<form method="get" action="/admin/health" class="bp-form"><div class="bp-form-grid">'
            . self::select('Content type', 'type', $filters['type'], ['site', 'page', 'post'])
            . self::select('Severity', 'severity', $filters['severity'], ['error', 'warning', 'info'])
            . self::select('Issue', 'code', $filters['code'], HealthRules::reportCodes())
            . '</div>' . AdminLayout::submitButton('Apply filters', 'filter') . '</form>';
        if ($page['items'] === []) return $html . '<p>No matching findings.</p></section>';
        $html .= '<div class="bp-table-wrap bp-list-wrap"><table class="bp-table"><thead><tr><th scope="col">Severity</th><th scope="col">Issue</th><th scope="col">Affected route</th><th scope="col">Action</th></tr></thead><tbody>';
        foreach ($page['items'] as $finding) {
            $destination = $finding['admin_path'];
            $label = match (true) {
                str_ends_with($destination, '/admin/security') => 'Review security',
                str_ends_with($destination, '/admin/settings') => 'Review settings',
                str_ends_with($destination, '/admin/themes') => 'Review theme',
                str_contains($destination, '/admin/pages/edit/') => 'Edit page',
                str_contains($destination, '/admin/posts/edit/') => 'Edit post',
                default => 'Review diagnostics',
            };
            $html .= '<tr><td><span class="bp-status-label" data-severity="' . View::text($finding['severity']) . '">'
                . View::text(ucfirst($finding['severity'])) . '</span></td><td>'
                . View::text(str_replace('_', ' ', $finding['code'])) . '<small>'
                . View::text(str_replace('_', ' ', $finding['evaluation'] ?? $finding['source'])) . '</small></td><td data-label="Route">'
                . View::text($finding['public_path'] ?? 'Installation') . '</td><td>'
                . AdminLayout::buttonLink($label, $destination, 'edit', true) . '<small>'
                . View::text($finding['action']) . '</small></td></tr>';
        }
        $html .= '</tbody></table></div>';
        if (!isset($query['cursor']) && $page['end']) return $html . '</section>';
        $html .= '<div class="bp-form-actions">';
        if (isset($query['cursor'])) $html .= AdminLayout::buttonLink('First page', '/admin/health?' . http_build_query($filters), 'back', true);
        if (!$page['end']) $html .= AdminLayout::buttonLink('Next page', '/admin/health?' . http_build_query($filters + ['cursor' => $page['next_cursor']]), 'next', true);
        return $html . '</div></section>';
    }

    private function evidence(array $report): string
    {
        $seo = $report['seo'] + ['in_sitemap' => null, 'sitemap_evaluated' => null];
        $aeo = $report['aeo'] + ['supported_records' => null, 'evaluated' => null];
        $analytics = $report['analytics'] + ['tag_records' => null, 'evaluated' => null];
        $setup = match ($analytics['configured'] ?? null) {
            true => 'Configured',
            false => $analytics['reason'] === 'invalid_configuration' ? 'Invalid' : 'Disabled',
            default => 'Unknown',
        };
        $ratio = static fn ($n, $total): string => $n === null || !$total ? 'Unavailable' : "$n / $total";
        $html = '<section class="bp-admin-section"><header><h2>Reporting evidence</h2></header><dl class="bp-admin-stats">'
            . AdminLayout::statCard('Local sitemap', $ratio($seo['in_sitemap'], $seo['sitemap_evaluated']),
                'URLs included · ' . ($seo['noindex'] ?? 'Unknown') . ' marked noindex',
                coverage: [$seo['in_sitemap'], $seo['sitemap_evaluated']])
            . AdminLayout::statCard('Structured data', $ratio($aeo['supported_records'], $aeo['evaluated']),
                'Records with supported types · ' . ($aeo['incomplete_records'] ?? 'N/A') . ' incomplete',
                coverage: [$aeo['supported_records'], $aeo['evaluated']])
            . AdminLayout::statCard('Analytics tag', $ratio($analytics['tag_records'], $analytics['evaluated']),
                'Records with tag · ' . $setup, coverage: [$analytics['tag_records'], $analytics['evaluated']])
            . '</dl><p>Local checks and anonymous HTML samples cannot establish search position, AI citations or visits.</p>'
            . '<details><summary>Sources and limitations</summary><dl class="bp-studio-facts">';
        foreach (['seo'=>'SEO', 'aeo'=>'Answer visibility', 'analytics'=>'Analytics', 'security'=>'Security history',
            'backups'=>'Update backups', 'forms'=>'Forms'] as $key => $title) {
            if (AdminAccess::role($this->user) !== 'owner' && in_array($key, ['security','forms','backups'], true)) continue;
            $section = $report[$key];
            $details = [$section['state'], $section['source'], $section['reason']];
            if (isset($section['daily'])) {
                $details[] = count($section['daily']) . ' UTC days from ' . substr($section['covered_from'], 0, 10);
                foreach (array_keys($section['daily'][0]) as $metric) {
                    if ($metric !== 'date') $details[] = ($metric === 'lockouts' ? 'rate-limit blocks' : $metric) . ' ' . array_sum(array_column($section['daily'], $metric));
                }
            }
            if (isset($section['queue'])) $details[] = 'Queue · ' . $section['queue']['pending'] . ' pending, ' . $section['queue']['failed'] . ' failed';
            if (isset($section['archive_check'])) $details[] = $section['archive_check'] . ' ' . ($section['latest_success_at'] ?? '');
            $html .= '<div><dt>' . $title . '</dt><dd>' . View::text(str_replace('_', ' ', implode(' · ', array_filter($details)))) . '</dd></div>';
        }
        return $html . '</dl><p>Structured checks apply to supported markup only. Audit counts cover retained events. '
            . 'A backup archive does not verify recovery. Delivery counts describe transport outcomes.</p></details></section>';
    }

    private static function select(string $label, string $name, string $selected, array $values): string
    {
        $html = '<label>' . View::text($label) . '<select name="' . View::text($name) . '"><option value="">All</option>';
        foreach ($values as $value) {
            $html .= '<option value="' . View::text($value) . '"' . ($selected === $value ? ' selected' : '') . '>'
                . View::text(ucfirst(str_replace('_', ' ', $value))) . '</option>';
        }
        return $html . '</select></label>';
    }
}
