<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Core\{Request, Response};
use Batoi\Press\Security\{AdminAccess, MachineAccessException, RateLimiter, StudioPairing, StudioResolver};

trait StudioConnection
{
    public function studio(Request $request, StudioResolver $resolver): Response
    {
        $session = $this->csrf->session();
        $outcome = 'review';
        try {
            if (AdminAccess::role($this->user) !== 'owner') throw new MachineAccessException('Owner access required.', 403, 'owner_required');
            StudioPairing::origin($this->config, $request);
            if ($request->path === StudioPairing::REVIEW) {
                if ($request->method !== 'GET' || array_keys($request->query) !== ['request']
                    || !StudioPairing::validId($request->query['request'])) throw StudioPairing::conflict();
                if (!(new RateLimiter($this->config->paths(), 20, 300))->consume('studio-review:' . $this->username())) {
                    throw new MachineAccessException('Too many requests. Retry in five minutes.', 429, 'rate_limited');
                }
                $id = $request->query['request'];
                $descriptor = $this->tokens->reviewStudio($id, $resolver);
                $nonce = bin2hex(random_bytes(24));
                $session->set('studio_review', [
                    'id' => $id, 'digest' => $descriptor['digest'], 'nonce' => $nonce, 'owner' => $this->username(),
                    'session' => hash('sha256', session_id()), 'until' => strtotime($descriptor['expires_at']),
                ]);
                $response = $this->studioReview($descriptor, $nonce);
            } else {
                $choice = $request->input('decision');
                $manage = in_array($choice, ['revoke', 'share_operations', 'hide_operations'], true);
                $allowed = ['decision', 'csrf_token', 'current_password', 'mfa_code', ...($manage
                    ? ['connection_id'] : ['review', 'principal', 'days'])];
                if ($request->method !== 'POST' || $request->query || array_diff(array_keys($request->post), $allowed)
                    || (!$manage && !in_array($choice, ['approve', 'decline'], true))
                    || !$this->csrf->validate($request->input('csrf_token'))) throw StudioPairing::conflict();
                $review = $session->get('studio_review');
                if (!$manage && (!$review || $review['owner'] !== $this->username() || $review['until'] <= time()
                    || !hash_equals($review['session'], hash('sha256', session_id()))
                    || !hash_equals($review['nonce'], $request->input('review')))) throw StudioPairing::conflict();
                $auth = $this->reauthenticate($request);
                if ($auth !== 'ok') {
                    $limited = $auth === 'limited';
                    throw new MachineAccessException($limited ? 'Retry in five minutes.' : 'Check your password and any required two-factor code. Return to the form to retry.',
                        $limited ? 429 : 403, $limited ? 'rate_limited' : 'reauth_required');
                }
                if ($manage && $choice !== 'revoke') {
                    $this->tokens->shareOperations($request->input('connection_id'), $choice === 'share_operations');
                    $outcome = $choice;
                } elseif ($choice === 'revoke') {
                    $this->tokens->revokeStudio($request->input('connection_id'));
                    $outcome = 'revoked';
                } else {
                    $days = filter_var($request->input('days', '30'), FILTER_VALIDATE_INT);
                    $outcome = $this->tokens->decideStudio($review['id'], $review['digest'], $choice === 'approve',
                        $this->username(), $request->input('principal'), (int)$days, $resolver);
                }
                if (!$manage || $choice === 'revoke') $session->remove('studio_review');
                $response = Response::redirect('/admin/connections', 303);
            }
        } catch (MachineAccessException $e) {
            $outcome = $e->errorCode();
            $response = $this->studioError($e->getMessage(), $e->status());
        } catch (\Throwable) {
            $outcome = 'temporarily_unavailable';
            $response = $this->studioError('Unable to verify the request. Check Connections before retrying.', 503);
        }
        $this->audit->record($this->username(), 'connections.studio', $request->path, $this->ip($request),
            $response->status() < 400 ? 'success' : 'failed', ['request_id' => $request->requestId, 'result' => $outcome]);
        return $response->withHeader('Cache-Control', 'private, no-store');
    }

