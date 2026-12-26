# Batoi Press 4.21.0 automatic Content Security Policy

## Tasks

- [x] Review Press 4.20.0, Theme Delivery 2 and the current Platform contract.
- [x] Introduce a bounded offline analyzer, a versioned declaration format and a registry of service permissions.
- [x] Derive the public policy from trusted files, installation approvals and authenticated configuration. Separate Admin, API and preview responses.
- [x] Check candidates before installation, activation or replacement. Reuse the theme transaction for recovery.
- [x] Bind page scripts and cached responses to their originating templates, configuration and approved scopes.
- [x] Add owner review, validation, rebuilding, migration and recovery in Security. Collect minimal local violation counts.
- [x] Extend authenticated Studio diagnostics and provide a Platform companion prompt.
- [x] Exercise migration, delivery, recovery, update and cache workflows in isolated installations. Check actual Chrome enforcement on desktop and mobile.
- [x] Document operation and validate the local release candidate independently of the public feed.

## Findings and decisions

The 4.20.0 installer enables enforcement. An installation with no explicit mode falls back to report-only. SecurityHeaders supplies site-wide video and CDN permissions and broad HTTPS image and media access. Response retains explicitly registered script hashes but loses render context across transformations. PublicPageCache keeps those hashes but has no policy revision. Theme changes and theme delivery have their own rollback boundaries. Security exposes the mode without a permission decision or a record of blocked resources.

Use one resolver in PHP. A theme may request a permission, while Press and the owner decide what is granted. The resolver takes the selected theme as input. There is no second active-theme pointer to synchronize. Changes in the active theme, source files, configuration, page or approval state select new metadata. A rollback selects the earlier inputs. Store only bounded, replaceable analysis data outside public storage. Keep approval history and migration snapshots private and independent of rebuilds.

The existing Platform companion in `specs/build/batoi-press-theme-delivery-companion.md` requires signed inventory, publisher and revision checks, an isolated preview, a locked commit and a tested rollback. Keep those gates and check CSP inside the same lifecycle. Optional declarations travel inside the existing signed theme manifest. Generated code remains subject to the existing allowlist.

Inline script hashes come from trusted source bytes or an explicit core registration. HTML can narrow a grant by demonstrating that the approved bytes are present. HTML cannot add a new hash or arbitrary origin. Never store a request nonce in a cached response. Keep legacy appearance styles working, isolate public integrations and retain route sandboxes.

Use a local release candidate for this change. Test against synthetic fixtures. Check signed upgrade integrity, rollback, generated headers and denied access before considering publication. Existing hosting rules remain with the operator until the native policy and external observations agree.

## Implementation

| Area | Decision and operating limits |
| --- | --- |
| Theme inspection | Inspect the existing package inventory, PHP template tokens, HTML attributes, local JS, recursive CSS, SVGs and optional `security.schema = 1` declarations. The analyser never runs submitted code or fetches dependencies. Preserve signed bytes and publisher, approval and integrity checks. |
| Permissions | Match an approval to the theme, component digest, directive, source, purpose, scope, integrity and required status. Recheck saved page code against its private record. Changes to authorised code can require a new decision. Keep pending proposals for review for 24 hours. Only an Owner can decide on a permission. |
| Enforcement | Use one generated policy per HTML response, with separate public, preview, Admin and API handling. Intersect stricter route policies. Normalise HTML newlines, compare delivered script bodies with trusted registrations and issue a hash only on an exact match. Keep dynamic script construction and inline event attributes blocked. |
| Compatibility | Registry entries for known fonts and embedded services cover specific browser destinations. A container permission grants no trust to downstream tags. Unknown sources require approval. Unresolved dynamic URLs need a developer review or a fixed declaration. Legacy CSS may require style-only inline permissions. The generated header limit is 7 KiB. |
| Performance and recovery | Use a bounded private index of file stamps and component approvals. Recheck changes before reusing metadata. Cache the originating theme, layout, page, code digest and script hashes with the HTML. Never cache a nonce response. Use the existing signed transaction or a local publication lock and journal for theme replacement. |
| Local operations | Admin and CLI share the installation policy service. Keep private files under the configured data directory. Use a reversible settings snapshot for approved migrations and retain independent backups. Leave custom policies and hosting configuration under their existing ownership. |
| Reporting | Accept bounded, grouped reports through the installation's `/csp-report` path. Keep up to 128 groups for seven days. Limit accepted reports to 24 per client and 240 per installation per minute. Do not store raw submissions or allow reports to change permissions. |
| Studio | Share aggregate diagnostics through the existing reporting consent. Separate configured mode from external observations. Only explicitly authorised, expiring `csp:manage` credentials may validate or rebuild. Keep approval, revocation, enforcement changes and rollback local. |

