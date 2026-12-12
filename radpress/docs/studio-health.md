# Press Studio health reporting

## Implementation plan

1. Run due work through authenticated Admin visits or a scheduled CLI command. Keep Studio reads independent of assessment work.
2. Resume bounded batches against a stable inventory, invalidate progress on changes and aggregate duplicate titles across batches.
3. Inspect verified theme copies locally and collect structural evidence from ordinary anonymous responses for other custom themes.
4. Publish the evaluated population and compare complete assessments. Count records that leave public scope separately from fixes.
5. Verify scheduling, large inventories, theme isolation, visibility changes and the Studio contract on local fixtures.

## Operator setup

1. Configure the canonical HTTPS **Base URL** in **Admin → Settings → URLs**. Include the installation subdirectory when present.
2. As an Owner or Admin, open **Dashboard** or **Hosting Health**. The visible tab checks for due work and continues pending batches automatically. Select **Refresh assessment** to start immediately or **Continue assessment** to advance manually. Inspect the home-page state, coverage, blockers and actions. The editors show findings for the saved public version. Their preview link opens that version.
3. As an Owner, open **Connections** and issue a token with the **Press Studio reporting** profile. Select an enabled Owner or Admin as principal, set an expiry, and reauthenticate. If the site has an explicit machine scope allowlist, add `health:read` before issuing the grant. The profile grants only `health:read`. Store the displayed secret by vault reference for the corresponding Studio environment.
4. Verify the endpoint and installation UUID with a successful HTTPS request. Connections shows when a current credential last received an authorized HTTP 200, even when an assessment is unavailable. The last-read timestamp is updated at most once per minute. The table provides expiry, rotation and revocation. Rotation clears the last-read status until the replacement succeeds.

Standalone sites can run assessments without creating credentials or connecting to Platform. An automatic check uses a CSRF-protected Admin POST. It skips a fresh report until six hours have passed, new rendering evidence arrives or content, configuration, publication status or theme inputs change. Closing the tab retains progress. With JavaScript disabled, use the manual button.

For unattended operation, schedule the following command every five minutes from the installation root as the installation's PHP user with the same PHP version and extensions as the web runtime. Each invocation advances at most one batch. Omit `--due` to force a batch. Concurrent refreshes use a nonblocking lock. An overlapping attempt can retry on the next scheduled run.

