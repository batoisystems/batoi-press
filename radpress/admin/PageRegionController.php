<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\ContentRevision;
use Batoi\Press\Core\AuditLog;
use Batoi\Press\Core\PageRegions;
use Batoi\Press\Core\Request;
use Batoi\Press\Core\Response;
use Batoi\Press\Security\Csrf;
use RuntimeException;

final class PageRegionController
{
    private const PATH = '/admin/pages/regions';

    public function __construct(
        private readonly PageRegions $regions,
        private readonly Csrf $csrf,
        private readonly AuditLog $audit,
        private readonly array $user,
    ) {}

    public function handle(Request $request): Response
    {
        if (!in_array($this->user['role'] ?? '', ['owner', 'admin'], true)) {
            return Response::html(AdminLayout::message('Page headers and footers', 'Only administrators can manage the library.', true), 403);
        }
        if ($request->method === 'GET') {
            $kind = $request->input('kind', 'header');
            $id = $request->input('id');
            return $this->editor($kind, $id, saved: $id !== '' && $request->input('saved') === '1');
        }
        if ($request->method !== 'POST') return Response::html('Method not allowed.', 405)->withHeader('Allow', 'GET, POST');
        if (!$this->csrf->validate((string)($request->post['csrf_token'] ?? ''))) {
            return Response::html(AdminLayout::message('Page headers and footers', 'Security token expired. Reload before trying again.', true), 400);
        }

        $kind = $request->input('kind');
        $id = $request->input('id');
        try {
            $id = $this->regions->save($request->post, $request->input('revision'));
        } catch (RuntimeException $error) {
            return $this->editor($kind, $id, $request->post, $error->getMessage());
        }
        $this->audit->record((string)$this->user['username'], 'page.region.saved', $kind, (string)($request->server['REMOTE_ADDR'] ?? ''));
        return Response::redirect(self::PATH . '?' . http_build_query(['kind' => $kind, 'id' => $id, 'saved' => 1]), 303);
    }

    private function editor(string $kind, string $id, ?array $submitted = null, string $error = '', bool $saved = false): Response
    {
        $library = $this->regions->library();
        if (!isset(PageRegions::FIELDS[$kind]) || ($id !== '' && !isset($library[$kind][$id]))) {
            return Response::html(AdminLayout::message('Page headers and footers', 'Header or footer not found.', true), 404);
        }

        $definition = $library[$kind][$id] ?? [];
        $links = implode("\n", array_map(static fn(array $link): string => $link['label'] . ' | ' . $link['url'], $definition['links'] ?? []));
        $values = $submitted ?? array_replace($definition, ['links' => $links]);
        $title = 'Page headers and footers';
        $body = AdminLayout::pageHeader($title, 'Create reusable alternatives for the page editor.', AdminLayout::buttonLink('Back to Pages', '/admin/pages', 'back', true));
        if ($saved) $body .= '<p class="bp-notice" role="status">' . ucfirst($kind) . ' saved.</p>';
        $list = '';
        foreach (array_keys(PageRegions::FIELDS) as $type) {
            $list .= '<h3>' . ucfirst($type) . 's</h3><ul>';
            foreach ($library[$type] ?? [] as $key => $region) {
                $list .= '<li>' . AdminLayout::buttonLink($region['name'], self::PATH . '?' . http_build_query(['kind' => $type, 'id' => $key]), 'edit', true) . '</li>';
            }
            $list .= '<li>' . AdminLayout::buttonLink('New ' . $type, self::PATH . '?kind=' . $type, 'plus', true) . '</li></ul>';
        }
        $body .= AdminLayout::section('Reusable alternatives', $list);
        if ($error !== '') $body .= '<p class="bp-error" role="alert">' . $this->e($error) . '</p>';
        $form = '<form method="post" action="' . self::PATH . '" class="bp-form bp-compact-form">' . $this->csrf->field();
        foreach (['kind' => $kind, 'id' => $id, 'revision' => ContentRevision::for($library)] as $field => $value) {
            $form .= '<input type="hidden" name="' . $field . '" value="' . $this->e($value) . '">';
        }
        $form .= '<label for="page-region-name">Library name <input id="page-region-name" name="name" maxlength="100" required value="' . $this->e($values['name'] ?? '') . '"></label>';
        $template = $this->e($values['template_html'] ?? '');
        $form .= '<details class="bp-editor-advanced"' . ($template !== '' ? ' open' : '') . '><summary>Custom HTML template</summary>'
            . '<label class="bp-code-editor-label" for="page-region-template">HTML source</label>'
            . '<textarea id="page-region-template" name="template_html" class="bp-editor-textarea bp-template-code-editor" rows="14" maxlength="65536" spellcheck="false" autocapitalize="off" autocomplete="off" wrap="off" aria-describedby="page-region-template-help">' . $template . '</textarea>'
            . '<p id="page-region-template-help" class="bp-field-help">A custom template takes precedence over the title, text, and links below. Copy an image URL from Media and add it with an <code>&lt;img&gt;</code> tag and descriptive alt text. Press sanitizes the HTML on save.</p></details>';
        $form .= '<label for="page-region-title">Visible title <input id="page-region-title" name="title" maxlength="150" value="' . $this->e($values['title'] ?? '') . '"></label>';
        $form .= '<label for="page-region-description">Text <textarea id="page-region-description" name="description" rows="3" maxlength="1000">' . $this->e($values['description'] ?? '') . '</textarea></label>';
        $form .= '<label for="page-region-links">Links <textarea id="page-region-links" name="links" rows="4" maxlength="6000" aria-describedby="page-region-links-help">' . $this->e($values['links'] ?? '') . '</textarea></label>';
        $form .= '<p id="page-region-links-help" class="bp-field-help">Use one link per line in the format Label | /path or Label | https://example.org.</p>';
        $form .= AdminLayout::submitButton('Save ' . $kind, 'save') . '</form>';
        $body .= AdminLayout::section(($id === '' ? 'New ' : 'Edit ') . $kind, $form, $id === '' ? '' : 'Saving updates every page that uses this alternative.');
        return Response::html(AdminLayout::render($title, $body), $error === '' ? 200 : 422);
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars(is_string($value) ? $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
