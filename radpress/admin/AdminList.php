<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\Csrf;

/** Server-rendered batches share the list route, filters and permissions. */
final class AdminList
{
    private readonly int $total;
    private readonly int $size;
    private readonly int $start;
    private readonly int $end;
    private readonly int $page;
    private readonly string $snapshot;

    public function __construct(
        private readonly Request $request,
        private readonly string $resource,
        private readonly array $filters,
        array $orderedIds
    ) {
        $this->size = $resource === 'media' ? 100 : 50;
        $this->total = count($orderedIds);
        $this->page = max(1, min((int)ceil($this->total / $this->size), (int)$request->input('page', '1')));
        $this->start = ($this->page - 1) * $this->size;
        $this->end = min($this->start + $this->size, $this->total);
        // Reordering, removals or additions must not silently skip or duplicate results.
        $this->snapshot = hash('sha256', serialize([$resource, $filters, $orderedIds]));
    }

    public function items(array $matches): array
    {
        return array_slice($matches, $this->start, $this->size);
    }

    public static function byStatus(array $matches, string $status): array
    {
        return array_values(array_filter($matches, static function (array $item) use ($status): bool {
            $value = (string)($item['status'] ?? 'draft');
            return $status === '' ? $value !== 'trashed' : $value === $status;
        }));
    }

    /** Only load bodies for visible rows, where a complete revision protects mutations. */
    public static function unchanged(array $meta, array $record): bool
    {
        unset($meta['body'], $record['body']);
        return $meta === $record;
    }

    private function url(int $page): string
    {
        $query = array_filter($this->filters, static fn(string $value): bool => $value !== '');
        if ($page > 1) $query['page'] = $page;
        return '/admin/' . $this->resource . ($query ? '?' . http_build_query($query) : '');
    }

    public function fragment(string $rows): ?Response
    {
        $snapshot = $this->request->header('X-Press-List');
        if ($this->request->method !== 'GET' || $snapshot === '') return null;
        if ($this->page === 1 || !hash_equals($this->snapshot, $snapshot)) {
            return $this->changed();
        }
        return Response::json([
            'rows' => \bp_localize_markup_urls($rows),
            'start' => $this->start,
            'end' => $this->end,
            'next' => $this->end < $this->total ? \bp_url($this->url($this->page + 1)) : null,
        ], 200, ['Cache-Control' => 'private, no-store', 'Vary' => 'X-Press-List']);
    }

    public function changed(): Response
    {
        if ($this->request->header('X-Press-List') !== '') {
            return Response::json(['error' => 'list_changed'], 409, ['Cache-Control' => 'private, no-store']);
        }
        return Response::html(AdminLayout::message('List changed', 'Refresh to see the latest results.'), 409);
    }

    public function pager(): string
    {
        if ($this->total <= $this->size) return '';
        $html = '<nav class="bp-list-pager" aria-label="List navigation" data-bp-list="' . $this->snapshot . '" data-end="' . $this->end . '">';
        if ($this->page > 1) {
            $html .= '<a class="bp-button bp-button-secondary" rel="prev" href="' . AdminLayout::e($this->url($this->page - 1)) . '">' . AdminLayout::icon('back') . 'Previous</a>';
        }
        $html .= '<span class="bp-list-status" role="status">' . ($this->start + 1) . '–<span data-bp-list-end>' . $this->end . '</span> of ' . $this->total . '</span>';
        if ($this->end < $this->total) {
            $html .= '<a class="bp-button" rel="next" aria-controls="bp-list-rows" data-bp-list-next href="' . AdminLayout::e($this->url($this->page + 1)) . '">' . AdminLayout::icon('down') . '<span>Load More</span></a>'
                . '<span role="alert" data-bp-list-error></span>'
                . '<a hidden data-bp-list-restart href="' . AdminLayout::e($this->url(1)) . '">Refresh list</a>';
        }
        return $html . '</nav>';
    }

    public static function actions(string $resource, array $record, string $url, Csrf $csrf): string
    {
        $base = '/admin/' . $resource;
        $slug = (string)$record['slug'];
        $fields = $csrf->field() . '<input type="hidden" name="slug" value="' . AdminLayout::e($slug) . '">'
            . '<input type="hidden" name="expected_revision" value="' . AdminLayout::e(ContentRevision::for($record)) . '">';
        $restore = ($record['status'] ?? '') === 'trashed';
        $trash = '<form method="post" action="' . $base . '/trash" class="bp-inline-form">' . $fields
            . '<input type="hidden" name="decision" value="' . ($restore ? 'restore' : 'trash') . '">'
            . AdminLayout::submitButton($restore ? 'Restore draft' : 'Move to Trash', $restore ? 'refresh' : 'delete',
                'class="bp-button bp-button-secondary" title="' . ($restore ? 'Restore privately as a draft' : 'Remove from the website and keep in Trash') . '"')
            . '</form>';
        if ($restore) return $trash;

        return AdminLayout::buttonLink('Edit', $base . '/edit/' . rawurlencode($slug), 'edit')
            . (PublicationState::isPublic($record) ? AdminLayout::buttonLink('View', $url, 'eye', true) : '')
            . '<details class="bp-row-actions"><summary class="bp-button bp-button-secondary">More' . AdminLayout::icon('chevron-down') . '</summary><div class="bp-table-actions">'
            . AdminLayout::buttonLink('Add child', $base . '/new?parent=' . rawurlencode($slug), 'plus', true)
            . '<form method="post" action="' . $base . '/duplicate" class="bp-inline-form">' . $fields
            . AdminLayout::submitButton('Duplicate', 'copy', 'class="bp-button bp-button-secondary"') . '</form>'
            . $trash . '</div></details>';
    }

    public static function statusLinks(string $resource, array $matches, array $filters): string
    {
        $counts = array_count_values(array_map(static fn(array $item): string => (string)($item['status'] ?? 'draft'), $matches));
        $counts[''] = count($matches) - ($counts['trashed'] ?? 0);
        $html = '<div class="bp-admin-toolbar"><nav class="bp-admin-tabs" aria-label="Filter ' . $resource . ' by status">';
        foreach (['' => 'All', 'published' => 'Published', 'draft' => 'Draft', 'trashed' => 'Trash'] as $status => $label) {
            $query = array_filter(['q' => $filters['q'], 'status' => $status], 'strlen');
            $href = '/admin/' . $resource . ($query ? '?' . http_build_query($query) : '');
            $active = $filters['status'] === $status;
            $html .= '<a class="bp-admin-tab' . ($active ? ' is-active' : '') . '"'
                . ($active ? ' aria-current="page"' : '') . ' href="' . AdminLayout::e($href) . '">' . $label . ' ' . ($counts[$status] ?? 0) . '</a>';
        }
        return $html . '</nav></div>';
    }
}