```sh
php radpress/application/cli/refresh-health-report.php --due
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
| `GET {base_url}/api/v2/health/coverage` | `health:read` | Site and current public entities, evaluation method and finding changes |

Send the personal access token in the `Authorization: Bearer` header. The origin's HTTPS status must reach PHP as the trusted server value `HTTPS=on` or `HTTPS=1`. With TLS termination, configure that server variable at the trusted origin. Requests with a Host header must match the configured HTTPS authority. The authorized `GET /api/v2` discovery still requires `site:read` and advertises the feature without granting the scope. Reporting-only credentials are restricted to the three read-only health routes.

Responses use `Cache-Control: private, no-store` and a server-generated `X-Request-Id` matching `request_id` in the body. HTTP 200 bodies include `data`. Errors include `error.code` and `error.message`. Do not add the bearer credential to URLs, Diagnostics, screenshots or exported reports.

### Summary fields

- The schema stays at `schema_version=1`. This enhancement uses `rule_version=2`. `installation_id` is a persistent UUIDv4. `base_url` retains the HTTPS mount. `press_version` and `theme_id` identify the local configuration. `capabilities` lists filters, the site-relative `findings_path` and `coverage_path`, `batch_limit`, `inventory_limit` and the pagination `max_limit`. `maintenance` represents Press maintenance state.
- `assessment_id` is a 32-character lowercase hexadecimal identifier. `observed_at` and `expires_at` are UTC. `state` is `complete`, `partial` or `unavailable`. `started_at` marks the first batch and `refresh_after` is the next due time. Each committed batch gets a fresh ID. While `in_progress=true`, the summary is partial and the next batch is immediately due. A partial assessment waiting for evidence can have `in_progress=false`. The `reason` field is a stable machine value or null. Without a current assessment, the section values and assessment ID are null and the summary explains why.
- `homepage` provides `target_exists`, `resolves_public`, `in_sitemap`, the home state, a permitted Admin path and local render facts. Home states include `public`, `missing`, `unpublished`, `scheduled`, `expired`, `maintenance`, `render_failure` and `unknown`. The sitemap fact comes from local sitemap generation. Render evidence is in `homepage.render`; an unavailable render includes a reason.
- `content` provides combined and per-type eligible, evaluated, affected, saved-field and local-render counts. Eligibility follows page/post publication windows and routed public destinations. During maintenance no page/post is eligible for anonymous delivery. Collection, product, archive, and search routes are outside coverage. Counts include due scheduled records.
- `coverage` is evaluated divided by eligible. `affected_fraction` is the number of distinct evaluated records with a warning or error divided by evaluated. Saved-field checks count toward evaluated coverage. Local render coverage is separately visible and may be lower. Use the section state and separate counts in Studio displays. Missing denominators produce null. The `structure` object summarizes only evaluated rendering. Presence metrics count records. Image-alt and JSON-LD metric totals count occurrences. The JSON-LD type map counts records per recognized type string.
- `runtime` exposes named capability results, logical writable areas and blocker count. `security` exposes configured CSP mode, HSTS, referrer and MIME policy. Studio can compare these facts with effective public response headers it observes independently.
- `storage.media` covers legacy `content/media` and the managed image, multimedia and document upload areas. `storage.cache` and `cache` report the managed runtime cache. Storage includes byte size, regular-file count, scope, observation time and state. Measurements exclude links and count a hard-linked file once, in the first applicable area. Missing, unreadable or overlapping measurements are unavailable or partial. These values are directory measurements. Account quota belongs to Studio's hosting integration.

### Findings pagination

Pass `assessment_id` from the summary. `limit` defaults to 50 and accepts 1–100. Optional filters are `type` (`site`, `page`, `post`), `severity` (`error`, `warning`, `info`) and `code` (from `capabilities.codes`). An omitted or empty filter selects all values. Unknown filters are rejected. Findings are sorted by severity and stable key.

Use the returned `next_cursor` verbatim with the same assessment and filters. `total` is the filtered item count. `end=true` and `next_cursor=null` indicate the last page. The signed cursor is scoped to the snapshot and filters. A new assessment replaces the prior snapshot. If a page returns 410, discard the interrupted result and restart at the summary.

Each finding has `key`, `code`, `severity`, `source`, `entity_type`, nullable `entity_id` and `public_path`, `observed`, `expected`, `action` and `admin_path`. Public and Admin paths include the mount. The endpoint does not emit an edit path or identity for a nonpublic record. The key is independent of assessment time and derives from stable record ID, source and code. Legacy records without a safe ID use a slug-derived fallback until the content receives a persistent ID. Changing that legacy slug changes its finding keys.

### Coverage and comparison

Use `GET {base_url}/api/v2/health/coverage?assessment_id=…&limit=100`. Pagination follows the findings contract with the optional `type` filter only. A cursor cannot move between endpoints. The first unfiltered row is the site with a null ID. Subsequent rows cover public pages and posts, including those with no findings. Each row has `entity_type`, `entity_id`, `evaluation` and `changes`. Evaluation is `site`, `pending`, `saved_only`, `verified_theme` or `public_response`. An incomplete inventory or duplicate identity cannot establish complete membership.

Press retains one private baseline of finding keys from the last complete assessment outside maintenance. Comparisons require the same installation UUID, canonical Base URL and rule version. Partial and maintenance assessments never advance this baseline. With no current assessment, `comparison` is null. If comparison is unavailable, `comparison.state` is `unavailable`, the reason is `incomplete_assessment`, `maintenance` or `no_comparable_assessment`, and each row has `changes=null`.

When `comparison.state=complete`, the summary includes `baseline_assessment_id` and four counts. Rows provide arrays of keys for the first three.

- `new` means a key appears only in the current set.
- `persistent` means a key is present in both sets.
- `resolved` means a previous key is absent and its entity was assessed again in the public population.
- `out_of_scope` counts findings whose entities left the public population. Only a total is exposed. No former ID, path or key is returned.

Studio should fetch both complete, unfiltered lists for the same ID and discard interrupted results on 410. If Studio missed intermediate assessments, compare its own previous completed keys against current findings and coverage, within the same verified installation, environment and rule version. Use the Press delta directly only if its baseline matches the intended previous assessment. Skip resolution when coverage is partial, unavailable, in maintenance or interrupted. Clients reading 4.11.0 can detect missing coverage support by the absence of `coverage_path`.

### Errors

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

[Sanitized HTTP fixtures](examples/studio-health.json) include complete and partial summaries, findings, coverage, stale and expired states and authorization errors. The fixture wrapper records the HTTP status, selected headers and body for each case.

## Findings and limits

| Source | Rules |
| --- | --- |
| Saved content | `missing_seo_description` checks the saved field. A theme may still generate an effective description. |
| Local rendering | `title_missing`, `title_multiple` and `title_duplicate` inspect rendered titles. Duplicate text uses case and whitespace normalization across assessed renders. `description_missing`, `canonical_missing` and `canonical_conflict` inspect rendered metadata and expected canonical paths. |
| Local rendering | `h1_missing`, `h1_multiple`, `h2_missing` and `main_missing` inspect rendered structure. `missing_image_alt` counts absent attributes. An empty attribute is accepted. |
| Local rendering | `json_ld_missing` is informational. `json_ld_invalid` counts scripts that fail parsing as JSON objects or arrays. Type detection includes nested values and Schema.org URLs. |
| Installation | `homepage_unavailable`, `homepage_render_failed`, `runtime_blocker` and `csp_not_enforced` direct operators to the relevant screen. CSP is a configuration observation. |

The inventory covers up to 2,500 directory entries across pages, posts and products, including private records. The metadata budget is 16 MiB total and 64 KiB per record. Exceeding an inventory limit yields an unknown denominator. Each batch evaluates up to 200 new records with an eight-second target checked between renders. Progress is private and duplicate titles are evaluated across batches. Selected bodies are limited to 256 KiB, shared post and product bodies to 4 MiB and inspected output to 512 KiB per document. Each storage walk stops after 5,000 entries or 16 levels. The private snapshot limit is 16 MiB.

### Custom themes

A verified bundled theme or rebranded copy with matching reviewed PHP runs through the local public router without HTTP loopbacks, plugins, image warming or form submission. The assessment checks the active theme revision, plugin registry, menus, widgets and page regions. Revision checks are bounded to 2,000 theme and menu entries and 4 MiB of relevant files. A missing revision, unsupported block or unavailable parser can leave evidence incomplete.

When local rendering cannot safely run custom PHP, Press schedules the eligible routes for observation. Only normal cookie-free, anonymous HTTPS GETs with the exact canonical host and path, no query, and successful public HTML can supply evidence. For a low-traffic site, visit the public pages in a signed-out, cookie-free browser after the first assessment and refresh again. A CDN cache hit that never reaches Press supplies no evidence. Missing evidence leaves the report partial with `awaiting_public_response`.

Private storage holds only structural checks, normalized title digests, path digests and timing and revision data. It captures no HTML, viewer identifiers, request headers or form data. At most one sample per route per hour is needed. Samples expire after 12 hours and observation plans expire after 24 hours. `content.public_response_evaluated` counts these renders within `local_render_evaluated`. `public_response_targets` is the number of requested observations. `homepage.render.method` and coverage rows distinguish observed responses from verified local renders. Both use the existing `local_render` finding source for stable keys.

The latest snapshot expires within 24 hours and earlier at a known publication boundary or sample expiry. Reads validate the inventory and configuration without rendering or starting work. A changed fingerprint invalidates the summary, list cursors and work together. Failed refreshes preserve the last valid snapshot. The rule set makes no search, indexing or citation predictions.

## Studio integration and release

- Use a server-side credential and verify the returned installation UUID and canonical Base URL against the configured workspace, Press site UID and environment on every fetch. A mismatch fails the integration. Bind paths to the verified origin and expose edit links only to authorized operators.
- Preserve Studio's external checks, cPanel quota and uptime behavior if reporting fails. Keep the home-page probe and site-wide figures distinct. Compare stable keys across completed, comparable assessments of the same installation, environment and rule version. Treat unpublished records as out of scope.
- The first release was **4.11.0**. Recommended next release is **4.12.0** with schema **1** and rules **2**. Package the runtime, Admin changes, CLI, contract and examples using the regular Ed25519-signed Press release workflow. Keep the UUID, runtime snapshots, baselines, observations and token state out of distribution artifacts. No SQL migration is required. PHP 8.3+ and private writable data storage follow the existing installation requirements. DOM is required for locally rendered evidence.
- Validate the signed ZIP and index and confirm an in-place upgrade on a local copy retains the domain, theme, content, UUID and existing credential scopes. When updating bundled layouts in a future version, review the affected rendering paths and update the reviewed checksums in `HealthTheme.php` as part of the same release.

## Changes since 4.11.0

- Admin refresh, progress, coverage and connection state in `radpress/admin/{Dashboard,Health,Connection}Controller.php`, `public_html/assets/js/app.js` and `public_html/assets/css/style.css`.
- Reporting and scheduling in `radpress/application/Health{Assessment,Inventory,Reports,Theme,Samples,Comparison}.php` and `radpress/application/cli/refresh-health-report.php`.
- Coverage, rendering and batch reads in `radpress/api/ApiController.php`, `radpress/core/Router.php` and `radpress/core/content/PostRepository.php`.
- Contract and regression coverage in this document, `examples/studio-health.json`, `radpress/tests/studio_health.php` and `radpress/tests/studio_health_refresh.php`.

## Original 4.11.0 files

| Area | Files |
| --- | --- |
| Assessment and UI | `radpress/admin/HealthController.php`, `HealthEditor.php`, `ConnectionController.php`, `PageController.php`, `PostController.php` |
| Reporting runtime | `radpress/application/HealthAssessment.php`, `HealthIdentity.php`, `HealthInventory.php`, `HealthReports.php`, `HealthRules.php`, `HealthStorage.php`, `HealthTheme.php`, `SiteReadService.php`, `cli/refresh-health-report.php` |
| Machine transport and authorization | `radpress/api/ApiController.php`, `OAuthMetadataController.php`, `radpress/mcp/McpController.php`, `radpress/security/AccessTokenRepository.php`, `MachineAccessPolicy.php`, `MachineAuthenticator.php`, `SecurityHeaders.php` |
| Routing, storage and upgrades | `radpress/core/App.php`, `Cache.php`, `Router.php`, `content/PageRepository.php`, `content/PostRepository.php`, `radpress/updates/BackupManager.php`, `RollbackManager.php`, `UpdateHealthCheck.php` |
| Contract and acceptance | `radpress/docs/README.md`, `machine-interfaces.md`, `studio-health.md`, `examples/studio-health.json`, `radpress/tests/studio_health.php` |

## Verification for the enhancements

The refresh regression exercises 801 public records, content changes mid-scan, due checks, a rebranded copy, custom response collection, sample expiry, maintenance and withdrawn records. The HTTP regression checks the reporting grant on coverage and invalidation on visibility changes. Browser review uses a separate local fixture.

## Original 4.11.0 verification

- PHP lint and the smoke, hosting health, role-access, machine-access, machine-interface, connection management, public delivery and release signature suites passed.
- The Studio reporting regression covers explicit render evidence, 109 eligible records with complete coverage, a scan above the evaluation cap, cursor isolation, rename stability, new privacy changes, stale snapshots, scoped access, HTTPS enforcement at the application boundary, principal changes, expiry, revocation, rate limiting, redaction and clone identity reset.
- Chrome verification on a local fixture covered the Health overview, issue filters, refresh, saved-page preview links and the Connections preset at desktop and 390 px mobile width.
- A 4.11.0 package and index signed with a disposable QA key passed signature and checksum verification. A local 4.10.2 upgrade preserved the mounted Base URL, custom theme, published content, installation UUID and existing token storage.
