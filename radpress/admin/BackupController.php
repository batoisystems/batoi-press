<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Core\{AuditLog, Config, DateFormat, Request, Response};
use Batoi\Press\Security\{AdminAccess, Csrf, Session};
use Batoi\Press\Update\BackupService;

final class BackupController
{
    private const URL = '/admin/backups';
    private const TITLE = 'Backups & Recovery';
    private const REVIEW = 'backup_review';
    private const NOTICE = 'backup_notice';
    private const KINDS = [
        'manual' => 'Manual', 'pre_update' => 'Before update',
        'pre_restore' => 'Before restore', 'legacy' => 'Earlier backup',
    ];
    private const STATUS = ['verified' => 'Verified', 'unchecked' => 'Unchecked', 'invalid' => 'Check failed'];
    private const REVIEW_LABELS = [
        'delete' => 'Delete selected backups', 'restore' => 'Restore backup',
        'cleanup' => 'Clean up old backups', 'temporary' => 'Clean up update files',
    ];

    private readonly BackupService $service;
    private readonly bool $owner;

    public function __construct(
        private readonly Config $config,
        private readonly Csrf $csrf,
        private readonly AuditLog $audit,
        private readonly array $user,
        private readonly Session $session
    ) {
        $this->service = new BackupService($config->paths());
        $this->owner = AdminAccess::role($user) === 'owner';
    }

    public function handle(Request $request): Response
    {
        if (!AdminAccess::canAccess($this->user, self::URL, $request->method)) {
            return Response::html('Access denied.', 403);
        }
        if ($request->method === 'GET') return $this->index($request);
        if ($request->method !== 'POST') {
            return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, POST');
        }

        // Read mutations only from POST. Action names and archive IDs must be safe to audit.
        $fields = $request->post;
        if (!is_string($fields['csrf_token'] ?? null) || !$this->csrf->validate($fields['csrf_token'])) {
            return $this->fail($request, 'request', 'Security token expired. Open Backups & Recovery and try again.', 400);
        }
        $action = $fields['action'] ?? null;
        if ($action === 'confirm' || $action === 'cancel') return $this->confirm($request);
        if (!is_string($action) || (!isset(self::REVIEW_LABELS[$action])
            && !in_array($action, ['create','verify','protect','unprotect','download','policy'], true))) {
            return $this->fail($request, 'request', 'Choose a backup action.', 422);
        }
        if (!$this->owner && in_array($action, ['download','restore'], true)) {
            return $this->fail($request, $action, 'Only the site owner can download or restore a backup.', 403);
        }

        $ids = $fields['ids'] ?? [];
        $single = in_array($action, ['verify','protect','unprotect','download','restore'], true);
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 100
            || ($action === 'delete' ? !$ids : count($ids) !== (int)$single)) {
            return $this->fail($request, $action, $action === 'delete'
                ? 'Select between 1 and 100 backups to review.' : 'Check the backup selection.', 422);
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
                return $this->fail($request, $action, 'Choose a backup from the list.', 422);
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            return $this->fail($request, $action, 'Select each backup only once.', 422);
        }
        if (isset(self::REVIEW_LABELS[$action])) return $this->review($request, $action, $ids);