    private function studioError(string $message, int $status): Response
    {
        $body = AdminLayout::pageHeader('Press Studio reporting', 'Request could not be completed.')
            . '<p class="bp-error" role="alert">' . $this->e($message) . '</p>'
            . AdminLayout::buttonLink('Back to Connections', '/admin/connections', 'back', true);
        return Response::html($this->layout('Connections', $body), $status);
    }

    private function studioFacts(array $data): string
    {
        $html = '<dl class="bp-studio-facts">';
        foreach (['workspace_name' => 'Workspace', 'workspace_uid' => 'Workspace ID', 'site_name' => 'Site', 'site_uid' => 'Site ID',
            'environment' => 'Environment', 'base_url' => 'Base URL', 'installation_id' => 'Installation UUID', 'connection_id' => 'Connection ID',
            'principal' => 'Reporting principal', 'connected_at' => 'Connected', 'expires_at' => 'Grant expires', 'last_read' => 'Last successful health read'] as $key => $label) {
            if (!isset($data[$key])) continue;
            $value = $this->e($data[$key]);
            if (in_array($key, ['connected_at', 'expires_at', 'last_read'], true) && ($when = strtotime($data[$key]))) {
                $value = gmdate('d M Y, H:i:s', $when) . ' UTC';
            }
            if ($key === 'environment') $value = $value === 'live' ? '<strong class="bp-status-badge is-draft">Live</strong>' : ucfirst($value);
            $html .= '<div><dt>' . $label . '</dt><dd>' . $value . '</dd></div>';
        }
        return $html . '</dl>';
    }

    private function studioPassword(): string
    {
        return '<label>Current password<input type="password" name="current_password" autocomplete="current-password" required></label>' . $this->mfaField();
    }

    private function studioReview(array $descriptor, string $nonce): Response
    {
        $disconnect = $descriptor['operation'] === 'disconnect';
        $deadline = $descriptor['expires_at'];
        unset($descriptor['expires_at']);
        $binding = $this->tokens->studioStatus()['binding'];
        $body = AdminLayout::pageHeader('Press Studio reporting', 'Awaiting approval · Request expires ' . gmdate('d M Y, H:i:s', strtotime($deadline)) . ' UTC',
            AdminLayout::buttonLink('Connections', '/admin/connections', 'back', true))
            . '<section class="bp-admin-section"><h2>' . ucfirst($descriptor['operation']) . ' reporting</h2>'
            . $this->studioFacts($descriptor + ($binding ?? []))
            . '<p><code>health:read</code> shares public content findings, runtime health, configured security policies and storage usage. Studio retains reporting history. Public evidence includes URL paths, SEO, structured data and analytics setup. Optional operational totals start off for each new grant.</p>'
            . '<form method="post" action="' . StudioPairing::DECISION . '" class="bp-form">' . $this->csrf->field()
            . '<input type="hidden" name="review" value="' . $nonce . '">';
        $eligible = true;
        if ($disconnect) {
            $body .= '<p>Approval immediately revokes this connection and any pending replacement.</p>';
        } else {
            $options = $this->principalOptions(true);
            $eligible = str_contains($options, ' selected');
            if (!$eligible) $body .= '<p role="alert">Reporting is unavailable for this Owner. Check the machine access policy.</p>';
            $body .= '<div class="bp-studio-facts"><label>Reporting principal<select name="principal">' . $options . '</select></label>'
                . '<label>Grant duration<select name="days">';
            foreach (StudioPairing::DURATIONS as $days) {
                $body .= '<option value="' . $days . '"' . ($days === 30 ? ' selected' : '') . '>' . $days . ' days</option>';
            }
            $body .= '</select></label></div><p>Keep Studio open. The new grant starts only after Studio verifies this installation and confirms storage.</p>';
        }
        $body .= $this->studioPassword() . '<div class="bp-actions">'
            . ($eligible ? AdminLayout::submitButton($disconnect ? 'Approve disconnection' : 'Approve connection', 'check', 'class="bp-button" name="decision" value="approve"') : '')
            . AdminLayout::submitButton('Decline', 'back', 'class="bp-button bp-button-secondary" name="decision" value="decline"')
            . '</div></form></section>';
        return Response::html($this->layout('Connections', $body));
    }

