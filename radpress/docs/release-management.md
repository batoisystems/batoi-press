# Release Management

Batoi Press uses explicit release versions. Every repository release must increment the installed version in `radpress/config/update.json` before building the release package or publishing the stable manifest.

## Version Policy

Use semantic versioning until `1.0.0`:

- Patch release: bug fixes, documentation corrections, small visual corrections, and low-risk compatibility fixes.
- Minor release: new admin capabilities, new workflows, theme changes, update-system improvements, bundled asset changes, or user-visible behavior changes that remain backward compatible.
- Major release: breaking changes to content format, theme contracts, public routes, update package format, installation layout, or minimum runtime requirements.

Pre-`1.0.0` releases may still change internal APIs, but public content files, theme templates, installer behavior, and update packages should remain backward compatible unless the release notes call out a migration.

From `1.0.0` onward, public content files, theme templates, installer behavior, public routes, and update package contracts are stable unless release notes document a migration.

## Release Checklist

The release wrapper checks that the bundled Batoi UIF matches the latest stable release before signing. Run `php .github/scripts/sync-batoi-uif.php --check-latest` as a preflight. If a newer stable Batoi UIF is available, sync it and verify the Press browser workflows before committing the release.

Build new releases with `php tools/build-committed-release.php` after committing
tracked changes using the maintainer's private local tooling. The `tools/`
directory is intentionally not distributed through GitHub. The build wrapper uses
the local builder/manifest helpers against an archive of the committed source.
The non-signing CI tools live under `.github/scripts/`.

The local wrapper requires committing
tracked changes. It archives HEAD, excludes untracked files, keeps the offline key
outside the archive, refuses to overwrite an existing versioned ZIP, and verifies
the result. The private temporary source tree is retained for inspection. The
lower-level builder remains available for controlled fixtures, not as a release
from a populated installation.

The release builder sets Unix ZIP modes explicitly to `0644` for files and
`0755` for directories. Artifact verification checks both modes before publication.

The GitHub release workflow now verifies existing offline-signed artifacts for
the exact selected tag; it never creates an unsigned replacement index. Candidate
releases use `candidate.json`. It intentionally **does not deploy the website**.
The former SSH path is disabled pending operator-pinned host keys, coordinated
rollback-safe metadata publication and public checksum/signature readback. Existing
deployment secrets do not enable this unimplemented path. Use the reviewed manual
distribution process and publish the ZIP before the index; do not treat the
verification workflow's success as public deployment success.

Before publication run `php .github/scripts/run-tests.php` (requires Node for JavaScript
regressions). Push/PR CI runs the same standalone entrypoints on PHP 8.3, 8.4 and
8.5. A local pass does not establish that the remote matrix has run.

Prerelease versions (for example `3.0.0-rc.1`) use a signed `candidate.json` and `candidate.json.sig`, and a GitHub prerelease. Do not replace the stable `latest.json` pair until production acceptance is complete. Candidate installation uses the signed ZIP through Admin → Updates.

- [ ] Decide the next version number from the version policy.
- [ ] Update `radpress/config/update.json`.
- [ ] Update user-facing documentation when behavior changes.
- [ ] Add release notes for the version.
- [ ] Run PHP syntax checks for changed PHP files.
- [ ] Run `php radpress/tests/smoke.php`.
- [ ] Run `php radpress/tests/update_runner.php` when update or release packaging changed.
- [ ] Build the package with the maintainer's local release tooling.
- [ ] Confirm the offline Ed25519 signing key is available only in private release storage.
- [ ] Generate the public manifest from the verified package.
- [ ] Verify package structure, version, checksum, and excluded runtime state.
- [ ] Confirm regression scripts/fixtures under `radpress/tests/`, integration credentials/proposals, storage locks and offline keys are excluded by both the builder and artifact verifier.
- [ ] Verify `dist/batoi-press-{version}.zip` excludes generated runtime state.
- [ ] Verify `dist/latest.json` uses the same version and correct SHA-256 checksum.
- [ ] Commit the release changes.
- [ ] Tag the commit as `v{version}`.
- [ ] Publish the GitHub release and public Batoi manifest/package.

## Current Release Track

