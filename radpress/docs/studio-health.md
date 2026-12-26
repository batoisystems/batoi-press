# Press Studio health reporting

## Implementation plan

1. Run due work through authenticated Admin visits or a scheduled CLI command. Keep Studio reads independent of assessment work.
2. Resume bounded batches against a stable inventory, invalidate progress on changes and aggregate duplicate titles across batches.
3. Inspect verified theme copies locally and collect structural evidence from ordinary anonymous responses for other custom themes.
4. Publish the evaluated population and compare complete assessments. Count records that leave public scope separately from fixes.
5. Verify scheduling, large inventories, theme isolation, visibility changes and the Studio contract on local fixtures.

## Professional reporting evidence v1

Press 4.14.0 advertises integer `data.capabilities.reporting_version=1` on the **normal** summary. Schema 1 stays compatible. Rules 3 invalidate earlier work, samples and comparisons. Keep pairing v1 unchanged, including the exact pending identity response. An existing confirmed grant keeps its scope, expiry and identity. Read an existing connection directly. Standalone installations need no connection.

### Request and collection

Use a server-side HTTPS client. Substitute the configured origin **and mount** once in the first request. Use the advertised site-relative list paths against that same verified origin. No redirects, cookies or query credentials. Example requests use placeholders only.

```http
GET /{mount}/api/v2/health HTTP/1.1
Host: {verified-host}
Authorization: Bearer {private-reporting-credential}
Accept: application/json

GET /{mount}/api/v2/health/coverage?assessment_id={assessment-id}&limit=100 HTTP/1.1
Host: {verified-host}
Authorization: Bearer {private-reporting-credential}

GET /{mount}/api/v2/health/findings?assessment_id={assessment-id}&limit=100 HTTP/1.1
Host: {verified-host}
Authorization: Bearer {private-reporting-credential}
```

For root installations omit `/{mount}`. Confirm the identity and assessment again after pagination. Keep the documented cursor, filter, expiry, rate-limit and no-store rules below. Never assume that the same assessment ID implies unchanged consent. Re-read the summary even when skipping unchanged lists. Drop optional values on withdrawal and before presenting newly generated reports. Never backfill withheld days. Existing copies already delivered to Studio are outside Press control.

[Sanitised wire examples](examples/studio-health.json) contain matching `complete_{summary,coverage,findings}` and `partial_{summary,coverage,findings}`. `stale_summary` is unavailable and has no lists. `opted_in_sections` gives replacement reporting sections for an authorised reader. These use fixed UTC timestamps. Use a fixture clock or rebase observation and expiry when exercising a real-time reader.

### Reading data.reporting

Each section has a string `state` (complete, partial, unavailable or inapplicable), nullable string `reason`, nullable string `source` and nullable UTC `observed_at` (YYYY-MM-DDTHH:mm:ssZ). Counts are nonnegative integers. Null or absent facts are unknown or inapplicable. Zero is a measured count within the stated coverage only. Unavailable sections may consist solely of the four common keys. The base assessment can be complete while operational history is partial or off. Missing or unknown versions must leave the existing summary usable.

The first three sections use `eligible` (public records, nullable) and `evaluated` (verified renders plus anonymous samples). Use `content` for saved-field coverage, unique affected records, structure, type counts and source breakdown. Retain the base `security`, `runtime`, `press_version`, `maintenance`, `storage` and `cache` fields separately. A configured policy cannot demonstrate effective response headers, uptime, malware absence or compliance.

