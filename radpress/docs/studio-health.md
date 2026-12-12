# Press Studio health reporting

## Implementation plan

1. Reuse the existing Press connection and authorization policy with a dedicated read scope and an installation UUID.
2. Build a bounded local assessment and expose a private snapshot through Hosting Health, the editors, and two read endpoints.
3. Verify visibility and pagination, review the Admin screens on mobile and desktop, and provide Studio with the contract and synthetic fixtures.

## Operator setup

1. Configure the canonical HTTPS **Base URL** in **Admin → Settings → URLs**. Include the installation subdirectory when present.
2. As an Owner or Admin, open **Hosting Health** and select **Refresh assessment**. Inspect the home-page state, coverage, blockers and actions. The editors show findings for the saved public version. Their preview link opens that version.
3. As an Owner, open **Connections** and issue a token with the **Press Studio reporting** profile. Select an enabled Owner or Admin as principal, set an expiry, and reauthenticate. If the site has an explicit machine scope allowlist, add `health:read` before issuing the grant. The profile grants only `health:read`. Store the displayed secret by vault reference for the corresponding Studio environment.
4. Verify the endpoint and installation UUID with a successful HTTPS request. Connections shows when a current credential last received an authorized HTTP 200, even when an assessment is unavailable. The last-read timestamp is updated at most once per minute. The table provides expiry, rotation and revocation. Rotation clears the last-read status until the replacement succeeds.

Standalone sites can run assessments without creating credentials or connecting to Platform. For scheduled refresh, run as the installation's PHP user with the same PHP version and extensions as the web runtime.

```sh
php radpress/application/cli/refresh-health-report.php
```

For a cloned installation, first set its canonical Base URL, then regenerate the installation identity **on the copy**. Inherited reporting credentials stop authorizing immediately. Revoke them in Connections, refresh, and issue a distinct token for the new Studio environment. Rotating a copied token does not rebind its installation identity.

```sh
php radpress/application/cli/refresh-health-report.php --clone-reset
php radpress/application/cli/refresh-health-report.php
```

Standard update backups retain the installation UUID. A rollback preserves the UUID of an initialized destination, including a clone with a new UUID. For a full restore on the same environment, retain the identity file from the installation backup. Reporting snapshots are disposable, so refresh after a restore. Back up other private application state separately as required by the installation's recovery plan.

## HTTP contract

| Request | Scope | Response |
| --- | --- | --- |
| `GET {base_url}/api/v2/health` | `health:read` | Identity, capabilities and current assessment summary |
| `GET {base_url}/api/v2/health/findings` | `health:read` | Filtered page of findings from the requested assessment |

Send the personal access token in the `Authorization: Bearer` header. The origin's HTTPS status must reach PHP as the trusted server value `HTTPS=on` or `HTTPS=1`. With TLS termination, configure that server variable at the trusted origin. Requests with a Host header must match the configured HTTPS authority. The authorized `GET /api/v2` discovery still requires `site:read` and advertises the feature without granting the scope. Reporting-only credentials are restricted to the two health routes.

Responses use `Cache-Control: private, no-store` and a server-generated `X-Request-Id` matching `request_id` in the body. HTTP 200 bodies include `data`. Errors include `error.code` and `error.message`. Do not add the bearer credential to URLs, Diagnostics, screenshots or exported reports.

### Summary fields