- [4.21.0](releases/v4.21.0.md) adds automatic Content Security Policy management, owner review of resource permissions and policy diagnostics. It standardises the product description as a database-free CMS.
- [4.20.0](releases/v4.20.0.md) adds backup verification, protection, storage cleanup and recovery with a safety copy.
- [4.19.0](releases/v4.19.0.md) adds the admin finder, responsive navigation, incremental list loading and widget controls for post sidebars.
- [4.18.0](releases/v4.18.0.md) adds optional demo imports and theme customization.

- `4.15.2` lets a site owner import signed Exchange download settings in Admin. See the [4.15.2 release notes](releases/v4.15.2.md).
- `4.15.1` releases the owner session before theme delivery waits for site access. See the [4.15.1 release notes](releases/v4.15.1.md).
- `4.15.0` adds secure homepage defaults, starter content installation and checks for signed theme delivery. See the [4.15.0 release notes](releases/v4.15.0.md).

- `4.14.1` fixes YouTube player storage errors and includes the previously uncommitted video compatibility fix in signed upgrade packages. See the [4.14.1 release notes](releases/v4.14.1.md).

- `4.14.0` adds reporting evidence v1, public coverage facts and Owner-controlled sharing of operational totals. See the [4.14.0 release notes](releases/v4.14.0.md).

- `4.13.0` adds Owner-approved reporting connections, one-time credential exchange and staged renewal. See the [4.13.0 release notes](releases/v4.13.0.md).

- `4.12.0` adds automatic refresh, resumable health assessments, custom theme evidence and tracking for resolved findings. See the [4.12.0 release notes](releases/v4.12.0.md).

- `4.11.0` adds local health assessments, editor findings and a read-only reporting API for Press Studio. See the [4.11.0 release notes](releases/v4.11.0.md).
- `4.10.2` adds independent archive layouts, improves Contact validation and confirmation, and preserves supported UIF tabs and overlay controls in saved HTML. See the [4.10.2 release notes](releases/v4.10.2.md).

- `4.10.1` defaults new reCAPTCHA configurations to V3, improves the menu library, and exposes category filters in preserved archive layouts. See the [4.10.1 release notes](releases/v4.10.1.md).

- `4.10.0` adds shared page and post blocks, configurable post category views, advanced widgets, and appearance controls. See the [4.10.0 release notes](releases/v4.10.0.md).

- `4.9.0` adds public website search, moderated post comments, reusable HTML headers and footers, and admin usability improvements. See the [4.9.0 release notes](releases/v4.9.0.md).

- `4.8.0` adds per-page header and footer selections, a reusable library, and private page previews. See the [4.8.0 release notes](releases/v4.8.0.md).

- `4.7.0` adds signed theme staging, activation, and rollback in Press Admin. See the [4.7.0 release notes](releases/v4.7.0.md).

- `4.6.1` fixes Save Template for Public Header and Blog Layout on signed themes. See the [4.6.1 release notes](releases/v4.6.1.md).

- `4.6.0` adds signed theme deployment with preview and rollback and preserves supported UIF Typed Text and table attributes on save. See the [4.6.0 release notes](releases/v4.6.0.md).

- `4.5.0` improves Data Collections imports, publication review, exports, and public directory controls, and bundles Batoi UIF 4.1.0. See the [4.5.0 release notes](releases/v4.5.0.md).

- `4.4.1` makes post taxonomy choices explicit and shows the active stage and installed version during one-click upgrades. See the [4.4.1 release notes](releases/v4.4.1.md).

- `4.4.0` adds editable post taxonomy suggestions, collection field ordering, live upgrade progress, and the Newspaper theme starter. See the [4.4.0 release notes](releases/v4.4.0.md).

- `4.3.0` adds Press Admin configuration for site-specific Workspace social sharing. See the [4.3.0 release notes](releases/v4.3.0.md).

- `4.2.0` adds an optional Share to Social handoff from Press to Batoi Platform Workspace. See the [4.2.0 release notes](releases/v4.2.0.md).

- `4.1.0` adds Data Collections with CSV/XLSX workflows, selective publication, and reusable public layouts. See the [4.1.0 release notes](releases/v4.1.0.md).

- `4.0.0`: stable major upgrade published at the project owner’s request, with PHP 8.3 minimum, plugin/form infrastructure, versioned theme contracts and security fixes. Hosting and external-service acceptance checks remain open. See [release notes](releases/v4.0.0.md).

- `3.2.3`: reCAPTCHA CSP compatibility, safe contact failures, private diagnostics and signed-release verification tooling. See [release notes](releases/v3.2.3.md).

