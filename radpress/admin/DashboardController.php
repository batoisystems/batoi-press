<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Content\PageRepository;
use Batoi\Press\Content\PostRepository;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Security\AdminAccess;
use Batoi\Press\Core\Cache;
use Batoi\Press\Core\Config;
use Batoi\Press\Core\Paths;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\Csrf;

final class DashboardController
{
    public function __construct(
        private readonly Config $config,
        private readonly PageRepository $pages,
        private readonly PostRepository $posts,
        private readonly Csrf $csrf,
        private readonly array $user
    ) {
    }

    public function index(): Response
    {
        $paths = $this->config->paths();
        $site = $this->config->site();
        $update = $this->config->update();
        $pages = $this->pages->metadata();
        $posts = $this->posts->metadata();
        $role = AdminAccess::role($this->user);
        $canPages = AdminAccess::canAccess($this->user, '/admin/pages');
        $canPosts = AdminAccess::canAccess($this->user, '/admin/posts');
        if (!$canPages) $pages = array_filter($pages, [PublicationState::class, 'isPublic']);
        $posts = $canPosts ? AdminAccess::filterManageablePosts($this->user, $posts) : array_filter($posts, [PublicationState::class, 'isPublic']);
        $visible = static fn(array $row): bool => ($row['status'] ?? '') !== 'trashed';
        $pages = array_filter($pages, $visible);
        $posts = array_filter($posts, $visible);

        $actions = '';
        if ($canPages) $actions .= AdminLayout::buttonLink('Create Page', '/admin/pages/new', 'file-plus');
        if ($canPosts) $actions .= AdminLayout::buttonLink('Create Post', '/admin/posts/new', 'edit', $canPages);
        if (AdminAccess::canAccess($this->user, '/admin/media/upload', 'POST')) {
            $actions .= AdminLayout::buttonLink('Upload Media', '/admin/media?upload=1', 'upload', true);
        }
        $body = AdminLayout::pageHeader('Dashboard',
            $canPosts ? 'Review recent content and manage publishing.' : 'Review recent content and publishing activity.', $actions);

        $canOperate = AdminAccess::canAccess($this->user, '/admin/health/refresh', 'POST');
        if ($canOperate) {
            $body .= '<form hidden data-bp-health-tick method="post" action="/admin/health/refresh">' . $this->csrf->field() . '</form>';
        }
        $counts = [];
        foreach (['published', 'draft', 'in_review'] as $status) {
            $counts[$status] = ['pages' => $this->countStatus($pages, $status), 'posts' => $this->countStatus($posts, $status)];
        }
        $body .= '<dl class="bp-admin-stats bp-dashboard-stats">';
        $body .= AdminLayout::statCard('Published pages', (string)$counts['published']['pages'],
            links: $canPages ? ['/admin/pages' => 'Manage pages'] : []);
        $body .= AdminLayout::statCard($role === 'author' ? 'My published posts' : 'Published posts', (string)$counts['published']['posts'],
            links: $canPosts ? ['/admin/posts' => 'Manage posts'] : []);
        if ($canPosts) {
            foreach (['draft' => 'Drafts', 'in_review' => 'Awaiting review'] as $status => $label) {
                $links = [];
                foreach ($counts[$status] as $type => $count) {
                    if ($type === 'pages' && !$canPages) continue;
                    $links['/admin/' . $type . '?status=' . $status] = $count . ' ' . ($count === 1 ? rtrim($type, 's') : $type);
                }
                $body .= AdminLayout::statCard($label, (string)array_sum($counts[$status]), links: $links);
            }
        }
        $body .= '</dl>';

        $home = (string)($site['homepage'] ?? 'home');
        $links = '';
        if ($canPages && in_array($home, array_column($pages, 'slug'), true)) {
            $links .= AdminLayout::buttonLink('Edit homepage', '/admin/pages/edit/' . rawurlencode($home), 'edit', true);
        }
        foreach (['/admin/menus'=>['Menus','list'], '/admin/widgets'=>['Widgets','grid'],
            '/admin/themes/customize?theme=' . rawurlencode((string)($site['theme'] ?? 'default'))=>['Customize theme','paintbrush'],
            '/admin/settings'=>['Settings','settings'], '/admin/security'=>['Account security','shield']] as $href=>[$label,$icon]) {
            if (AdminAccess::canAccess($this->user, (string)parse_url($href, PHP_URL_PATH))) {
                $links .= AdminLayout::buttonLink($label, $href, $icon, true);
            }
        }
        $body .= '<nav class="bp-dashboard-links" aria-label="Quick actions">' . $links . '</nav>';

        $review = static fn(array $row): bool => ($row['status'] ?? '') === 'in_review';
        $panels = '';
        foreach (['pages' => array_filter($pages, $review), 'posts' => array_filter($posts, $review)] as $type => $records) {
            if ($records) $panels .= $this->contentPanel(ucfirst($type) . ' awaiting review', $records, $type, true, true);
        }
        if ($panels !== '') $body .= '<div class="bp-dashboard-columns">' . $panels . '</div>';
        $body .= '<div class="bp-dashboard-columns">'
            . $this->contentPanel('Recent pages', $pages, 'pages', $canPages)
            . $this->contentPanel($role === 'author' ? 'My recent posts' : 'Recent posts', $posts, 'posts', $canPosts)
            . '</div>';

        if ($canOperate) {
            $body .= '<div class="bp-dashboard-columns">' . $this->contentMixChart($counts)
                . $this->operationsPanel((new Cache($paths))->status(), $paths, $update) . '</div>';
        }
        $body .= '<details class="bp-admin-section"><summary>Publishing and operations guide</summary>';
        $workflow = '<div class="bp-workflow-grid">';
        $workflow .= $this->workflowStep('1', 'Draft', 'Create pages or posts and keep them in draft until ready.', 'complete');
        $workflow .= $this->workflowStep('2', 'Review', 'Check SEO metadata, navigation placement, and media links.', 'current');
        $workflow .= $this->workflowStep('3', 'Publish', 'Switch status to published and verify the public route.', 'idle');
        $workflow .= $this->workflowStep('4', 'Maintain', 'Back up, update, export, and monitor audit events.', 'idle');
        $workflow .= '</div>';
        $body .= AdminLayout::section('Publishing Workflow', $workflow, 'A compact operating path for content teams.');

        $guidance = '<div class="bp-admin-guidance-grid">';
        $guidance .= $this->guidanceCard('Daily operation', 'Review recent content, publish approved changes, and verify public routes after saves.', 'check');
        $guidance .= $this->guidanceCard('Maintenance', 'Use cache, export, updates, and audit tools after template edits or release work.', 'settings');
        $guidance .= $this->guidanceCard('Governance', 'Keep users limited to required roles and review audit events for sensitive activity.', 'shield');
        $guidance .= '</div>';
        $body .= AdminLayout::section('Operating Guide', $guidance, 'Recommended admin-console rhythm for publishing and site operations.');
        $body .= '</details>';

        return Response::html(AdminLayout::render('Dashboard', $body, 'bp-admin bp-uif-surface bp-dashboard'));
    }