- `schema_version` and `rule_version` start at 1. `installation_id` is a persistent UUIDv4. `base_url` retains the HTTPS mount. `press_version` and `theme_id` identify the local configuration. `capabilities` lists filters and the site-relative findings endpoint. `maintenance` represents Press maintenance state.
- `assessment_id` is a 32-character lowercase hexadecimal identifier. `observed_at` and `expires_at` are UTC. `state` is `complete`, `partial` or `unavailable`. The `reason` field is a stable machine value or null. Without a current assessment, the section values and assessment ID are null and the summary explains why.
- `homepage` provides `target_exists`, `resolves_public`, `in_sitemap`, the home state, a permitted Admin path and local render facts. Home states include `public`, `missing`, `unpublished`, `scheduled`, `expired`, `maintenance`, `render_failure` and `unknown`. The sitemap fact comes from local sitemap generation. Render evidence is in `homepage.render`; an unavailable render includes a reason.
- `content` provides combined and per-type eligible, evaluated, affected, saved-field and local-render counts. Eligibility follows page/post publication windows and routed public destinations. During maintenance no page/post is eligible for anonymous delivery. Collection, product, archive, and search routes are outside coverage. Counts include due scheduled records.
- `coverage` is evaluated divided by eligible. `affected_fraction` is the number of distinct evaluated records with a warning or error divided by evaluated. Saved-field checks count toward evaluated coverage. Local render coverage is separately visible and may be lower. Use the section state and separate counts in Studio displays. Missing denominators produce null. The `structure` object summarizes only evaluated rendering. Presence metrics count records. Image-alt and JSON-LD metric totals count occurrences. The JSON-LD type map counts records per recognized type string.
- `runtime` exposes named capability results, logical writable areas and blocker count. `security` exposes configured CSP mode, HSTS, referrer and MIME policy. Studio can compare these facts with effective public response headers it observes independently.
- `storage.media` covers legacy `content/media` and the managed image, multimedia and document upload areas. `storage.cache` and `cache` report the managed runtime cache. Storage includes byte size, regular-file count, scope, observation time and state. Measurements exclude links and count a hard-linked file once, in the first applicable area. Missing, unreadable or overlapping measurements are unavailable or partial. These values are directory measurements. Account quota belongs to Studio's hosting integration.

### Findings pagination

Pass `assessment_id` from the summary. `limit` defaults to 50 and accepts 1–100. Optional filters are `type` (`site`, `page`, `post`), `severity` (`error`, `warning`, `info`) and `code` (from `capabilities.codes`). An omitted or empty filter selects all values. Unknown filters are rejected. Findings are sorted by severity and stable key.

Use the returned `next_cursor` verbatim with the same assessment and filters. `total` is the filtered item count. `end=true` and `next_cursor=null` indicate the last page. The signed cursor is scoped to the snapshot and filters. A new assessment replaces the prior snapshot. If a page returns 410, discard the interrupted result and restart at the summary.

Each finding has `key`, `code`, `severity`, `source`, `entity_type`, nullable `entity_id` and `public_path`, `observed`, `expected`, `action` and `admin_path`. Public and Admin paths include the mount. The endpoint does not emit an edit path or identity for a nonpublic record. The key is independent of assessment time and derives from stable record ID, source and code. Legacy records without a safe ID use a slug-derived fallback until the content receives a persistent ID. Changing that legacy slug changes its finding keys.

| HTTP | Codes and handling |
| --- | --- |
| 400 | `https_required`, `invalid_query`, `invalid_filter`, `invalid_cursor` |
| 401 | `unauthorized` for missing/invalid credentials, including revoked, expired or currently ineligible principal |
| 403 | `insufficient_scope` for otherwise valid credentials lacking the required grant |
| 405 | `method_not_allowed` with `Allow: GET` |
| 409 | `assessment_unavailable` when no usable snapshot can be read |
| 410 | `assessment_expired` when replaced, stale or invalidated by content or settings changes |
| 421 | `installation_host_mismatch` when the HTTPS authority differs from the configured installation |
| 429 | `rate_limited` with `Retry-After` |
| 503 | `reporting_unavailable` when the configured HTTPS Base URL is missing or unusable |

[Sanitized HTTP fixtures](examples/studio-health.json) include complete and partial summaries, findings, stale and expired states and authorization errors. The fixture wrapper records the HTTP status, selected headers and body for each case.

## Findings and limits

| Source | Rules |
| --- | --- |
| Saved content | `missing_seo_description` checks the saved field. A theme may still generate an effective description. |
| Local rendering | `title_missing`, `title_multiple` and `title_duplicate` inspect rendered titles. Duplicate text uses case and whitespace normalization across assessed renders. `description_missing`, `canonical_missing` and `canonical_conflict` inspect rendered metadata and expected canonical paths. |
| Local rendering | `h1_missing`, `h1_multiple`, `h2_missing` and `main_missing` inspect rendered structure. `missing_image_alt` counts absent attributes. An empty attribute is accepted. |
| Local rendering | `json_ld_missing` is informational. `json_ld_invalid` counts scripts that fail parsing as JSON objects or arrays. Type detection includes nested values and Schema.org URLs. |
| Installation | `homepage_unavailable`, `homepage_render_failed`, `runtime_blocker` and `csp_not_enforced` direct operators to the relevant screen. CSP is a configuration observation. |