- `3.2.2`: Omit the enforcement-only HTTPS upgrade directive from generated report-only CSP headers; preserve HSTS and enforced policies. See [release notes](releases/v3.2.2.md).

- `3.2.1`: Explicit template-save method diagnostics and redirect/HTML response recovery. See [release notes](releases/v3.2.1.md).

- `3.2.0`: Recoverable template saves, streamed HTTP assets, page media controls and private hosting health. See [release notes](releases/v3.2.0.md).

- `3.1.0`: Recoverable page/post Trash, social metadata, UIF footer icons, theme cache/contrast corrections and updater compatibility fixes. Default theme 3.3.0; bundled UIF remains 3.0.0. See `radpress/docs/releases/v3.1.0.md`.
- `0.1.0`: Initial database-free CMS, installer, public rendering, and admin foundation.
- `0.2.0`: Bundled Batoi UIF and disabled-by-default Batoi AIF scaffolding.
- `0.3.0`: Business-ready admin console, theme management, favicon handling, audit-log operations, static export/cache/user guidance, and admin standardization. See `radpress/docs/releases/v0.3.0.md`.
- `0.4.0`: Operational hardening with governed user lifecycle controls, owner safeguards, disabled-account authentication blocking, and release verification updates. See `radpress/docs/releases/v0.4.0.md`.
- `0.5.0`: Searchable admin operations, media filtering, release artifact verification, and optional package-trust metadata groundwork. See `radpress/docs/releases/v0.5.0.md`.
- `0.6.0`: Verified static export packages with page, post, blog, sitemap, feed, and media guidance checks. See `radpress/docs/releases/v0.6.0.md`.
- `0.7.0`: Role-aware admin access enforcement, blocked-route audit entries, and permission-filtered navigation. See `radpress/docs/releases/v0.7.0.md`.
- `0.8.0`: Author-owned post governance with post-list filtering, edit/save protection, and blocked ownership audit events. See `radpress/docs/releases/v0.8.0.md`.
- `0.9.0`: Repeatable security baseline checks for installer lock, deny rules, upload allowlists, CSRF, rate limiting, roles, and author ownership. See `radpress/docs/releases/v0.9.0.md`.
- `1.0.0`: Stable database-free CMS baseline with documented compatibility commitments and verification evidence. See `radpress/docs/releases/v1.0.0.md` and `radpress/docs/stable-readiness.md`.
- `1.0.1`: Testing-team fixes for admin filters, Body HTML form controls, theme template saves, static export feedback, public menu rendering, and favicon display. See `radpress/docs/releases/v1.0.1.md`.
- `1.1.0`: Typed asset storage, legacy media compatibility, multimedia uploads, versioned frontend library packages, governed activation, public tag injection, and recursive static export. See `radpress/docs/releases/v1.1.0.md`.
- `1.2.0`: Site branding controls, versioned theme manifests, bundled theme assets, hardened theme packages, multi-layout preview, and active-theme static export parity. See `radpress/docs/releases/v1.2.0.md`.
- `1.2.1`: Complete theme integration coverage and correct empty-site page/post preview fixtures. See `radpress/docs/releases/v1.2.1.md`.
- `1.2.2`: Align Users filters with the shared admin filter grid and normalize filter control heights. See `radpress/docs/releases/v1.2.2.md`.
- `1.2.3`: Keep the Static Export action clickable while reporting server capability and permission failures after submission. See `radpress/docs/releases/v1.2.3.md`.
- `1.3.0`: Long-form editor focus mode, sticky tools, integrated Media guidance, and clarified HTML/Markdown behavior. See `radpress/docs/releases/v1.3.0.md`.
- `1.4.0`–`1.4.6`: Expanded Batoi Versatile layouts plus focused theme, branding, media, and template-editor reliability fixes. See the corresponding files under `radpress/docs/releases/`.
- `1.5.0`: Testing-team workflow fixes for safe embedded HTML, theme duplication, password recovery, update staging, scheduled publication dates, and homepage selection. See `radpress/docs/releases/v1.5.0.md`.
- `1.6.0`–`1.6.1`: Theme integration, static-export, theme-editor, and featured-image accessibility improvements. See the corresponding files under `radpress/docs/releases/`.
- `1.7.0`: Hierarchical content, improved authoring for LaTeX and code, protected special-page copy editing, responsive nested navigation, and desktop update ZIP support. See `radpress/docs/releases/v1.7.0.md`.
- `1.8.0`: Testing-team follow-up for resilient update checks, actionable ZIP diagnostics, configurable latest homepage posts, creatable Contact layouts, and corrected full-width mobile navigation. See `radpress/docs/releases/v1.8.0.md`.
- `2.0.0`: Governed JSON API/MCP automation, integrated Batoi AIF, professional multi-location navigation, editorial scheduling, MFA/session hardening, OAuth resource verification, and signed releases. See `radpress/docs/releases/v2.0.0.md`.
- `2.1.0`: Batoi UIF 3.0.0, governed theme compatibility inspection, and validated timezone selection. See `radpress/docs/releases/v2.1.0.md`.
- `2.1.1`: Reliable remote update checks when `allow_url_fopen` is disabled and clearer hosting transport diagnostics. See `radpress/docs/releases/v2.1.1.md`.

