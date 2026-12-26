<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Core\{Config, DateFormat, Request, Response};
use Batoi\Press\Security\{Csrf, CspManager, CspMigration, CspPolicy, CspReports};

/** Only the site owner can review private permissions and change enforcement. */
final class CspPanel
{
    public function __construct(private Config $config, private Csrf $csrf, private bool $mfa) {}

    public function render(string $selection): string
    {
        $paths = $this->config->paths();
        $manager = new CspManager($paths);
        $live = $manager->summary();
        $assessment = (new CspMigration($this->config))->assess();
        $groups = (new CspReports($this->config))->recent();
        $themes = array_unique([$live['theme'], ...array_map('basename', glob($paths->themePath('*'), GLOB_ONLYDIR) ?: []), ...$manager->candidates()]);
        $themes = array_filter($themes, static fn($s) => preg_match('/^[a-z0-9][a-z0-9_-]{0,254}$/D', (string)$s));
        $theme = in_array($selection, $themes, true) ? $selection : $live['theme'];
        $view = $manager->review($theme);
        $e = self::escape(...);
        $time = fn(?string $value) => $value ? $e(DateFormat::display($value, $this->config->site()) . ' ' . DateFormat::display($value, $this->config->site(), 'time')) : 'Pending';
        $count = count($view['pending']);
        $mode = $assessment['mode'] === 'enforce' ? 'Enforced' : ucfirst(str_replace('-', ' ', $assessment['mode']));
        $source = $assessment['custom'] ? 'Custom policy' : ($assessment['managed'] ? 'Managed automatically' : 'Migration review');
        $out = '<section class="bp-admin-section bp-csp" id="csp"><header><div><h2>Content Security Policy</h2><p>'
            . $e($mode) . ' · ' . $source . ' · Active theme <strong>' . $e($live['theme'] . ' ' . $live['version']) . '</strong></p></div>'
            . '<span class="bp-status-badge">' . $e($live['status']) . '</span></header>';
        $out .= '<p>' . $e($assessment['recommendation']) . '</p>';
        foreach ($assessment['conflicts'] as $warning) $out .= '<p class="bp-error">' . $e($warning) . '</p>';
        $out .= '<div class="bp-csp-actions"><form action="/admin/security/csp#csp" method="post">' . $this->csrf->field()
            . AdminLayout::submitButton('Validate website', 'check', 'name="action" value="validate" class="bp-button"')
            . AdminLayout::submitButton('Rebuild policy', 'refresh', 'name="action" value="rebuild" class="bp-button bp-button-secondary"')
            . '</form><small>Generated ' . $time($live['generated_at']) . ' · Last validated ' . $time($live['validated_at'])
            . '</small></div><p class="bp-field-help">Validation checks saved files and settings. Compare the public headers separately for hosting or CDN overrides.</p>';
        $out .= '<form method="get" action="/admin/security#csp" class="bp-csp-actions"><label>Review theme <select name="theme">';
        foreach ($themes as $choice) {
            $out .= '<option value="' . $e((string)$choice) . '"' . ($choice === $theme ? ' selected' : '') . '>' . $e((string)$choice)
                . ($choice === $live['theme'] ? ' (active)' : '') . '</option>';
        }
        $out .= '</select></label>' . AdminLayout::submitButton('Review permissions', 'shield', 'class="bp-button bp-button-secondary"') . '</form>';
        $out .= '<details' . ($count || $selection !== '' || $view['blocked'] ? ' open' : '') . '><summary>Proposed changes · ' . $count . ' pending</summary>';
        if ($view['candidate']) $out .= '<p>Pending changes are held for 24 hours. After approval, retry the original operation to apply them. Leave this screen to cancel.</p>';
        $before = self::labels($live['approved']);
        $after = self::labels($view['proposed'] ?? $view['dependencies']);
        foreach (['Requested'=>array_diff($after, $before), 'Removed'=>array_diff($before, $after)] as $title => $changes) {
            if ($changes) $out .= '<p><strong>' . $title . '</strong> ' . $e(implode(', ', array_unique($changes))) . '</p>';
        }
        if (!$count && !$view['blocked']) $out .= '<p>No permissions require approval for this theme.</p>';
        foreach (array_unique([...$view['blocked'], ...$view['review']]) as $message) $out .= '<p>' . $e($message) . '</p>';
        foreach ($view['pending'] as $item) $out .= $this->item($theme, $item);
        $out .= '</details>';
        $external = array_filter($view['approved'], static fn($d) => $d['type'] !== 'inline-script');
        $configured = CspPolicy::configuredServices($this->config);
        $out .= '<details><summary>Approved external services · ' . (count($external) + count($configured)) . '</summary>';
        if ($configured) $out .= '<p>Enabled in site settings · ' . $e(implode(', ', $configured)) . '</p>';
        foreach ($external as $item) $out .= $this->item($theme, $item);
        if (!$external) $out .= '<p>No external services requested by this theme.</p>';
        $out .= '</details><details><summary>Recent violations · ' . (int)array_sum(array_column($groups, 'count')) . ' in seven days</summary>';
        if (!$groups) $out .= '<p>No recent reports.</p>';
        else {
            $out .= '<p>Check the component and its source before changing a permission. A browser report is unverified.</p>'
                . '<div class="bp-table-wrap"><table class="bp-table"><thead><tr><th>Resource</th><th>Page</th><th>Last report</th><th>Count</th></tr></thead><tbody>';
            foreach ($groups as $row) {
                $out .= '<tr><td>' . $e($row['origin']) . '<small>' . $e($row['directive']) . '</small></td><td>' . $e($row['category'])
                    . '<small>' . $e($row['theme'] . ' ' . $row['version'] . ' · ' . $row['revision']) . '</small></td><td>'
                    . $time($row['last_at']) . '</td><td>' . (int)$row['count'] . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</details>';
        if (!$assessment['custom'] && !$assessment['managed'] && $assessment['mode'] !== 'unknown') {
            $out .= $this->confirm('migrate', 'Enable enforcement', 'Press will save the current mode before enforcing the validated policy. Check the site on a test installation first.');
        }
        if ($assessment['rollback']) $out .= $this->confirm('restore', 'Restore pre-migration mode', 'Return to the saved mode. This can turn off enforcement.');
        if ($view['restorable']) $out .= $this->confirm('undo', 'Restore previous permissions', 'Undo the most recent approval or revocation. Only matching resources can use the restored permissions.');
        $hashes = array_filter($view['approved'], static fn($d) => $d['type'] === 'inline-script');
        $out .= '<details><summary>Advanced · ' . count($hashes) . (count($hashes) === 1 ? ' trusted script hash' : ' trusted script hashes') . '</summary><p>Active revision <code>' . $e($live['revision']) . '</code></p>';
        foreach ($hashes as $item) $out .= '<p>' . $e($item['component']) . ' <code>' . $e($item['source']) . '</code></p>';
        if ($assessment['custom']) {
            $out .= '<p>Press preserves the installation’s custom policy. Compare the browser response before any migration.</p>';
        } else {
            $header = (new CspPolicy())->build($this->config, new Request('GET','/',[],[],[]), Response::html(''), $assessment['managed']);
            $out .= '<p>Generated public baseline for HTTPS. Press adds page-specific permissions at render time.</p><pre>' . $e(str_replace('; ', ";\n", $header)) . '</pre>';
        }
        return $out . '</details></section>';
    }

    private static function labels(array $items): array
    {
        return array_map(static fn($item) => $item['component'] . ' · ' . ($item['type'] === 'inline-script'
            ? 'inline script' : $item['type'] . ' ' . $item['source']), $items);
    }

    private function item(string $theme, array $item): string
    {
        $e = self::escape(...);
        $scope = implode(', ', [...$item['pages'], ...$item['layouts']]) ?: ($item['page_slug'] ?? 'Theme');
        $text = '<div class="bp-csp-request"><strong>' . $e($item['purpose']) . '</strong> · ' . $e($item['type'])
            . ' · ' . ($item['required'] ? 'Required' : 'Optional') . '<p><code>' . $e($item['source']) . '</code></p>'
            . '<small>' . $e($item['component'] . ' · ' . $scope . ' · ' . $item['provenance']) . '</small>';
        if ($item['status'] !== 'auto') {
            $approve = $item['status'] === 'pending';
            $text .= $this->confirm($approve ? 'approve' : 'revoke', $approve ? 'Approve permission' : 'Revoke permission',
                $approve ? 'Only approve a source you trust for this component.' : 'This resource may stop working.',
                '<input type="hidden" name="theme" value="' . $e($theme) . '"><input type="hidden" name="permission" value="' . $e($item['id']) . '">');
        }
        return $text . '</div>';
    }

    private function confirm(string $action, string $label, string $help, string $fields = ''): string
    {
        $label = self::escape($label);
        return '<details><summary>' . $label . '</summary><p>' . self::escape($help)
            . '</p><form class="bp-form bp-csp-actions" method="post" action="/admin/security/csp#csp">' . $this->csrf->field() . $fields
            . '<label>Current password<input required type="password" autocomplete="current-password" name="current_password"></label>'
            . ($this->mfa ? '<label>Authenticator or recovery code<input required name="mfa_code" autocomplete="one-time-code"></label>' : '')
            . AdminLayout::submitButton($label, 'shield', 'class="bp-button" name="action" value="' . $action . '"') . '</form></details>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