    private function studioPanel(): string
    {
        $state = $this->tokens->studioStatus();
        $status = $state['status'];
        $binding = $state['binding'];
        $message = match ($status) {
            'Connecting' => 'Waiting for Studio to verify this installation and confirm secure storage. Keep Studio open.',
            'Awaiting approval' => 'Open the request from Studio to review it.',
            'Connected' => 'Studio can read reports. Assessment freshness is shown separately in Hosting Health.',
            'Revoked' => 'Studio access has stopped. Start a fresh request in Studio to reconnect.',
            'Expired' => 'Start a new request in Studio to resume reporting.',
            'Needs attention' => 'Check the installation, accounts and machine permissions before retrying in Studio.',
            default => 'Select Connect reporting in Studio for the desired site and environment.',
        };
        $html = '<section class="bp-admin-section" data-bp-studio-status="' . $status . '"><header><div><h2>Press Studio reporting</h2>'
            . '<p role="status"><strong>' . $status . '</strong> · ' . $message . '</p></div>'
            . AdminLayout::buttonLink('Hosting Health', '/admin/health', 'chart', true) . '</header>';
        $html .= '<p>Reports include public paths, search and structured data checks, analytics setup, runtime, policy and storage. '
            . 'Manual credentials cannot read optional operational data.</p>';
        if (in_array($state['attempt'], ['declined', 'aborted', 'expired'], true)) {
            $html .= '<p role="alert">Latest request ' . $state['attempt'] . '. No new grant was activated. Start again from Studio.</p>';
        }
        if ($status === 'Connecting') $html .= '<progress aria-label="Connecting to Studio"></progress> <a href="/admin/connections" data-bp-studio-refresh>Refresh status</a>';
        if ($binding) {
            $html .= '<h3>Current grant · ' . $binding['status'] . ' · <code>health:read</code></h3>'
                . $this->studioFacts(['connection_id' => $binding['id'], 'last_read' => $binding['last_read'] ?? 'No reads yet'] + $binding)
                . '<div class="bp-actions">';
            foreach (['renew', 'replace'] as $action) {
                $url = 'https://www.batoi.com/bpstudio/?' . http_build_query(['operation' => $action, 'workspace_uid' => $binding['workspace_uid'],
                    'site_uid' => $binding['site_uid'], 'environment' => $binding['environment'], 'connection_id' => $binding['id']]);
                $html .= AdminLayout::buttonLink(ucfirst($action) . ' in Studio', $url, 'refresh', true, true);
            }
            $html .= '</div>';
        }
        $sharing = !empty($binding['operations']);
        $html .= '<details><summary>Operational reporting · ' . ($sharing ? 'Shared' : 'Off') . '</summary>'
            . '<p>Shares aggregate sign-in failures, rate-limit blocks, updates, backup checks, form acceptance and delivery counts. '
            . 'Includes available history for the last 31 completed UTC days and current queue counts. '
            . 'Studio retains prior reports. Renewing or replacing a grant turns sharing off.</p>';
        if ($binding && ($binding['status'] === 'Connected' || $sharing)) {
            $decision = $sharing ? 'hide_operations' : 'share_operations';
            $html .= '<form class="bp-form" method="post" action="' . StudioPairing::DECISION . '">'
                . $this->csrf->field() . '<input type="hidden" name="connection_id" value="' . $this->e($binding['id']) . '">'
                . $this->studioPassword() . AdminLayout::submitButton($sharing ? 'Stop sharing totals' : 'Share operational totals',
                    'check', 'class="bp-button" name="decision" value="' . $decision . '"') . '</form>';
        } else {
            $html .= '<p>Connect reporting first. Only a local Owner can enable sharing for the active grant.</p>';
        }
        $html .= '</details>';
        $target = $binding['id'] ?? $state['pending'];
        if ($target) {
            $html .= '<details><summary>Revoke Studio access</summary><form class="bp-form" method="post" action="' . StudioPairing::DECISION . '">'
                . $this->csrf->field() . '<input type="hidden" name="connection_id" value="' . $this->e($target) . '">'
                . '<p>Stops this connection and any pending change immediately. Manual credentials are unaffected.</p>'
                . $this->studioPassword() . AdminLayout::submitButton('Revoke Studio access', 'delete', 'class="bp-button bp-button-danger" name="decision" value="revoke"')
                . '</form></details>';
        }
        return $html . '</section>';
    }
}