    private function workflowStep(string $number, string $title, string $description, string $state): string
    {
        return '<div class="bp-workflow-step is-' . $this->e($state) . '"><span>' . $this->e($number) . '</span><div><strong>' . $this->e($title) . '</strong><p>' . $this->e($description) . '</p></div></div>';
    }

    private function guidanceCard(string $title, string $description, string $icon): string
    {
        return '<article><span>' . AdminLayout::icon($icon) . '</span><div><strong>' . $this->e($title) . '</strong><p>' . $this->e($description) . '</p></div></article>';
    }

    private function contentPanel(string $title, array $items, string $type, bool $canEdit, bool $review = false): string
    {
        $base = '/admin/' . $type;
        $all = $canEdit ? '<a href="' . $base . ($review ? '?status=in_review' : '') . '">View all ' . $type . '</a>' : '';
        $html = '<section class="bp-admin-section bp-recent"><header><h2>' . $this->e($title) . '</h2>' . $all . '</header>';
        if (!$items) return $html . '<p class="bp-muted">No ' . $type . ' yet.</p></section>';

        usort($items, static fn(array $a, array $b): int => strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? '')));
        $html .= '<ul class="bp-content-mini-list">';
        foreach (array_slice($items, 0, 4) as $item) {
            $slug = (string)($item['slug'] ?? '');
            $name = $this->e((string)($item['title'] ?? 'Untitled'));
            $status = PublicationState::normalize($item['status'] ?? 'draft');
            $label = PublicationState::isPublic($item) ? 'Published' : ($status === 'published' ? 'Off site' : PublicationState::label($status));
            $link = $canEdit ? '<a href="' . $base . '/edit/' . rawurlencode($slug) . '">' . $name . '</a>' : $name;
            $html .= '<li><div><strong>' . $link . '</strong><span>' . $this->e($label) . ' · '
                . $this->e($this->formatDate((string)($item['updated_at'] ?? ''))) . '</span></div></li>';
        }
        return $html . '</ul></section>';
    }

    private function formatDate(string $value): string
    {
        return $value !== '' ? \Batoi\Press\Core\DateFormat::display($value, $this->config->site()) : 'Not saved';
    }

    private function contentMixChart(array $counts): string
    {
        $html = '<section class="bp-admin-section bp-chart-card"><header><h2>Published content and drafts</h2></header>';
        $max = max(max($counts['published']), max($counts['draft']));
        if (!$max) {
            return $html . '<p class="bp-muted">No published content or drafts yet.</p></section>';
        }

        // Keep exact counts available to keyboard and screen reader users and without JavaScript.
        $data = [];
        $table = '<table class="bp-chart-counts" aria-label="Published content and drafts"><thead><tr><th scope="col">Content</th>'
            . '<th scope="col">Published</th><th scope="col">Drafts</th></tr></thead><tbody>';
        foreach (['pages' => 'Pages', 'posts' => 'Posts'] as $type => $label) {
            $published = $counts['published'][$type];
            $drafts = $counts['draft'][$type];
            $data[] = ['label' => $label, 'values' => ['Published' => $published, 'Drafts' => $drafts]];
            $table .= '<tr><th scope="row">' . $label . '</th><td>' . $published . '</td><td>' . $drafts . '</td></tr>';
        }
        $options = [
            'label' => 'Published content and drafts by type', 'description' => 'Exact counts follow the chart.',
            'height' => 164, 'palette' => ['#0e68b0', '#00b696'], 'legend' => false, 'grid' => true,
            // UIF uses four intervals. Keep every tick on a whole record.
            'min' => 0, 'max' => 4 * (int)ceil($max / 4),
        ];
        return $html . '<div class="bp-dashboard-chart" data-uif="chart" data-uif-chart="grouped-bar" data-uif-options="'
            . $this->e(json_encode($options, JSON_THROW_ON_ERROR)) . '" data-uif-data="'
            . $this->e(json_encode($data, JSON_THROW_ON_ERROR)) . '"></div>' . $table . '</tbody></table></section>';
    }

    private function operationsPanel(array $cache, Paths $paths, array $update): string
    {
        $files = (int)$cache['files'];
        $items = [
            ['refresh', 'Batoi Press', '/admin/updates', 'Version ' . ($update['current_version'] ?? ''), ucfirst((string)($update['channel'] ?? '')), null],
            ['database', 'Cache', '/admin/cache', $files === 1 ? '1 file' : $files . ' files', $cache['writable'] ? 'Ready' : 'Check access', $cache['writable']],
            ['settings', 'Configuration', '/admin/settings', 'Site settings', null, is_writable($paths->configPath())],
            ['file', 'Content', '/admin/health', 'Pages, posts and media', null, is_writable($paths->contentPath())],
        ];
        $html = '<section class="bp-admin-section bp-readiness"><header><h2>Site status</h2><a href="/admin/health">Hosting health</a></header><ul class="bp-readiness-list">';
        foreach ($items as [$icon, $label, $path, $detail, $state, $writable]) {
            $class = $writable === null ? '' : ($writable ? ' class="is-ready"' : ' class="needs-attention"');
            $html .= '<li><span class="bp-admin-stat-icon">' . AdminLayout::icon($icon) . '</span><div><a href="' . $path . '">'
                . $label . '</a><small>' . $this->e($detail) . '</small></div><em' . $class . '>'
                . $this->e($state ?? ($writable ? 'Writable' : 'Locked')) . '</em></li>';
        }
        return $html . '</ul></section>';
    }

    private function countStatus(array $items, string $status): int
    {
        return count(array_filter($items, static fn (array $item): bool => $status === 'published' ? PublicationState::isPublic($item) : ($item['status'] ?? '') === $status));
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