| Section and source | Additional fields and interpretation |
| --- | --- |
| seo · render_and_local_sitemap | `sitemap_evaluated` counts checked records. `in_sitemap` counts exact local sitemap matches among those checked. `noindex` counts noindex and contradictory directives among evaluated renders. Use separate denominators. |
| aeo · render | `supported_records` counts records with at least one supported typed node. `incomplete_records` counts those with any incomplete supported node, null if none apply. `qa_records` counts renders with at least one structured pair or question disclosure. `posts_evaluated` counts rendered posts. `with_author`, `with_published`, `with_modified` count posts with each signal, null for zero posts. |
| analytics · configuration_and_render | `configured` is a boolean for a valid local GA4 setting. A blank setting is disabled. A nonempty invalid setting yields false with invalid_configuration. `tag_records` counts renders with the recognised loader, null with no renders. `delivery` is always null. A custom theme can output a tag independently. No ID comparison, browser execution, event, consent, user or traffic measurement. |
| security · retained_audit | Daily counts of `failed_signins` (credential or MFA code failures), `lockouts` (rate-limited attempts, never distinct accounts), `updates_completed` and `updates_failed` (recorded Admin apply outcomes). Only retained events are measurable. Always partial or unavailable. |
| forms · form_counters_and_queue | UTC `recording_since`, daily `accepted`, `sent`, `failed`. Nullable `queue` contains current unexpired `pending` (including processing) and `failed` jobs at observation. |
| backups · update_archive | `scope=installation_update`, nullable `archives_seen`, nullable UTC `latest_success_at` from a checked creation manifest, `archive_check=unverified\|structure_and_manifest`. Both `provider_backup` and `restore_test` are null. Always partial or unavailable. |

Security and forms use UTC `window_start` inclusive and `window_end` exclusive (today at midnight), requesting 31 completed days. `covered_from` is the first included midnight. `daily` is an ascending list of objects with a YYYY-MM-DD `date` and the section counts. Both are null when no full day is available. Sum only covered buckets intersecting complete requested UTC dates. Do not interpolate or sum overlapping snapshots. Exclude today's activity. A retained zero means no matching events in retained evidence. Log rotation, missing writes and earlier history cannot be reconstructed.

### Coverage and assessment rules

Join rows by installation, environment, assessment, `entity_type` and `entity_id`. Use `public_path` only to match an eligible public record to external data. The path is site-relative with the mount, no query or fragment. Site rows retain the original shape. Pending rows have a path and null `seo`, `aeo` and `observed_at`. Saved-only rows carry `seo.saved_description` (boolean) and `seo.in_sitemap` (nullable boolean). Their AEO and rendered time are null. A render adds UTC `observed_at`, boolean `tag_output` and the facts below. Use `evaluation` to identify verified_theme or public_response. Homepage render facts expose the corresponding structure, without internal comparison digests.

- **SEO** adds integer `title_count`, `canonical_count`, `images_missing_alt` and booleans `title_present`, `description_present`, `canonical_matches`, `nofollow`. A single canonical must match the absolute expected URL. `robots` is unspecified, index, noindex or conflict. Inspect global robots meta and available application X-Robots-Tag directives. All implies index, none implies noindex and nofollow. Agent-specific or upstream policies and external indexing are outside this check. For noindex or conflict suppress missing saved/effective description, missing canonical, absent JSON-LD and duplicate groups. Preserve structural and conflict checks. Compare a single nonblank effective description after case and whitespace normalization across assessed eligible renders. Only the count is exported.
- **AEO** adds integers `h1_count`, `json_ld_blocks`, `json_ld_invalid`, `qa_pairs`, `qa_details` and booleans `h2_present`, `main_present`, `author`, `published`, `modified`. A pair is a named Question with a typed accepted Answer containing text. A disclosure is a details element with a summary ending in ? and nonempty remaining text. These signals may overlap. Author and date signals come from article fields, author/article metadata or corresponding time markup. Dates require a calendar-valid ISO date with optional time. No names, answers or date values leave Press.
- **Structured data** reads JSON-LD objects and arrays to depth 32, including nested graphs and Schema.org type URLs. `schema_state` precedence is missing (no blocks), malformed (any invalid block), unsupported (no supported type), incomplete (any failed field group), complete. `checks` is a list of {type:string, evaluated:int, incomplete:int, fields:string[]} counting nodes per supported type and listing the union of missing or invalid field names. Valid blocks remain useful alongside malformed blocks. Per-type counts can overlap. Empty checks mean no applicable supported nodes.
- Article, NewsArticle and BlogPosting require headline, named author and datePublished. Validate dateModified if provided. Organization requires name and an HTTP(S) URL. FAQPage needs mainEntity and named Question/accepted Answer pairs (field codes question and answer). BreadcrumbList needs at least two itemListElement entries, typed ListItems in sequential integer position order, names and item references before the final entry. This is a field check, without linked-data resolution or full schema validation. FAQ is optional. There is no inferred citation, rank, eligibility or AI score.