## Package Trust Metadata

Version 2.0 stable packages require Ed25519 trust metadata:

```json
{
  "trust": {
    "signature_required": true,
    "signature_algorithm": "Ed25519",
    "key_id": "batoi-press-release-2026-01",
    "signed_payload": "release-index",
    "signature": "base64-signature",
    "signature_url": "https://www.batoi.com/pub/press/latest.json.sig",
    "public_key_url": "https://www.batoi.com/pub/press/release-public-keys.json"
  }
}
```

The ZIP contains its own signed `release.json`, covering the version and ordered
installable-file checksums. `latest.json` is independently signed and retains
the ZIP SHA-256 checksum. Generate the offline key once with
`php tools/generate-release-signing-key.php`; it refuses to replace an existing
key and stores it below excluded `radpress/data/security/`. Build, manifest,
detached signature, public-key document, and artifact verification all fail
closed if the expected key or signature is unavailable. Rotate keys by adding
a new key ID while retaining old public keys for supported releases.

## Stable 1.0 Checklist

The `1.0.0` stable decision is recorded in `radpress/docs/stable-readiness.md`. Remaining unchecked items below should be treated as ongoing `1.x` quality tracking unless a future release explicitly reclassifies them as blockers.

### Product Scope

- [ ] Pages, posts, media, menus, settings, themes, users, updates, audit log, cache, static export, and AIF status have stable admin workflows.
- [ ] Theme management supports activation, preview, upload, constrained template editing, snapshots, restore, and documented header/footer customization.
- [ ] Website favicon upload is stable, and admin favicon remains the Batoi Press icon.
- [ ] Content editor configuration is documented, including Batoi UIF rich HTML and source HTML modes.
- [ ] Public routes, content format, theme contracts, and release package format are documented as stable.

### Security And Governance

- [ ] Installer lock, password hashing, CSRF, sessions, rate limiting, upload allowlists, and Apache deny rules are verified.
- [ ] Audit log covers authenticated admin views, writes, downloads, update actions, exports, cleanup, user creation, media uploads, theme actions, and failed/blocked outcomes.
- [ ] Audit log supports pagination, search, filters, CSV/JSONL export, and cleanup with a minimum 90-day retention window.
- [ ] Secrets, passwords, CSRF tokens, and provider credentials are excluded from audit details and public release artifacts.
- [ ] Role behavior is documented, and user lifecycle gaps are either implemented or explicitly deferred.

### Updates And Releases

- [ ] Release version, Git tag, release ZIP, and public `latest.json` manifest match.
- [ ] Update staging rejects unsafe ZIP paths and unsupported package structure.
- [ ] Update apply uses manifest-listed files, creates backups, enables maintenance mode, clears cache, runs health checks, and rolls back on failure.
- [ ] Release package includes full bundled UIF files and Batoi Press branding assets.
- [ ] Release package excludes sessions, cache, exports, logs, backups, versions, temporary files, and installer lock state.
- [ ] Manual and GitHub Actions release paths are both documented and tested.

### Compatibility

- [ ] PHP 8.1+ compatibility is verified.
- [ ] Apache rewrite and query-string fallback routes are verified.
- [ ] Standard cPanel/FTP deployment is verified with `public_html/` and private `radpress/` layout.
- [ ] Fresh install and update-from-previous-release paths are verified.
- [ ] Static export package output is verified for pages, posts, blog, sitemap, feed, and media guidance.

### Quality Gate