The first release budgets 750 directory entries across the inventory, 8 MiB total metadata, 64 KiB metadata and 256 KiB selected body per record, 200 evaluated records and an eight-second evaluation target checked between renders. Inventory beyond the bound yields an unknown denominator. A 512 KiB markup limit applies per document and the snapshot is bounded to 4 MiB. A post/product render input guard caps those shared bodies at 4 MiB. Each storage walk stops after 5,000 entries or 16 levels. Partial scans retain exact eligible totals only when the inventory completes.

Local rendering runs the shipped, verified default PHP theme through the public router without HTTP loopbacks, plugin execution, image warming or form submission. Installed or edited PHP themes, enabled extensions and unsupported dynamic blocks can make local rendering unavailable. The saved-field checks still run. Studio's external observation remains useful for these sites. The rule set describes observed markup and makes no search, indexing or citation predictions.

The latest snapshot lives in private application storage. It expires after at most 24 hours and earlier at a known publication boundary. Reads check a bounded inventory fingerprint and current configuration before serving data, without rendering or rebuilding a report. Content changes invalidate old summaries and findings together. Failed refresh attempts preserve any prior valid snapshot.

## Studio integration and release

- Use a server-side credential and verify the returned installation UUID and canonical Base URL against the configured workspace, Press site UID and environment on every fetch. A mismatch fails the integration. Bind paths to the verified origin and expose edit links only to authorized operators.
- Preserve Studio's external checks, cPanel quota and uptime behavior if reporting fails. Keep the home-page probe and site-wide figures distinct. Compare stable keys across completed, comparable assessments of the same installation, environment and rule version. Treat unpublished records as out of scope.
- Recommended product release version is **4.11.0**, with report schema and rule version **1**. Package the runtime, Admin changes, CLI, contract and examples using the regular Ed25519-signed Press release workflow. Keep the UUID, runtime snapshot and token state out of distribution artifacts. No SQL migration is required. PHP 8.3+ and private writable data storage follow the existing installation requirements. DOM is required for locally rendered evidence.
- Validate the signed ZIP and index and confirm an in-place upgrade on a local copy retains the domain, theme, content, UUID and existing credential scopes. When updating bundled layouts in a future version, review the affected rendering paths and update the reviewed checksums in `HealthTheme.php` as part of the same release.

## Changed files

| Area | Files |
| --- | --- |
| Assessment and UI | `radpress/admin/HealthController.php`, `HealthEditor.php`, `ConnectionController.php`, `PageController.php`, `PostController.php` |
| Reporting runtime | `radpress/application/HealthAssessment.php`, `HealthIdentity.php`, `HealthInventory.php`, `HealthReports.php`, `HealthRules.php`, `HealthStorage.php`, `HealthTheme.php`, `SiteReadService.php`, `cli/refresh-health-report.php` |
| Machine transport and authorization | `radpress/api/ApiController.php`, `OAuthMetadataController.php`, `radpress/mcp/McpController.php`, `radpress/security/AccessTokenRepository.php`, `MachineAccessPolicy.php`, `MachineAuthenticator.php`, `SecurityHeaders.php` |
| Routing, storage and upgrades | `radpress/core/App.php`, `Cache.php`, `Router.php`, `content/PageRepository.php`, `content/PostRepository.php`, `radpress/updates/BackupManager.php`, `RollbackManager.php`, `UpdateHealthCheck.php` |
| Contract and acceptance | `radpress/docs/README.md`, `machine-interfaces.md`, `studio-health.md`, `examples/studio-health.json`, `radpress/tests/studio_health.php` |

## Verification

- PHP lint and the smoke, hosting health, role-access, machine-access, machine-interface, connection management, public delivery and release signature suites passed.
- The Studio reporting regression covers explicit render evidence, 109 eligible records with complete coverage, a scan above the evaluation cap, cursor isolation, rename stability, new privacy changes, stale snapshots, scoped access, HTTPS enforcement at the application boundary, principal changes, expiry, revocation, rate limiting, redaction and clone identity reset.
- Chrome verification on a local fixture covered the Health overview, issue filters, refresh, saved-page preview links and the Connections preset at desktop and 390 px mobile width.
- A 4.11.0 package and index signed with a disposable QA key passed signature and checksum verification. A local 4.10.2 upgrade preserved the mounted Base URL, custom theme, published content, installation UUID and existing token storage.