The following codes are warnings. Continue using the supplied action and permission-checked Admin paths. `local_render` findings on content may include `evaluation` for provenance. This does not alter the stable key.

| Code | Source | Observed → expected |
| --- | --- | --- |
| description_duplicate | local_render | records in normalized group → 1 |
| robots_conflict | local_render | conflict → consistent |
| schema_fields | local_render | incomplete type evaluations → 0 |
| sitemap_missing | routing | false → true for indexable self-canonical URL |
| sitemap_noindex | routing | true → false for excluded URL in sitemap |
| sitemap_canonical | routing | mismatch → canonical_url when a listed URL declares conflicting canonical markup |

### Access, provenance and limits

Operational sharing starts **off** for every existing, new, renewed or replacement managed grant. In **Connections → Operational reporting** the local Owner reviews scope and history, then reauthenticates with password and any required second factor. CSRF, active binding and policy checks apply. Withdrawal masks cached data immediately on subsequent reads. Manual credentials always see sharing_disabled for these three sections. Local Owners can inspect available totals in **Hosting Health → Sources and limitations** without sharing. No new scope, route, SQL, scheduler or external request is needed.

- Limits for inventory, renders, samples, snapshots and paging remain below. The local sitemap response is capped at 4 MiB. The tag check recognises only the standard HTTPS Google tag loader with a valid GA4 query format. Do not infer missing tracking from an unobserved loader.
- Security scans at most the last 1 MiB of the audit file during refresh. Skip incomplete records and discard earlier coverage at malformed boundaries. Never export raw events. Update evidence uses update.applied and update.apply_failed. The latest matching local archive by modification time is considered within 512 directory entries and 64 MiB per archive. Check ZIP consistency, a second entry and the update manifest up to 16 KiB. No extraction, payload integrity guarantee, provider lookup or restore occurs.
- Private form counters in `radpress/data/integrations/studio-health/form-counts.json` start on first refresh or recorded event and retain today and the preceding 31 UTC dates. Count a committed stored or queued acceptance once, then only terminal queue transitions. Legacy synchronous contact success counts accepted and sent, a transport failure counts failed. Retries are not additional submissions. A sent outcome indicates transport success only. Expired pending jobs have no inferred outcome. Counters are best effort and cannot reconstruct unrecorded events. Read at most 2 MiB and 1,000 jobs for current queue totals. No payload or recipient is exported. Counts are separate events, never leads, conversions, unique visitors or inbox delivery.
- Limited reasons include assessment_missing, assessment_changed, assessment_stale, snapshot_unavailable, inventory_unavailable, no_eligible_records, duplicate_record_identity, assessment_budget, parser_unavailable, render_input_budget, render_output_budget, render_failed, invalid_base_url, theme_or_extensions_not_verified, awaiting_public_response, sitemap_unavailable, invalid_configuration, sharing_disabled, evidence_unavailable, no_audit_history, audit_truncated, retained_events_only, queue_unavailable, short_history, archive_budget, archive_unverified, no_local_archive and restore_unverified. Preserve unknown future reasons as unavailable evidence.

## Owner-approved connection v1

**4.13.0** is the first Press release with pairing support. The 4.11 manual flow and 4.12 health schema and rules remain available. Pairing needs the Platform implementation below. Do not advertise assisted setup from the release number alone during rollout.

1. In Studio select the site and environment, then **Connect reporting**. Leave the Studio tab open.
2. Sign in as a local Press Owner. In **Connections**, verify the workspace, site, environment, HTTPS Base URL including any folder, operation and identity. Select an eligible local Owner or Admin and 7, 30 (default), 90 or 365 days. Enter the current password and configured second factor to approve or decline.
3. Press shows **Connecting** during handoff. **Connected** means the grant was verified and confirmed. Check assessment freshness separately in **Hosting Health**. The Owner can revoke immediately from Connections while Studio is offline. Renew and replace always require fresh approval. Studio retains history after revocation.

