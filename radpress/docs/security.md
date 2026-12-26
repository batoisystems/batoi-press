# Security

Batoi Press establishes secure defaults and structure:

- Sensitive directories include `.htaccess` deny rules.
- HTML content is sanitized before rendering.
- Configuration is JSON and not executable PHP.
- Installer access is blocked by `radpress/config/installed.lock`.
- Password hashes use `password_hash()`.
- Secure, HTTP-only, SameSite session cookies are paired with configurable idle
  and absolute authenticated-session lifetimes.
- Authenticated sessions are inventoried by hashed identifier with bounded
  source metadata. Users can revoke other sessions after password and, when
  enabled, MFA verification; revocation takes effect on the next request.
- Standards-based TOTP two-factor authentication is available to every account.
  Secrets use authenticated encryption under `BATOI_PRESS_SECRET_KEY` or a
  generated `0600` host key in `radpress/data/security/master.key`.
- Recovery codes are displayed once, stored only as password hashes, consumed
  on use, and required alongside the password when MFA is used to change
  machine credentials.
- CSRF tokens protect admin write forms.
- File-backed login rate limiting protects login attempts.
- Admin routes redirect to login when not authenticated.
- Media uploads use allowlisted extensions, generated filenames, size limits,
  executable-content denial, and MIME/signature-to-extension validation.
- Admin write actions record audit log entries.
- Admin route access is enforced by role before controllers run.
- Author-role users can manage only posts assigned to their username.
- Blocked route and post ownership attempts are recorded in the audit log.
- A versioned machine-access token repository foundation stores only password hashes, restricts tokens to explicit scopes, supports expiry and revocation, and keeps token metadata out of public routes.
- Every routed response receives MIME-sniffing, frame, referrer, and permissions
  safeguards. HTTPS responses receive HSTS. New installations enforce CSP by default.
  Updates preserve the existing installation’s security settings.
- Stable updates require Ed25519 signatures over canonical release metadata and
  every installable file checksum. Public verifier keys ship by key ID;
  private release keys remain offline in excluded runtime security storage.

Run the local security baseline check with:

```text
php radpress/tests/security_baseline.php
php radpress/tests/machine_access.php
php radpress/tests/mfa_security.php
php radpress/tests/release_signature.php
```

## Browser header configuration

### Manage Content Security Policy

In Press 4.21, sign in as the **Owner** and open **Admin → Security →
Content Security Policy** (`/admin/security#csp`). Check the mode, active
theme and version, last generation and last successful validation. The
public policy follows the active theme and the resources used by the page.
Admin has its own policy. A theme preview runs under enforcement even when
the public site uses report-only mode.

1. Select the theme and choose **Review permissions**. Under **Proposed
   changes**, compare the requested and removed resources. Check the
   component, purpose, exact source and pages affected.
2. A compatible theme needs no manual permission. For **Approval required**,
   approve only a verified dependency using the current password and, if
   enabled, a second factor. Retry the original theme operation. A required
   pending permission stops activation. An optional one stays unavailable
   until approved. For **Review required**, test the flagged behaviour.
   A **Blocked** item needs a correction by the theme author.
3. Choose **Validate website** to check the installed files and settings.
   Use **Rebuild policy** after recovering files or when the stored
   information appears stale. Neither action grants new permissions or
   tests the hosting response. Check the affected pages in Chrome.
4. **Approved external services** lists site integrations and dependencies of the selected theme.
   Revoke a manual approval there. **Restore previous permissions** undoes
   the latest approval or revocation across the installation. Only matching
   resources can use a restored permission. Recheck any affected pages.

**Advanced** shows the active revision, trusted theme script hashes and,
for a generated policy, an HTTPS baseline. The policy on a particular page
can differ. Press calculates hashes for trusted scripts. Layout edits,
page-specific scripts and integration settings can change what the browser
receives. Routine theme changes require no hand-written policy or server edits.

Press hashes the standard palette and typography on ordinary pages. Layouts
with dynamic styles, legacy theme CSS and certain widgets can still require
inline style elements or attributes. These exceptions apply only to CSS.
Keep JavaScript in local files. Use the page code fields only for trusted
administrator changes. A changed component may require a new approval.
Press limits a generated header to 7 KiB. If it exceeds that size, Press
logs a warning and uses the restrictive baseline. Shorten the dependency
list and move inline scripts into local assets before validating again.