        if ($action === 'policy') {
            $keep = filter_var($fields['keep'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>50]]);
            $days = filter_var($fields['days'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>3650]]);
            if ($keep === false || $days === false || !in_array($fields['enabled'] ?? '0', ['0', '1'], true)) {
                return $this->fail($request, $action, 'Choose 1 to 50 recent backups and a retention period of 1 to 3,650 days.', 422);
            }
            $result = $this->service->setPolicy(($fields['enabled'] ?? '') === '1', $keep, $days);
        } else {
            $result = match ($action) {
                'create' => $this->service->create(),
                'verify' => $this->service->verify($ids[0]),
                'download' => $this->service->download($ids[0]),
                'protect', 'unprotect' => $this->service->protect($ids[0], $action === 'protect'),
            };
        }
        if (!$result['ok']) return $this->fail($request, $action, $result['error'], 409, $ids);
        $this->record($request, $action, $ids ?: (isset($result['id']) ? [$result['id']] : []), $result);
        if ($action === 'download') {
            return new Response('', 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => 'attachment; filename="' . $result['name'] . '"',
                'Content-Length' => (string)$result['bytes'],
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ], [], $result['file']);
        }
        return $this->notice(match ($action) {
            'create' => 'Manual backup created.' . (!empty($result['skipped_links'])
                ? ' Linked media omitted (' . (int)$result['skipped_links'] . '). Back up linked files separately.' : ''),
            'verify' => 'Archive integrity verified. A restore test is still needed to confirm recovery.',
            'protect' => 'Backup protected from deletion and cleanup.',
            'unprotect' => 'Backup protection removed.',
            'policy' => 'Retention settings saved. No files were deleted.',
        });
    }

    private function review(Request $request, string $action, array $ids): Response
    {
        $plan = $this->service->preview($action, $ids);
        if (!$plan['ok'] && ($plan['count'] ?? null) !== 0) {
            return $this->fail($request, $action . '.preview', $plan['error'], 409, $ids);
        }
        $this->record($request, $action . '.preview', $ids, $plan);
        if (!$plan['count']) return $this->notice('No files qualify for this cleanup.');

        // A confirmation carries no client-editable action, file list or service token.
        $nonce = bin2hex(random_bytes(24));
        $this->session->set(self::REVIEW, [
            'digest' => hash('sha256', $this->session->id() . $nonce), 'expires' => time() + 600, 'user' => $this->user['username'],
            'action' => $action, 'ids' => $ids, 'token' => $plan['token'],
        ]);
        $restore = $action === 'restore';
        $title = self::REVIEW_LABELS[$action];
        $warning = match ($action) {
            'restore' => 'Press will save a safety copy, then replace live files, content and settings. Changes made after this backup may be lost.',
            'delete' => 'Deletion is permanent. Manual selection overrides retention settings.',
            'cleanup' => 'This permanently deletes the update backups listed below. Manual, protected, earlier and pre-restore backups are excluded.',
            'temporary' => 'This permanently removes the obsolete update packages and staged directories listed below.',
        };
        $body = AdminLayout::pageHeader($title, 'Review the exact selection before confirming.')
            . '<p role="alert" class="bp-error">' . $warning . '</p>';
        $rows = '';
        foreach ($plan['items'] as $item) {
            $description = $this->describe($item);
            $rows .= '<tr><td data-bp-column="File or directory"><strong>' . AdminLayout::e($item['name']) . '</strong>'
                . ($description !== '' ? '<small>' . $description . '</small>' : '') . '</td><td data-bp-column="Size">'
                . self::size($item['bytes']) . '</td></tr>';
        }
        $body .= AdminLayout::section($plan['count'] . ($plan['count'] === 1 ? ' item' : ' items') . ' · '
            . self::size($plan['bytes']), '<div class="bp-table-wrap bp-labelled-table"><table class="bp-table bp-content-table">'
            . '<thead><tr><th scope="col">File or directory</th><th scope="col">Size</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>');
        $body .= $this->form('bp-form-actions') . '<input type="hidden" name="confirmation" value="' . $nonce . '">'
            . self::button('cancel', 'Cancel', 'back')
            . '<span class="bp-danger-action">' . self::button('confirm', $restore ? 'Confirm restore' : 'Confirm deletion', $restore ? 'refresh' : 'delete', true)
            . '</span></form>';
        return Response::html(AdminLayout::render($title, $body));
    }

    private function confirm(Request $request): Response
    {
        $plan = $this->session->pull(self::REVIEW);
        $nonce = $request->post['confirmation'] ?? null;
        if (!is_array($plan) || !is_string($nonce) || !hash_equals($plan['digest'], hash('sha256', $this->session->id() . $nonce))
            || $plan['expires'] <= time() || $plan['user'] !== $this->user['username']
            || isset($request->post['ids'])) {
            return $this->fail($request, 'confirm', 'This review expired or changed. Review the selection again.', 409);
        }
        if ($request->post['action'] === 'cancel') return Response::redirect(self::URL, 303);
        $action = $plan['action'];
        if ($action === 'restore' && !$this->owner) {
            return $this->fail($request, $action, 'Only the site owner can restore a backup.', 403);
        }
        $result = $this->service->execute($action, $plan['ids'], $plan['token']);
        if (!$result['ok']) {
            $this->record($request, $action, $plan['ids'], $result, !empty($result['count']) ? 'partial' : 'blocked');
            return $this->error($result['error'], 409);
        }
        $this->record($request, $action, $plan['ids'], $result);
        if ($action === 'restore') {
            // An earlier release may not include this controller.
            $this->session->set('update_apply_notice', 'Backup restored. Check the site and sign-in before making further changes.');
            return Response::redirect('/admin/updates', 303);
        }
        return $this->notice('Deleted ' . $result['count'] . ($result['count'] === 1 ? ' item' : ' items')
            . ' totalling ' . self::size($result['bytes']) . '.');
    }

    private function record(Request $request, string $action, array $ids, array $result = [], string $outcome = 'success'): void
    {
        $ids = $ids ?: ($result['ids'] ?? array_column($result['items'] ?? [], 'id'));
        $this->audit->record($this->user['username'], 'backup.' . $action, count($ids) === 1 ? $ids[0] : 'backups',
            (string)($request->server['REMOTE_ADDR'] ?? ''), $outcome, [
                'request_id' => $request->requestId, 'ids' => $ids, 'count' => $result['count'] ?? count($ids),
                'bytes' => $result['bytes'] ?? null, 'policy' => $result['policy'] ?? null,
                'skipped_links' => $result['skipped_links'] ?? null,
            ]);
    }

    private function fail(Request $request, string $action, string $message, int $status, array $ids = []): Response
    {
        $this->record($request, $action, $ids, [], 'blocked');
        return $this->error($message, $status);
    }

    private function error(string $message, int $status): Response
    {
        return Response::html(AdminLayout::render(self::TITLE, AdminLayout::pageHeader(self::TITLE)
            . '<p class="bp-error" role="alert">' . AdminLayout::e($message) . '</p>'
            . AdminLayout::buttonLink('Back to backups', self::URL, 'back', true)), $status);
    }

    private function notice(string $message): Response
    {
        $this->session->set(self::NOTICE, $message);
        return Response::redirect(self::URL, 303);
    }

    private function index(Request $request): Response
    {
        $info = $this->service->inventory();
        if (!$info['ok']) return $this->error($info['error'], 503);
        $known = $other = [];
        foreach ($info['backups'] as $item) {
            if ($item['managed']) $known[] = $item;
            else $other[] = $item;
        }
        $filters = [
            'q' => substr($request->input('q'), 0, 120),
            'kind' => array_key_exists($request->input('kind'), self::KINDS) ? $request->input('kind') : '',
            'status' => array_key_exists($request->input('status'), self::STATUS + ['protected' => 'Protected']) ? $request->input('status') : '',
        ];
        $matches = array_values(array_filter($known, static function (array $item) use ($filters): bool {
            if ($filters['q'] !== '' && stripos($item['name'] . ' ' . $item['version'], $filters['q']) === false) return false;
            if ($filters['kind'] !== '' && $item['kind'] !== $filters['kind']) return false;
            return match ($filters['status']) {
                '' => true,
                'protected' => $item['protected'],
                default => $item['status'] === $filters['status'],
            };
        }));
        $list = new AdminList($request, 'backups', $filters, array_map(static fn(array $item): string =>
            $item['id'] . ':' . $item['status'] . ':' . (int)$item['protected'] . ':' . (int)$item['retained'], $matches));
        $rows = '';
        foreach ($list->items($matches) as $item) $rows .= $this->row($item);
        if ($fragment = $list->fragment($rows)) return $fragment;

        $body = AdminLayout::pageHeader(self::TITLE, 'Manage local rollback copies of site files, settings and content.',
            $this->form() . self::button('create', 'Create backup', 'plus', true) . '</form>');
        $notice = $this->session->pull(self::NOTICE);
        if (is_string($notice)) $body .= '<p class="bp-notice" role="status">' . AdminLayout::e($notice) . '</p>';
        if (!\Batoi\Press\Update\BackupArchive::available()) {
            $body .= '<p class="bp-error" role="alert">Enable PHP ZIP to create, check or restore backups.</p>';
        }
        $body .= '<dl class="bp-admin-stats bp-dashboard-stats">'
            . AdminLayout::statCard('Backups', (string)count($known), count(array_filter($known, static fn(array $i): bool => $i['protected'])) . ' protected')
            . AdminLayout::statCard('Backup storage', self::size($info['bytes']), $other ? 'Includes other ZIP files' : 'All local backup files')
            . AdminLayout::statCard('Eligible for cleanup', self::size($info['eligible_bytes']), $info['eligible_count'] . ' under this policy')
            . AdminLayout::statCard('Free space', $info['free_bytes'] === null ? 'Unknown' : self::size($info['free_bytes']), 'Server space may exceed your hosting quota.')
            . '</dl>';
        $body .= $this->retention($info);
        if (!$known) {
            $body .= AdminLayout::section('Backup history', '<p>Create a manual backup or install an update to save a rollback copy.</p>');
        } else {
            $body .= $this->filters($filters);
            if (!$matches) {
                $body .= '<section class="bp-empty-state"><h2>No matching backups</h2>'
                    . AdminLayout::buttonLink('Clear filters', self::URL, 'close', true) . '</section>';
            } else {
                $bulk = $this->form('bp-table-actions bp-inline-form', 'bp-backup-selection')
                    . self::button('delete', 'Review selection', 'delete')
                    . '<span class="bp-muted">Select up to 100 unprotected backups for deletion.</span></form>';
                $body .= AdminLayout::section('Backup history', $bulk
                    . '<div class="bp-table-wrap bp-labelled-table"><table class="bp-table bp-content-table"><thead><tr>'
                    . '<th scope="col">Select</th><th scope="col">Backup</th><th scope="col">Type</th><th scope="col">Size</th>'
                    . '<th scope="col">Integrity</th><th scope="col">Actions</th></tr></thead>'
                    . '<tbody id="bp-list-rows">' . $rows . '</tbody></table></div>' . $list->pager(),
                    'Verification checks the ZIP contents. Test recovery separately and keep a full hosting backup.'
                    . ($this->owner ? ' Store downloads privately.' : ' Only the site owner can download or restore.'));
            }
        }
        if ($other) {
            $files = '';
            foreach ($other as $item) {
                $files .= '<tr><td data-bp-column="File">' . AdminLayout::e($item['name'])
                    . '</td><td data-bp-column="Size">' . self::size($item['bytes']) . '</td></tr>';
            }
            $body .= AdminLayout::section('Other ZIP files', '<div class="bp-table-wrap bp-labelled-table"><table class="bp-table">'
                . '<thead><tr><th scope="col">File</th><th scope="col">Size</th></tr></thead><tbody>' . $files . '</tbody></table></div>',
                'Press cannot identify these files as usable rollback backups. They are excluded from management and cleanup.');
        }
        return Response::html(AdminLayout::render(self::TITLE, $body));
    }

    private function retention(array $info): string
    {
        $p = $info['policy'];
        return '<details class="bp-list-guidance"><summary>Retention &amp; cleanup · Automatic cleanup '
            . ($p['enabled'] ? 'on' : 'off') . '</summary>'
            . $this->form('bp-form')
            . '<div class="bp-form-grid"><label>Minimum recent pre-update backups to keep'
            . '<input required type="number" min="1" max="50" name="keep" value="' . (int)$p['keep'] . '"></label>'
            . '<label>Only clean up backups older than (days)'
            . '<input required type="number" min="1" max="3650" name="days" value="' . (int)$p['days'] . '"></label></div>'
            . '<label class="bp-check-option"><input type="checkbox" name="enabled" value="1"' . ($p['enabled'] ? ' checked' : '') . '>'
            . 'Automatically delete eligible backups after successful updates</label>'
            . '<p class="bp-field-help">Both limits apply. Cleanup skips manual, protected, earlier and pre-restore backups. '
            . 'Saving settings does not delete files. The preview uses your saved settings.</p>'
            . '<div class="bp-table-actions">' . self::button('policy', 'Save settings', 'save', true) . '</div></form>'
            . '<div class="bp-dashboard-links">' . $this->form()
            . self::button('cleanup', 'Review old backups · ' . self::size($info['eligible_bytes']), 'history') . '</form>'
            . $this->form() . self::button('temporary', 'Review update files · ' . self::size($info['temporary_bytes']), 'package')
            . '</form></div><p class="bp-field-help">' . (int)$info['temporary_count']
            . ' obsolete update files or folders. Only inactive packages and stages at least 24 hours old are considered.</p></details>';
    }

    private function filters(array $filters): string
    {
        $html = '<form method="get" action="' . self::URL . '" class="bp-filter-form" role="search" aria-label="Find backups">'
            . '<div class="bp-filter-field bp-filter-field-search"><label for="backup-q">File or Press version</label>'
            . '<input id="backup-q" type="search" maxlength="120" name="q" value="' . AdminLayout::e($filters['q']) . '"></div>';
        foreach (['kind' => ['Type', self::KINDS], 'status' => ['Status', self::STATUS + ['protected' => 'Protected']]] as $key => [$label, $choices]) {
            $html .= '<div class="bp-filter-field"><label for="backup-' . $key . '">' . $label . '</label>'
                . '<select id="backup-' . $key . '" name="' . $key . '"><option value="">All</option>';
            foreach ($choices as $value => $text) {
                $html .= '<option value="' . $value . '"' . ($filters[$key] === $value ? ' selected' : '') . '>' . $text . '</option>';
            }
            $html .= '</select></div>';
        }
        return $html . '<div class="bp-filter-actions">' . AdminLayout::submitButton('Filter', 'filter')
            . (array_filter($filters, 'strlen') ? AdminLayout::buttonLink('Reset', self::URL, 'close', true) : '') . '</div></form>';
    }

    private function row(array $item): string
    {
        $name = AdminLayout::e($item['name']);
        $id = AdminLayout::e($item['id']);
        $protected = $item['protected'];
        $eligible = $item['status'] !== 'invalid';
        $verified = $item['status'] === 'verified';
        $selection = $protected ? '<span class="bp-status-label">Protected</span>'
            : '<input type="checkbox" name="ids[]" value="' . $id . '" form="bp-backup-selection" aria-label="Select ' . $name . '">';
        $buttons = $this->form('bp-table-actions') . '<input type="hidden" name="ids[]" value="' . $id . '">'
            . self::button('verify', $verified ? 'Verify again' : 'Verify', 'check', false, $item['name'])
            . '<details class="bp-row-actions"><summary class="bp-button bp-button-secondary" aria-label="More actions for ' . $name . '">More'
            . AdminLayout::icon('chevron-down') . '</summary><div class="bp-check-stack">'
            . ($protected ? self::button('unprotect', 'Unprotect', 'shield', false, $item['name']) : self::button('protect', 'Protect', 'shield', false, $item['name']));
        if ($this->owner && $eligible) {
            $buttons .= self::button('download', 'Download', 'download', false, $item['name']) . self::button('restore', 'Restore', 'refresh', false, $item['name']);
        }
        if (!$protected) $buttons .= self::button('delete', 'Delete', 'delete', false, $item['name']);
        $buttons .= '</div></details></form>';
        $state = $verified ? ' class="bp-status-badge is-published"' : ' class="bp-status-label"' . ($eligible ? '' : ' data-severity="error"');
        return '<tr><td data-bp-column="Select">' . $selection . '</td><td data-bp-column="Backup"><strong>'
            . ($this->describe($item) ?: 'Date unavailable') . '</strong><small>' . $name . '</small></td>'
            . '<td data-bp-column="Type">' . (self::KINDS[$item['kind']] ?? 'Unknown')
            . ($item['retained'] ? '<small>Kept by policy</small>' : '')
            . ($item['eligible'] ? '<small>Eligible for cleanup</small>' : '') . '</td>'
            . '<td data-bp-column="Size">' . self::size($item['bytes']) . '</td>'
            . '<td data-bp-column="Integrity"><span' . $state . '>' . (self::STATUS[$item['status']] ?? 'Unavailable') . '</span></td>'
            . '<td data-bp-column="Actions">' . $buttons . '</td></tr>';
    }

    private function describe(array $item): string
    {
        $version = ($item['version'] ?? '') !== '' ? 'Press ' . $item['version'] : '';
        $date = DateFormat::display($item['created_at'] ?? null, $this->config->site(), 'datetime');
        $omitted = !empty($item['skipped_links']) ? 'Linked media omitted (' . (int)$item['skipped_links'] . ')' : '';
        return AdminLayout::e(implode(' · ', array_filter([$date, $version, $omitted])));
    }

    private function form(string $class = '', string $id = ''): string
    {
        return '<form method="post" action="' . self::URL . '"' . ($class === '' ? '' : ' class="' . $class . '"')
            . ($id !== '' ? ' id="' . $id . '"' : '') . '>' . $this->csrf->field();
    }

    private static function button(string $action, string $label, string $icon, bool $primary = false, string $name = ''): string
    {
        $class = $primary ? 'bp-button' : 'bp-button bp-button-secondary';
        if ($action === 'delete') $class .= ' bp-button-danger';
        return AdminLayout::submitButton($label, $icon, 'class="' . $class . '" name="action" value="' . $action . '"'
            . ($name !== '' ? ' aria-label="' . AdminLayout::e($label . ' ' . $name) . '"' : ''));
    }

    private static function size(int $bytes): string
    {
        foreach ([1073741824 => 'GiB', 1048576 => 'MiB', 1024 => 'KiB'] as $factor => $unit) {
            if ($bytes >= $factor) return number_format($bytes / $factor, 1) . ' ' . $unit;
        }
        return number_format($bytes) . ' B';
    }
}