No SQL, application key, scheduled pairing job or manual UUID entry is required in Press. Use the existing writable private data directory, a valid HTTPS Base URL, PHP cURL with a trusted CA store and outbound HTTPS to the fixed resolver. Allow only the required machine scope in any restrictive policy. No installation, update, ordinary visit, health refresh or credential test performs pairing. The existing connection and external OAuth workflows remain independent.

### Wire contract and Platform handoff

See [sanitized v1 fixtures](examples/studio-health.json) under `pairing_v1`. All Press paths append to the exact canonical HTTPS Base URL without a trailing slash. Preserve any installation folder. No route aliases, browser callback, URL-supplied metadata or redirects are supported for machine calls. Validate the TLS peer, approved destination and mount on every backend call. Keep proofs, passwords, bearer material, response bodies and session identifiers out of logs, traces, analytics, notifications and browser state.

| Caller | Request | Response and action |
| --- | --- | --- |
| Studio browser | `GET /admin/connections/studio?request=<request_id>` | Press returns the Owner review or redirects through local sign-in. Only the opaque request ID travels from Studio in the URL. |
| Press backend | `POST https://www.batoi.com/api/press-studio/pairing/resolve/` | Send JSON containing only `request_id`. Return HTTP 200 JSON with the exact immutable descriptor in `data`. Maximum 8192 bytes, connect timeout 2 s, total 5 s, no redirects. Return 403, 404 or 410 for withdrawn, unknown or expired requests. Temporary failure should return 503. |
| Press Owner | `POST /admin/connections/studio/decision` | Same-session form with CSRF, review nonce, decision approve or decline, principal, days, current password and configured MFA. Local revoke uses decision revoke and the displayed target instead of a review nonce. Success returns 303 to `/admin/connections`. Never submit this form from Studio. |
| Studio backend | `POST /api/v2/health/pairing/exchange` | JSON with exactly `request_id` and `code_verifier`. Pending returns 202 with Retry-After 3 seconds. A successful claim returns 200 once. Terminal states return status alone in data. |
| Studio backend | `GET /api/v2/health` | Pass the staged bearer only on this request before confirmation. Expect `state=identity_only`, installation_id, connection_id, base_url and scope. Verify all five. No report is visible yet. |
| Studio backend | `POST /api/v2/health/pairing/confirm` | JSON with exactly `request_id`, `code_verifier`, `connection_id`, and `decision` equal to `confirm` or `abort`. Expect HTTP 200 with status. Retry the identical transaction after a lost response. |
| Studio backend | `GET /api/v2/health`, then coverage and findings | With the confirmed bearer, check the UUID and URL again. Collect the first available report using the existing assessment and cursor contract. Partial or unavailable assessments do not invalidate the connection. |

**Create and resolve.** Require current workspace Owner/Admin authority and entitlement. Store the initiating account, workspace, Press site UID, environment, selected verified HTTPS URL and request state in the live Platform database. Generate a fresh random 32-byte lowercase hex request ID (64 characters) and a separate random verifier (43–128 RFC 7636 unreserved ASCII characters with at least 256 bits of entropy). Keep the verifier in the approved vault. Compute S256 as unpadded base64url of the binary SHA-256 digest of the ASCII verifier. Do not disclose the verifier through the resolver.

The resolver must return exactly the 16 descriptor properties in the fixture. Version is integer 1. UIDs are 1–128 ASCII alphanumeric, underscore or hyphen characters starting with an alphanumeric. Display names must be nonblank UTF-8 of at most 180 bytes without control characters, formatting controls or angle brackets. Use `live`, `beta` or `sandbox`, exact scope `health:read`, challenge method `S256` and UTC second timestamps ending in Z. Issue for at most 600 seconds. Keep the descriptor available and unchanged through confirmation. Press resolves at review, approval, claim and confirmation. Cancel promptly on authorization loss.

**Bind and exchange.** On `connect`, both installation_id and connection_id must be null. Press supplies the local UUID. For `renew`, `replace` and `disconnect`, supply the bound UUID and current 24-character lowercase hex connection ID. The workspace, site, environment and base must still match. Only one managed binding can be active. After a clone reset or intended change of destination, explicitly revoke the inherited binding locally and start a new connection.