New installations use managed enforcement. Updates keep the installation's
`headers.csp_mode` in `radpress/config/security.json`. A missing mode means
implicit `report-only`. Explicit `report-only` reports violations without
blocking, `enforce` blocks violations, and `off` suppresses the normal policy.
A custom `headers.content_security_policy` remains under the security owner's
control. Review the [migration and recovery procedure](update-recovery.md#upgrade-and-recover-csp)
before changing an existing mode or retiring a hosting rule.

### Investigate a blocked resource

1. Open **Recent violations**. Match the directive, resource origin or
   `inline` marker, page category, theme, revision and time to an actual
   failure. A browser report is untrusted. Never approve a resource solely
   because it appears here.
2. Reproduce the issue in a clean Chrome profile. In **Network**, inspect
   the final HTML document's response headers. In **Console**, identify the
   blocked resource and the action that triggered it. Check the public page,
   preview and Admin separately. Retest with a fresh request and a cache hit.
3. For an inline script, compare its source with the trusted component.
   Check whether a proxy rewrites, combines or minifies the HTML. A byte
   change can invalidate the hash. Move inline event handlers into a local
   script using `addEventListener`. For a remote resource, check the
   integration setting or [theme declaration](theme-development.md#browser-permissions-in-press-421).
   Keep the permission specific to the feature. Avoid wildcards,
   `unsafe-inline` for scripts and `unsafe-eval`.
4. If Press permits the resource and Chrome still blocks it, inspect all
   enforced headers, comma-separated policies and any CSP meta element.
   [Browsers apply every enforced policy](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Content-Security-Policy#multiple_content_security_policies).
   Compare the origin and CDN responses for the same page. A hosting override
   can replace a header even when there is only one. Preserve deliberate
   restrictions and involve the hosting administrator.

Generated HTML directs reports to the installation's `/csp-report`.
Press accepts bounded POST requests, keeps up to 128 groups for seven days
in private storage and prunes expired groups on the next report or review.
It discards raw reports, full URLs, query strings and script samples. A
delayed report can have an unknown revision. If no reports arrive, check
the canonical base URL, the reporting path and the status of the POST.
An accepted report returns 204. A 429 indicates rate limiting and a 503
calls for a private storage check. An empty list cannot confirm enforcement.
See [Studio health](studio-health.md#site-assessments-and-reporting-consent)
for reporting limits and sharing controls.

### Contact forms and Google Maps

Built-in contact and custom forms support **reCAPTCHA V3** and **V2 checkbox**
keys. V3 is the default in Settings. An explicit V2 selection or a configured
legacy V2 key pair keeps its V2 behavior. Supply a matching site and secret
key when changing versions. Incomplete credentials fail verification.

V3 checks the expected action, a minimum score of 0.5, and the hostname of the
configured base URL. Preserved copies of the bundled Contact layout also use
the selected mode. A custom contact template can call
`\Batoi\Press\Application\Recaptcha::markup($contact, 'contact')` inside
the form to use the selected built-in integration. Forms running their own
reCAPTCHA integration remain responsible for their own verification.
See [Google’s V3 guidance](https://developers.google.com/recaptcha/docs/v3).

Generated CSP includes Google's path-scoped reCAPTCHA script/connect sources
and both Google frame endpoints for the configured contact page and other
pages containing reCAPTCHA markup when the integration site key is set.
For a custom integration, use
**Allow reCAPTCHA used by a custom theme** in Settings
(`recaptcha_custom_theme: true` in `integrations.json`). The switch declares
browser dependencies across public pages. The theme still needs to render
its widget and handle verification. Configured verification remains in force.
See [Google's CSP guidance](https://developers.google.com/recaptcha/docs/faq).
For installations using an explicit custom policy, maintain the complete policy
under `headers.content_security_policy` in `radpress/config/security.json`.
This replaces the generated public policy. Retain your existing directives
and explicitly authorize necessary inline code by hash or nonce. Include
`https://www.google.com/recaptcha/` and `https://www.gstatic.com/recaptcha/` in
`script-src`, both `https://www.google.com/recaptcha/` and
`https://recaptcha.google.com/recaptcha/` in `frame-src`, and
`https://www.google.com/recaptcha/` in `connect-src`. Do not add whole-origin
wildcards or disable CSP. Omit `upgrade-insecure-requests` from report-only
policies. Test the actual browser response for hosting-injected policies too.

Google Maps embeds are independent of reCAPTCHA. Enable **Allow Google Maps
embeds** in Settings (`google_maps_embed: true` in `integrations.json`) to add
`https://www.google.com/maps/embed` and `https://www.google.com/maps/embed/`
to generated `frame-src`. These cover the shared-map URL and Embed API paths.
The Maps JavaScript API requires its own review. A theme can also declare
the specific map frame it uses. For a custom policy, ask the security owner
to check the corresponding frame source. Inspect the actual iframe URL
before changing CAPTCHA settings.

Contact email uses UTF-8 HTML for server mail and Mailgun. Visitor fields are
escaped and message line breaks retained; submitted HTML remains literal text.
Mailgun also receives the original plain-text alternative. Server mail carries
MIME headers and quoted-printable encoding. Reply-To is validated at the mail
service boundary as well as by the public contact controller.

Security diagnostics identify generated versus custom policy without exposing
private keys. Contact delivery failures return a neutral visitor message and
request reference; the private audit records that reference, not enquiry content
or raw provider errors.

### Theme and installation safeguards

Theme ZIP uploads undergo non-executing compatibility inspection before
installation. The inspection rejects unsafe paths, links, encrypted entries,
archive-limit violations, likely secrets, prohibited PHP execution operations,
invalid PHP syntax, and direct output from common request globals. Press
assesses literal scripts and remote dependencies for CSP compatibility.
Unsafe inline handlers and JavaScript URLs need repair. Inspection cannot
establish the trustworthiness of a publisher. Verify the source and preview
the theme before activation.

The generated local encryption key and all encrypted runtime secrets are
excluded from release packages. Back it up through an operator-controlled
secret process; losing the key requires MFA recovery/reset rather than exposing
the protected value.

Admin → Security includes read-only diagnostics for Sodium, signed-update
policy, private runtime storage, ZIP support, and HTTPS. A Review result is an
operator prompt, not an automatic configuration change.

## Machine Access

Version 2.0 exposes its governed API and MCP routes only after authentication,
rate limits, audit attribution, atomic file replacement, revision preconditions,
idempotency, and protocol tests. OAuth access for end-user Claude and ChatGPT
connections uses an established external OAuth 2.1/PKCE authorization server;
an Admin Console session or password is never an API credential.


## Local upgrade review — 2026-10-04

The scoped review of `radpress/security/` identified and remediated three transaction issues: session registration used the wrong user shape, MFA recovery codes could be consumed concurrently, and quota checks did not atomically reserve attempts. Actual login/revocation and concurrent recovery/quota fixtures cover the fixes. A subsequent Standard review covered first-party core/content, admin, application, AIF, API/MCP, updater, entrypoint, theme and release boundaries. It additionally found and fixed rejected-stage signature bypass, unbounded archive extraction, audit CSV formula injection and MFA step-up quota reset. Current-source independent rereviews and targeted regressions pass. Vendor/UIF manual review and real-host acceptance remain outside this assurance.

Plugin packages require owner approval, verified signatures/inventories and explicit compatibility/capability declarations. Native PHP executes with application privileges; the SDK does not sandbox hostile code. Private settings/data use revision checks and bounded schemas. Declarative migrations snapshot state, reject conflicts and refuse incompatible rollback. Recovery markers disable optional loading before public boot; core admin avoids native plugin execution.

Custom forms apply server validation, CSRF/nonces, quotas, escaping and configured CAPTCHA. Encrypted queued delivery is at least once with bounded leases/retries; receivers must deduplicate delivery IDs. Queued jobs and retained redacted submissions now commit in the same atomic JSON mutation; retry identities bind the original payload. Queue-capacity/fingerprint failure fixtures preserve existing storage. Actual low-disk/interrupted-process host behavior and direct private-path HTTP exposure remain release checks.

`composer audit --locked --format=json --no-interaction` reported no known advisories and no abandoned packages on 2026-10-04. The current lock file contains `firebase/php-jwt` 7.1.0 under BSD-3-Clause. This is a point-in-time advisory check, not a guarantee that dependencies have no vulnerabilities. Optional JWT code is loaded only when used.

## 5.0 development boundaries — 2026-11-08

Commerce starts disabled. Owner setup uses CSRF, revision checks, password/MFA
reauthentication and account throttling. Orders and financial product changes
require owner/admin access once commerce is enabled or has been used. Existing
machine credentials gain no commerce or theme-generation authority.

Stripe callbacks verify raw-body signatures and timestamps, then retrieve the
merchant session before applying order/installation/amount/currency/mode-bound
transitions. Browser return URLs cannot mark payments successful. Customer data
and payment credentials use the host secret store; logs contain order/request
references. Host-key creation is serialized to prevent concurrent first writes
from producing incompatible encryption keys.

Stock, orders and outbox effects use a shared recoverable journal. Late payments
without available stock require merchant resolution. Runtime rollback preserves
product state after commerce has been used. Core update backups are not complete
commerce backups; see the [operator boundary](commerce.md#recovery-and-operations).

The owner UIF theme kit accepts bounded, validated design data. Executable source
comes from bundled templates and passes the existing compatibility inspector.
Generated themes still require ordinary inactive installation, preview and human
activation. No unrestricted AI file-write/execute/approve tools were added.

The current locked Composer audit on 2026-11-08 returned no known advisories or
abandoned packages. Commerce fault/concurrency, theme-generation and plugin-tool
fixtures pass locally. Fresh comprehensive source/vendor review, actual hosting
and Stripe acceptance, and complete accessibility checks remain release gates.