## Installation and release

The baseline is `v4.20.0` at `a7b6d6f2be18548f27f02a889ec8d0dc770c2dc7`. The public stable index, signature, release key document and ZIP all returned HTTP 200 and matched the local signed distribution. Chrome confirmed the ordinary index, cache-busted index and ZIP download. The 4.20.0 ZIP contains 1,908,118 bytes with SHA-256 `266d478eb04e1d094af46924cad0a15b071e5c4212f9bd41ecd1b06e344308c1`.

[4.21.0](../radpress/docs/releases/v4.21.0.md) is a backward-compatible minor upgrade. Build it from the release commit and verify the signed `batoi-press-4.21.0.zip`, `latest.json`, `latest.json.sig` and `release-public-keys.json`. Publish the ZIP before switching the stable index. Verify the public feed separately after upload.

The following files record the local 4.21.0-rc.1 evaluation. Keep them separate from the stable distribution.

| Local file under `dist/4.21.0-rc.1/` | Purpose |
| --- | --- |
| `batoi-press-4.21.0-rc.1.zip` | Signed installation and upgrade package, 1,957,811 bytes. SHA-256 `743ebabc553d7908034b11c9ad8496a4b758522a54e32de27c9d16edd036eff2`. |
| `candidate.json`, `candidate.json.sig` | Candidate index and detached signature. These files are for local evaluation only. |
| `release-public-keys.json` | Public key document matching the current stable distribution. |

The release verifier checked 594 mapped package entries and the separate installer inventory matched the expected digest for all 29 installation-only files. The source includes development tests, specifications, release management instructions and verification tools that are excluded by the normal distribution rules.

**No SQL or central configuration migration is required.** New sites use `headers.csp_mode = enforce` and `headers.csp_managed = true`. Upgrades preserve existing settings. PHP 8.3 or later and the existing ZIP requirements apply. Keep the configured private data directory writable and outside the public web root. The installation creates its own policy records. No manual hashes or web server edits are needed for routine management.

The refreshed candidate describes Batoi Press as a database-free CMS. Chrome verified the installer, default homepage and search description. The homepage, smoke, backup and updater checks passed again, including signed upgrades from 4.20.0, rollback and recovery with both test themes. Upgrading preserves existing site copy. Theme delivery recognises the full set of original content files from either 4.20 or 4.21. A mix of the two homepages or any additional content keeps the site classified as populated.