Recheck entitlement and membership before exchange and confirmation. Use a single polling worker per transaction. Send JSON of at most 2048 bytes with no query, cookies, Origin, Sec-Fetch-Site or authorization header to the pairing endpoints. Press returns private, no-store JSON with an outer server-generated request_id for diagnostics and either data or error. The inner data.request_id identifies the transaction. The 120-second claim window starts at approval and cannot exceed request expiry. Unknown well-formed requests stay pending without an outbound lookup. Stop polling at the Studio deadline.

**Stage and recover.** Compare the returned transaction, workspace, site, environment, base, UUID, scope and expiry. Save the new connection ID, deadlines and an encrypted staging reference durably before confirmation. Retain the previous vault entry. Verify identity, then confirm within 300 seconds of claim and before request expiry, using the earlier deadline in confirm_by. Press activates the new grant and retires the old one in one locked write. Promote the staged reference only on `confirmed`. Receipt retries return status only for up to 24 hours. Reconcile lost confirmation responses by retrying confirmation or exchange with the same proof. Never infer success from elapsed time. A late abort can return confirmed. Treat superseded and revoked as terminal and check the current environment before changing any vault references.

On failed storage or identity verification abort with the new connection ID. If the claim response was lost and no ID is available, leave the old grant intact and wait for stage expiry before restarting. Expired stages are denied even before cleanup. Owner-approved disconnect immediately retires the managed grant and its pending changes. Exchange then returns `disconnected` without a credential. Manual tokens remain separate.

| HTTP | Code or status | Client behavior |
| --- | --- | --- |
| 200 | claimed payload or confirmed, aborted, disconnected, superseded, revoked | Only the initial claim includes a credential. Stop polling on terminal status. |
| 202 | pending | Wait 3 seconds, subject to the transaction deadline. |
| 400, 405, 415, 421 | invalid_request, invalid_descriptor, https_required, method_not_allowed, unsupported_media_type, installation_host_mismatch | Correct the integration or canonical URL before starting again. |
| 401, 403 | invalid_proof, access_denied, policy_denied, backend_required | Stop. Invalid proof does not spend the approval. |
| 409 | binding_conflict, already_claimed, identity_unverified | Reconcile an existing claim or verify identity before confirming. Never overwrite a binding on conflict. |
| 410 | request_expired, request_cancelled | Discard failed staging and start again with fresh Owner approval. |
| 429 | rate_limited | Honor Retry-After. Backend limits are 90 requests per IP per minute and 10 failed proofs per IP per 300 seconds. Press limits reviews to 20 per Owner per 300 seconds and keeps up to 128 request records. |
| 503 | resolver_unavailable, temporarily_unavailable, reporting_unavailable | Respect Retry-After (5 seconds for transient failures) within the deadline. Check HTTPS configuration if unavailable. |

**Studio rollout.** Use trusted installation inventory or authenticated API discovery capability `health_pairing_v1` when already available. With no prior credentials, the first backend exchange for a fresh request can check for the exact 202 contract before opening review. Never request broader scopes for setup. Retain manual setup on older releases. Implement `https://www.batoi.com/bpstudio/?operation=renew|replace&workspace_uid=…&site_uid=…&environment=…&connection_id=…` as authenticated navigation hints only. Require explicit Studio action, independent authority checks and a fresh transaction. Schedule renewal reminders and report collection. Keep uptime and public checks independent.

Run `php radpress/tests/studio_pairing.php` with pcntl for the concurrent claim test. The simulator in `radpress/tests/fixtures/StudioSimulator.php` uses synthetic accounts and in-process requests. No production setting can redirect the resolver. Keep fixtures, tokens, private runtime metadata, and test credentials outside release packages.

### Pairing change inventory