- [ ] All changed PHP files pass `php -l`.
- [ ] Smoke tests pass.
- [ ] Update runner tests pass.
- [ ] Release build and manifest generation pass.
- [ ] Admin console pages have a professional layout, consistent typography, icon-backed buttons, adequate guidance, and selected left-sidebar navigation.
- [ ] Browser review passes for dashboard, publish pages, site pages, governance pages, AIF, editor screens, theme preview, and mobile/responsive states.
- [ ] Documentation links are current and no duplicate/obsolete release instructions remain.

## 1.0 Release Decision

Do not tag `v1.0.0` until the checklist above is complete or consciously converted into documented `1.x` follow-up issues. The `1.0.0` release should mean the content format, theme contract, update package contract, and deployment model are stable for normal production use.

## Reliability/performance implementation verification (September 2026)

The implementation was initially completed without release or deployment; it is
now packaged as 3.2.0 following release authorization. The five phases cover recoverable
template saves and safe request correlation; streaming public asset responses;
structured page media controls; private hosting diagnostics; and accurate runtime
cache maintenance guidance. Existing security and signed-update policies remain.

Focused commands, in addition to the existing gates:

```sh
php radpress/tests/theme_page_templates.php
node radpress/tests/template_save_recovery.js
php radpress/tests/asset_responses.php
php radpress/tests/media_performance.php
php radpress/tests/machine_media.php
php radpress/tests/update_runner.php
php radpress/tests/performance_benchmark.php
```

All 50 functional PHP scripts passed across the full run and focused reruns.
The separate benchmark also completed. Changed PHP files passed syntax checks;
the JavaScript recovery regression and `node --check` passed. The existing
asset-read test was adapted to inspect emitted bytes rather than buffered
`Response::content()`. Upgrade tests verify existing hosting rules and site
configuration preservation. WebP generation ran locally; AVIF was unavailable
and its graceful skip path was exercised. This environment uses PHP 8.4; PHP 8.1
syntax compatibility is retained but a separate 8.1 runtime was not available.

Chrome review on a disposable loopback fixture verified the full-width editor,
sidebar, validation error with correlation ID, retained source and successful
retry, plus Hosting Health and page media controls. Native POST without JavaScript and source whitespace
preservation are covered by PHP tests. The JavaScript regression covers non-JSON
404, network failure, explicit download, retry, edits during a pending save and
missing TextEncoder fallback. Live HTTP checks verified 200/HEAD, 206, 304 and 416.
No EHS host or production hosting was modified or certified.

### Measurements and caching decision

`performance_benchmark.php` creates a disposable 64 MiB fixture, runs three fresh
processes per delivery mode to a `/dev/null` sink, and performs 20 renders per
route. September 28 local results (PHP 8.4.17, warm local filesystem, no network):

| Work | Median server time | Additional peak PHP memory |
| --- | ---: | ---: |
| Prior buffered file read/delivery | 13.14 ms | 64.02 MiB |
| Streamed file including strong validator | 122.14 ms | 0.30 MiB |
| Home render (6,494-byte HTML) | 3.19 ms | Not separately sampled |
| About render (5,176-byte HTML) | 3.40 ms | Not separately sampled |
| Blog render (5,662-byte HTML) | 2.95 ms | Not separately sampled |

Render p95 values were 7.51/5.41/5.88 ms respectively. The asset path substantially
reduces PHP memory, but validation adds a complete file read and hashing cost;
it is not a CPU/latency speedup over an unconditional buffered read to a local
sink. Initial SHA-256 large-file trials cost about 0.72 seconds; ordinary public
assets now use available xxh128 validators, while theme fingerprints retain
SHA-256. Large range/HEAD/304 workloads still incur hashing and should be measured
on target hosting. Transfer savings from 304/ranges are not included in this
server-only benchmark. Proxy buffering, disk contention, TLS, client bandwidth
and browser image decoding remain separate costs.

These small representative renders do not justify a public-page cache, so no
cache implementation or separate cache design is added. The EHS origin request
of approximately 0.23 seconds was a different environment and also cannot explain
all client-observed latency. Revisit caching only after target-host profiling
shows meaningful rendering cost. Any future design must explicitly handle
cookies, sessions, authentication, previews, CSRF tokens, personalized content,
query-string keys, publication/schedule/theme/config invalidation, bounded disk
storage and eviction before approval.