Use the [owner guide](../radpress/docs/security.md#manage-content-security-policy), [theme declaration and packaging guidance](../radpress/docs/theme-development.md#browser-permissions-in-press-421), [upgrade, recovery and hosting procedure](../radpress/docs/update-recovery.md#upgrade-and-recover-csp), [Studio API contract](../radpress/docs/studio-health.md#csp-migration-and-maintenance) and [Platform companion prompt](batoi-platform-press-csp-prompt.md).

## Acceptance record

All 97 PHP and three JavaScript test entrypoints passed on the isolated CSP snapshot before the terminology update using PHP 8.4.17. Twelve additional runs supplied the optional signed and generated theme fixtures. The six focused checks for analysis, governance, policy, theme lifecycle, baseline and updater compatibility also passed on PHP 8.3.30 and 8.5.2. All 50 changed PHP files in the candidate passed syntax checks. The Chrome harness passed the Node syntax check. The bundled UIF 4.2.0 verification and the release artifact verifier passed.

For a repeat run, use a disposable checkout with the changes in this inventory. Run `php .github/scripts/run-tests.php`, then `node .github/scripts/csp-browser.cjs` with Playwright on the Node module path and Google Chrome installed. Supply the reviewed packages to the individual delivery tests. The standard test runner reports a skip or inventory-only result when optional external fixtures are absent.

| Scenarios in the brief | Checks |
| --- | --- |
| 1 | Installed the signed ZIP over HTTP on a disposable site in Chrome 159. Setup GET, POST, locked setup, public home, login and owner Security all enforced CSP. Desktop and mobile covered 95 resources in the initial check and 93 after the terminology update with no unexpected violations, JavaScript errors or failed requests. |
| 2–7, 17 | Exercised compatible, incompatible and optional theme permissions, preview, switching, activation, template replacement, rollback and interrupted publication in `csp_theme_lifecycle.php` and the theme tests. Additional signed delivery fixtures covered Real Estate 1.2.0, Association, E-commerce, Newspaper and generated packages. Verified recovery after worker interruption and reactivation without reinstalling. |
| 8–9, 13–14, 18 | `csp_policy.php`, `csp_analysis.php`, `security_baseline.php`, `public_delivery.php` and editor tests cover page authorisation, stale grants, mounted report URLs, CRLF, gzip, nonces, cache scope, isolated routes, sandbox intersection and changed scripts. The editor fixture now includes all six required layouts. |
| 10–12 | Ran `.github/scripts/csp-browser.cjs` in Chrome at 1440 × 960 and 390 × 844. Checked cache misses and hits, slider, navigation, theme controls, contact validation, login, reporting, approval, revocation and reauthentication. Intercepted provider responses locally for GA4, reCAPTCHA v3, a Google font stylesheet, Maps and a privacy-enhanced YouTube frame. PHP checks cover v2, other video paths and disabled services. |
| 15–16, 19 | `csp_governance.php` exercises custom and report-only modes, multiple hosting headers, CLI dry runs and rollback, dedicated credentials, consent withdrawal, invalid reports, privacy, rate limits and retention. Browser tests confirm deliberate injection is blocked and grouped reports reach Security. |
| 20 | Used the signed stable updater to apply the candidate to a customised default theme and a separate custom theme. Verified 36 protected files per case, preserved mode or custom policy, cache miss and hit, pre-update backup, rollback to 4.20.0 and safety recovery to the candidate. Restore overlays archived paths. A newly added class, preserved directory or newer installation receipt may remain on disk. Verify the running version and active theme after restore. |

### Boundaries

Candidate acceptance used private synthetic sites. The third-party browser fixtures test Press resource permissions and interactions. They do not establish provider uptime, production keys, payment settlement or mail delivery. That evaluation made no changes to production sites, hosting rules or public release channels. Confirm the externally delivered policy on each hosting stack before removing any temporary adjustment. Human review remains necessary for generated destinations, unusual legacy scripts and deliberate custom policies.

## Files by folder

The release source includes 58 modified files and 16 new files, including the terminology update. The table excludes generated candidate files listed above.

| Folder | Modified | New |
| --- | --- | --- |
| `.` | `.gitignore`, `README.md` | — |
| `.github/scripts` | `verify-release-artifacts.php` | `csp-browser.cjs` |
| `public_html` | `install.php` | — |
| `public_html/assets/css` | `style.css` | — |
| `radpress/admin` | `ConnectionController.php`, `DeliveryController.php`, `PageController.php`, `SecurityController.php`, `ThemeTemplateController.php`, `UpdateController.php` | `CspPanel.php` |
| `radpress/api` | `ApiController.php` | — |
| `radpress/application` | `DeliverySite.php`, `HealthAssessment.php`, `HealthRules.php`, `ThemeDelivery.php`, `ThemeDeployment.php`, `ThemeDrafts.php`, `ThemeStarter.php` | — |
| `radpress/config` | `security.json`, `site.json`, `update.json` | — |
| `radpress/content/pages/home` | `body.html`, `meta.json` | — |
| `radpress/core` | `App.php`, `Config.php`, `delivery-pins.json`, `PublicPageCache.php`, `Request.php`, `Response.php`, `Router.php`, `Theme.php`, `ThemeCompatibilityInspector.php`, `ThemeInstaller.php`, `ThemeManager.php` | — |
| `radpress/core/content` | `ContentTransaction.php` | — |
| `radpress/docs` | `plugins.md`, `release-management.md`, `security.md`, `studio-health.md`, `theme-development.md`, `update-recovery.md` | — |
| `radpress/docs/releases` | `v1.0.0.md`, `v1.4.0.md`, `v2.0.0.md`, `v2.3.0.md` | `v4.21.0.md` |
| `radpress/security` | `AccessTokenRepository.php`, `AdminAccess.php`, `MachineAccessPolicy.php`, `MachineAuthenticator.php`, `SecurityHeaders.php` | `CspAnalyzer.php`, `CspManager.php`, `CspMigration.php`, `CspPolicy.php`, `CspReports.php`, `CspSources.php`, `csp-maintenance.php` |
| `radpress/tests` | `editor_experience.php`, `security_baseline.php`, `theme_compatibility.php`, `theme_delivery.php`, `theme_deployment.php` | `csp_analysis.php`, `csp_governance.php`, `csp_policy.php`, `csp_theme_lifecycle.php` |
| `radpress/updates` | `UpdateRunner.php`, `UpdateStorage.php` | — |
| `specs` | — | `automatic-csp-4.21.0.md`, `batoi-platform-press-csp-prompt.md` |