| Area | Files relative to the Press checkout |
| --- | --- |
| Owner experience | `radpress/admin/AuthController.php`, `ConnectionController.php`, `StudioConnection.php`, `HealthController.php`, `public_html/assets/css/style.css`, `public_html/assets/js/app.js` |
| Request handling | `radpress/core/App.php`, `Router.php`, `Request.php`, `AuditLog.php`, `radpress/api/ApiController.php` |
| Grant management | `radpress/security/StudioPairing.php`, `StudioResolver.php`, `StudioGrants.php`, `AccessTokenRepository.php`, `MachineAccessPolicy.php`, `MachineAuthenticator.php` |
| Tests | `radpress/tests/studio_pairing.php`, `studio_pairing.js`, `fixtures/StudioSimulator.php` |
| Integration | `radpress/docs/studio-health.md`, `machine-interfaces.md`, `examples/studio-health.json` |

## Standalone assessment and manual setup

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

- The schema stays at `schema_version=1`. This enhancement uses `rule_version=3`. `installation_id` is a persistent UUIDv4. `base_url` retains the HTTPS mount. `press_version` and `theme_id` identify the local configuration. `capabilities` lists filters, the site-relative `findings_path` and `coverage_path`, `batch_limit`, `inventory_limit` and the pagination `max_limit`. `maintenance` represents Press maintenance state.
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

Private storage holds only structural checks, normalized title and description digests, path digests and timing and revision data. It captures no HTML, viewer identifiers, request headers or form data. At most one sample per route per hour is needed. Samples expire after 12 hours and observation plans expire after 24 hours. `content.public_response_evaluated` counts these renders within `local_render_evaluated`. `public_response_targets` is the number of requested observations. `homepage.render.method` and coverage rows distinguish observed responses from verified local renders. Both use the existing `local_render` finding source for stable keys.

The latest snapshot expires within 24 hours and earlier at a known publication boundary or sample expiry. Reads validate the inventory and configuration without rendering or starting work. A changed fingerprint invalidates the summary, list cursors and work together. Failed refreshes preserve the last valid snapshot. The rule set makes no search, indexing or citation predictions.

## Studio integration and release

- Use a server-side credential and verify the returned installation UUID and canonical Base URL against the configured workspace, Press site UID and environment on every fetch. A mismatch fails the integration. Bind paths to the verified origin and expose edit links only to authorized operators.
- Preserve Studio's external checks, cPanel quota and uptime behavior if reporting fails. Keep the home-page probe and site-wide figures distinct. Compare stable keys across completed, comparable assessments of the same installation, environment and rule version. Treat unpublished records as out of scope.
- The first release was **4.11.0**. **4.12.0** introduced the enhanced assessments with schema **1** and rules **2**. Package the runtime, Admin changes, CLI, contract and examples using the regular Ed25519-signed Press release workflow. Keep the UUID, runtime snapshots, baselines, observations and token state out of distribution artifacts. No SQL migration is required. PHP 8.3+ and private writable data storage follow the existing installation requirements. DOM is required for locally rendered evidence.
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

## CSP migration and maintenance

A site can report one policy in Press and send another to its visitors. The web server, reverse proxy or CDN can replace or add headers after PHP has run. Keep both observations and the time of each check. A browser applies every enforced policy, so an extra policy can still block the resource.

### Site assessments and reporting consent

A normal `GET /api/v2/health` response with `data.capabilities.csp_reporting_version=1` supports CSP evidence. The existing `data.security.configured_csp_mode` remains available to reporting readers. After a Hosting Health refresh, the Owner's operational sharing grant releases `data.reporting.security.csp`. Manual reporting tokens and grants without that consent receive no CSP operations section. Revocation masks the section even on a cached assessment. A parent audit history marked unavailable can still have an independently measured CSP section.

- `configured_mode` distinguishes implicit and explicit report-only settings. `native_mode` describes the local header choice. `external_mode` is `unknown` until separately measured by the host or Studio. `custom`, `managed` and `hosting_review` describe local configuration and detected hosting rules.
- `revision`, `theme_version`, `generated_at`, `validated_at`, `observed_at`, `compatible`, `approved_count`, `pending_count`, `blocked_count`, `review_count`, `migration_ready` and `recommendation` summarise local assessment. Use null for unavailable metadata. A successful validation covers the local candidate. Verify external enforcement separately.
- `violations_7d` and `blocked_by_category` cover the retained, untrusted browser reports. A zero count cannot establish that a page works. Press accepts up to eight CSP events per POST at the installation-relative `/csp-report`, in `application/csp-report` or `application/reports+json`. The limit is 16 KiB per request, 24 events per source and 240 per installation per minute. Press keeps up to 128 groups for seven days, prunes expired groups on the next report or review. The private store keeps short-lived pseudonymous rate buckets and grouped reports. Raw URLs, form values, scripts, credentials and report bodies stay out of reporting. Blocked origins remain local. Browser reports never authorise a source.

### Independent maintenance access

An Owner can issue a separate expiring **Custom scopes** connection with only `csp:manage`, under the same Owner account. Verify the configured HTTPS installation URL, including the mount. The `csp_maintenance_v1` discovery capability exposes `csp_validate` and `csp_rebuild` links. Each operation uses an independent bearer credential from the approved secret store, with no query parameters and with `Content-Type: application/json` and body `{}`. The same dedicated credential permits either operation.

- `POST /api/v2/csp/validate` checks the current installation policy.
- `POST /api/v2/csp/rebuild` regenerates policy metadata from existing permissions.

The response envelope has `request_id` and `data` with `ok`, `changed`, `revision`, `compatible` and approval, pending, blocked and review counts. `changed` refers to a rebuild or a mode change. Review errors through `error.code` and `error.message`. HTTP 409 requires local review. HTTP 429 requires backoff. No permission, migration, restore, arbitrary target or script may be supplied. OAuth, health grants and backup credentials cannot authorise this API. Limit requests to six per minute across the installation.

### Local command

Run the shipped CLI as the installation account on trusted installations of the same release. Start on an isolated copy with a full, tested backup. Replace the illustrative paths with local paths. Each root contains `public_html` and `radpress`.

```sh
php radpress/security/csp-maintenance.php assess --root=/sites/one --root=/sites/two
php radpress/security/csp-maintenance.php assess --root=/sites/one --headers=/private/live-headers.txt
php radpress/security/csp-maintenance.php migrate --root=/sites/one --dry-run
php radpress/security/csp-maintenance.php validate --root=/sites/one --apply
php radpress/security/csp-maintenance.php migrate --root=/sites/one --apply
php radpress/security/csp-maintenance.php rebuild --root=/sites/one --apply
php radpress/security/csp-maintenance.php restore --root=/sites/one --apply
```

Omit `--root` to select the current installation. All commands default to a dry run. `assess` is read only. For one root, supply a response-header capture of up to 64 KiB using `--headers`. Capture an ordinary GET of the canonical public HTML with no authentication and store the file privately. The CLI reads only local files and performs no network probe. It reports one JSON line per root, in argument order, with the assessment **before** the action. Exit codes are 0 for success, 1 for review or a refused operation, 2 for usage errors and 3 for an unavailable installation or execution failure.

`migrate` validates the active candidate, preserves explicit custom policies, backs up just the previous CSP mode and management flag in private `data/security/csp-before-migration.json`, and enables native enforcement. Other settings remain in place. `restore` reinstates those two settings only if the migration still applies. It does not restore a theme or individual source approvals. Keep an independent hosting backup for broader recovery.

### Retiring temporary hosting rules

1. Assess each of the 15 installations separately. Save a private copy of the original host rules and the unmodified public response headers. Inventory every CSP rule in the virtual host, directory overrides, proxy and CDN. Record which rule was added for temporary compatibility. Preserve unrelated headers and stricter policies.
2. Reproduce the site on an isolated host. Resolve each expected dependency in the theme, integration or Security review. Confirm the native candidate with the CLI. Report-only installations need explicit approval to migrate. A site with a custom policy needs review by its security owner.
3. On the isolated host, keep enforcement enabled and remove only the identified temporary CSP override. Clear the host and page caches and test both cold and warm pages. Compare the final response headers, including duplicate fields, with the expected native policy. Confirm script execution, media, fonts, maps, forms, search, scrolling and navigation on desktop and mobile. Check Admin separately.
4. After approval, have the hosting administrator repeat the verified change on one installation at a time. Recheck the canonical HTTPS response and Studio's external result. If required features fail, reinstate the saved temporary rule and clear caches. If a native migration also needs reversal, use `restore` with explicit authorisation and verify the original protection. Do not retire the remaining overrides until the individual site passes.
