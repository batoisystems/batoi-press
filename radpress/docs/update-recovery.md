# Update Recovery

## Create and check a backup

In Batoi Press 4.20.0 or later, open **Admin → Backups & Recovery** (`/admin/backups`).
Owners and administrators can select **Create backup**, verify archives and
manage storage. Only the owner can download or restore a backup.

Press saves ZIPs in private storage, normally `radpress/data/backups/`.
They contain public files, runtime code, private configuration, content,
themes and app customisations. Secure downloads, back up omitted linked
media separately and keep a full hosting backup off the server.

Archive operations require PHP ZipArchive. **Unchecked** means the archive
passed structural checks. **Verify** reads each entry and checks its CRC.
Press accepts up to 100,000 entries and 32 GiB of expanded data per archive.
Test recovery separately on an isolated installation.

## Reclaim space

- Choose **More → Protect** to keep an archive or **More → Delete** to
  remove one. For several, select up to 100 unprotected backups and choose
  **Review selection**. Manual deletion overrides retention settings.
  Press must still verify at least one remaining backup.
- Under **Retention & cleanup**, save the minimum count and age, then choose
  **Review old backups**. By default, Press retains the two most recent
  pre-update backups and removes only additional copies over 30 days old.
  Cleanup excludes manual, protected, pre-restore and earlier backups of
  unknown origin. Press leaves unrecognised ZIPs alone.
- Saving settings deletes nothing. Automatic cleanup is off by default.
  If enabled, it runs after successful updates.
- **Review update files** lists eligible signed packages and staging
  directories older than 24 hours for the installed or earlier versions.
  Press rechecks the release files and recognises only known sets of
  installer defaults. Unfamiliar or modified packages need separate review.

Check filenames and sizes before confirming permanent deletion. A review
expires in ten minutes. After a change or partial deletion, refresh the list
and review it again.

## Restore a local backup

The [updater](updates.md) stages and verifies the release, takes a backup
and applies files in maintenance mode. It attempts automatic rollback if
installation or the post-update health checks fail.

1. Pause edits. Check the hosting quota and available disk space.
   Allow room for a safety backup and staged changes.
   Restore requires writable destinations on the backup filesystem.
2. Choose **More → Restore**. Check the date, Press version and filename,
   then select **Confirm restore**. Press rechecks the selection under the
   update lock and saves a safety copy before entering maintenance mode.
3. Press replaces files in the archive. Later edits may be lost and files
   added since the backup can remain. Press preserves the existing site
   identity and skips product replacements when commerce state or orders
   exist. It clears the cache and attempts to restore the safety copy if
   new health errors appear.
4. Check **Updates**, sign-in, public pages and any commerce workflows.
   If recovery fails, retain both archives and involve the hosting
   administrator before resuming edits.

## Press Studio access

For the [backup API](machine-interfaces.md#backup-management-for-press-studio),
issue a dedicated owner credential with only the required scopes.
`backup:read` lists metadata, `backup:create` creates manual backups and
`backup:manage` covers verification, protection, retention and reviewed
deletion. Existing reporting access grants none of these permissions.
Downloads, live restores and update-file cleanup stay in Press Admin.

## Upgrade and recover CSP

Press 4.21 preserves the installation's security settings during a core
upgrade. A successful upgrade alone cannot establish what visitors receive.
Check [Content Security Policy in Admin](security.md#manage-content-security-policy)
and the final HTTPS response. No SQL migration is required.

### Assess before changing a site

Use a private test copy with a verified backup. Include the custom theme,
configuration and private security state. Keep an independent copy of host
rules outside the document root. Disable outward delivery on the test copy.
Complete any pending theme operation first.

Run the shipped CLI from the installation root as the owning account.
The example captures a public HTML GET without credentials. Substitute the
canonical HTTPS URL and a new file in a private directory. Confirm a 200
response for the intended page. Keep the capture private as it may contain
cookies. The CLI reads the file locally.

```sh
umask 077
curl --silent --show-error --fail --dump-header /private/site-before.headers \
  --output /dev/null https://site.example/
php radpress/security/csp-maintenance.php assess --headers=/private/site-before.headers
php radpress/security/csp-maintenance.php migrate --dry-run
```

Read `assessment.mode`, `custom`, `observed`, `apache_rules`, `conflicts`
and `ready` together with `compatible` and the pending, review and blocked
counts. An assessment without a header capture reports the external mode
as `unknown`. The check can flag local Apache rules, multiple policies and
a difference in modes. It cannot identify every header replacement or read
the virtual host, proxy or CDN configuration. Compare the directives too.
**A successful dry run does not clear a hosting conflict.**

| Finding | Next step |
| --- | --- |
| Enforced with a generated policy | Validate and test. Leave enforcement in place. |
| Implicit or explicit report-only, or off | Check why the setting was chosen. Obtain the owner's approval before enabling enforcement. |
| Custom policy or unrecognised mode | Stop migration. Have the security owner reconcile the existing requirements. Press refuses automatic conversion. |
| Required permission pending, blocked component or failed validation | Resolve the dependency in the theme or Security review and repeat the assessment. Test optional features separately. |
| Hosting adjustment or a conflicting response | Follow the staged procedure below. Keep all intentional controls in place. |

### Apply an approved migration

The owner can use **Enable enforcement** in **Admin → Security** when
available. For an authorised CLI change, run each step separately and
check its result before proceeding. Skip `migrate` on an installation
already using managed enforcement.

```sh
php radpress/security/csp-maintenance.php validate --apply
php radpress/security/csp-maintenance.php migrate --apply
php radpress/security/csp-maintenance.php assess
```

The migration saves the previous `headers.csp_mode` and
`headers.csp_managed` settings, including whether they were present, in
`radpress/data/security/csp-before-migration.json` under the default paths.
It sets `enforce` and managed mode, validates again and attempts to restore
the saved settings if validation fails. Repeating a completed migration
with both settings in place preserves the snapshot. A reported failure
with `changed: true` requires immediate recovery review. Verify the current
settings before retrying.

Use `php radpress/security/csp-maintenance.php rebuild --apply` to regenerate
the local policy from the current files and decisions. Capture the response
again after a change. The command's assessment describes the state before
that action. For a read-only inventory of same-release installations, repeat
`--root=/path/to/installation` with `assess`. Use one root per header capture.
The [CLI reference](studio-health.md#local-command) covers JSON output,
dry runs and exit codes.

### Retire temporary Apache adjustments

This is a controlled hosting change for authorised operators. Press does
not edit customer Apache, proxy or CDN settings. Retain the current
enforcement throughout. Use the approved inventory of affected sites and
work on one installation at a time.

1. **Establish the baseline.** Record the site, owner, active theme and
   version, Press version, policy revision, tested URLs and Studio result.
   Save dated copies of the origin and public response headers and the
   applicable hosting configuration with ownership and permissions. Locate
   the original change record. Some sites may have no temporary rule.
2. **Identify the exact change.** Check the account's virtual host includes,
   applicable parent and site `.htaccess` files, reverse proxy and CDN. Look
   for either CSP header name, including conditional `Header` operations
   that set, edit, append or unset it. Check both the default `onsuccess`
   and `always` tables in [Apache mod_headers](https://httpd.apache.org/docs/2.4/mod/mod_headers.html#header).
   Trace paired unset and replacement rules as one change. If the origin,
   scope or purpose is uncertain, leave the rule in place. Preserve
   customer restrictions, unrelated headers and rewrite rules.
3. **Rehearse on the isolated copy.** Install the verified upgrade with
   the original rules in place. Resolve the theme's dependencies, validate
   and confirm the native policy on a test origin without the temporary
   override. Compare the actual directives with the saved protection.
   Account for every deliberate restriction. Rehearse reversing just the
   temporary change, including any paired directive that suppresses the
   native header. Test the recovery steps as well.
4. **Verify the change at the correct layer.** Use the host's supported
   configuration editor or managed include. For a server or virtual host
   change, run `apachectl configtest`. Proceed with `apachectl graceful`
   only after the syntax check succeeds. Use the hosting provider's
   equivalents of these [Apache commands](https://httpd.apache.org/docs/2.4/programs/apachectl.html)
   on managed servers. For a
   [directory override](https://httpd.apache.org/docs/2.4/howto/htaccess.html),
   check a real request in the affected directory and the error log.
   A server syntax test alone cannot verify a per-request override.
5. **Test the result.** Clear affected Press, host and CDN page caches.
   Compare a cold GET and a cache hit at both origin and public edge. Check
   the final HTML document for the expected enforced policy, any duplicate
   or comma-joined policy and any unexpected report-only header. Test
   sign-in, Admin, navigation and the affected public pages in Chrome on
   desktop and mobile. Inspect Console, Network and recent violations.
   Refresh Studio's external header check. A passing header check alone
   cannot confirm that a slider or form works.
6. **Roll out individually after approval.** Repeat the verified upgrade,
   validation and narrow hosting change on the first approved site. Repeat
   the checks above and record the dated diff, result and rollback location
   before continuing. Keep the temporary rule on any site that still needs
   it. Avoid a shared server-wide change.

Map these checks to the nine identified installations in the private
inventory. Test the other six against their own recorded dependencies.
Use synthetic submissions and a test delivery destination on the isolated
copy. Keep customer identifiers and header captures in the change record.

| Feature | Acceptance check |
| --- | --- |
| Theme switch and contact form | Change the appearance and submit the form. Confirm validation and the expected response. |
| Custom slider | Advance, reverse and use touch controls. |
| Smooth scrolling on three sites | Check navigation and the destination of each link on each site. |
| Interactive search | Enter a term, inspect the results and clear the search. |
| Carousels and events | Test multiple slides, event controls, embedded maps and font loading. |
| External slider stylesheet | Check the stylesheet request and slide presentation. |
| Map frame | Confirm that the map loads and accepts interaction. |

### Recover the affected layer

Stop the rollout if enforcement disappears, a deliberate restriction is
lost, a required feature fails or a new conflict appears.

- **Hosting change.** Reinstate the saved adjustment at its original scope,
  repeat the host checks and clear affected caches. Verify enforcement and
  the affected pages before resuming.
- **Permission change.** Choose **Restore previous permissions** for the
  latest owner decision. For a theme or template regression, restore the
  matching version, rebuild and validate.
- **Mode migration.** Run `php radpress/security/csp-maintenance.php restore --dry-run`.
  Check the prior protection before continuing. With explicit approval,
  choose **Restore pre-migration mode** or run
  `php radpress/security/csp-maintenance.php restore --apply`. This restores
  only the saved settings and may return the site to report-only or off.
  Preserve any required host enforcement. If the snapshot no longer
  applies, use the verified backup and involve the security owner.

Repeat the public and origin checks after recovery. Keep the other sites
unchanged until the cause is understood.

## Legacy 1.8.0 unsafe-path recovery

The 1.8.0 updater does not allow the newer `radpress/application/`,
`radpress/api/`, `radpress/mcp/`, `radpress/vendor/` or Composer metadata paths.
Applying a newer package can therefore report **Release manifest contains an
unsafe file path. Automatic rollback completed.** Re-uploading the same package
cannot change the updater already loaded by PHP. Current versions support those
runtime paths and report the specific invalid path during staging.

For an affected installation, a hosting administrator must bootstrap the updater
before attempting the full upgrade:

1. Preserve a complete site backup and confirm rollback left the existing site
   usable. Retain the failed package, its SHA-256 and the hosting logs; other
   invalid paths can produce the same message.
2. Obtain the official signed release ZIP. On a trusted current Press checkout,
   verify its release signature, manifest and file checksums before extracting
   recovery files. Do not use an arbitrary ZIP or disable signature/path checks.
3. With the site offline for maintenance, back up `radpress/updates/` and
   `radpress/config/update.json`. Copy the **complete `radpress/updates/`
   subsystem from that same verified release**, including `ReleaseSignature.php`.
   Do not copy only `UpdateRunner.php`: its dependencies changed too.
4. Merge the official release's `release_public_keys` into the existing update
   configuration, preserve other settings and the actual installed version, and
   set `require_signed_packages` to `true`. Obtain the trusted keys from the
   verified distribution, never from the failed package alone. Enable PHP Sodium
   and ZipArchive if necessary. Do not replace site/content/security configuration.
5. Restart the PHP worker or clear OPcache so the next request loads the new
   updater. Stage the verified full package again and apply it through Updates.
   Confirm backup creation, health checks, installed version, existing content,
   custom theme and hosting rules before taking the site out of maintenance.

A local regression using the exact tagged 1.8.0 source reproduced the reported
error. Bootstrapping the updater subsystem and trusted test key then installed a
synthetically signed package containing all six newer paths, preserved sampled
site/security/path/content/hosting files, and rejected tampered package content.
This validates the recovery mechanism; it is not acceptance of the team's
particular ZIP or live hosting environment.

## Legacy gallery compatibility

The shared HTML sanitizer rebuilds the native UIF lightbox contract for gallery
markup, including linked items, the initially hidden dialog, viewer image, and
Previous/Close/Next controls. It also recognizes the legacy `uif-lightbox`,
`uif-masonry-item`, `uif-lightbox-dialog`, and `uif-lightbox-image` classes when a
previous editor save removed their data attributes. Custom themes can render the
sanitized page body directly; no theme-specific workaround is needed. Unrelated
UIF request, routing, and action attributes remain filtered.

Very old versions such as 1.6.1 served draft pages publicly. Current releases
enforce publication status. Before upgrading, compare publicly linked galleries
with their stored statuses. If a gallery was intentionally public but marked
draft, review and publish that page to retain its availability. Do not publish
all drafts automatically or disable publication checks. Preserve a backup and
verify gallery URLs, image loading, viewer navigation, and closing after upgrade.

## Legacy custom-theme presentation

The shared sanitizer also preserves native UIF carousels, FAQ accordions, and
icon placeholders in page bodies rendered by any custom theme. Carousel slides,
indicators, Previous/Next controls, bounded item/step settings, and accordion
triggers, panels, and initial expanded state retain their presentation contract.
Legacy `uif-carousel`, `uif-carousel-slide`, `uif-carousel-indicators`,
`uif-accordion`, and `component-accordion` classes can restore structural markers
removed by an earlier save. Icon names, titles, classes, sizes, and accessibility
settings are validated separately; client-generated mounted flags are discarded.
Themes still need to load the bundled UIF assets.

Inline backgrounds retain validated URLs, size, position, repeat, and related
background properties. Relative/static positioning and bounded z-index values
are supported for background overlays. An unsupported CSS declaration no longer
removes safe neighboring declarations. Unsafe URLs, scripts, event handlers,
arbitrary UIF configuration, request/routing attributes, and unrelated actions
remain filtered.

These rules apply during reads and editor saves without rewriting stored files
on read. They do not infer missing icon names, background URLs, or custom layout
values that a previous save already deleted; restore those values from a backup.
After upgrading, verify carousel navigation, FAQ expansion/collapse, icons,
backgrounds, and a protected-layout text save on a staging copy before removing
any existing theme-specific compatibility adapter.

## Automatic theme preservation and base URL repair

Before replacing bundled theme files, the updater compares installed files with
the signed manifest of the currently installed release. It uses the private
`radpress/data/updates/installed-release.json` record from a successful upgrade,
or the original signed root `release.json` on a fresh installation. The version
and signature must match the installed configuration. Unchanged stock themes
receive normal updates. Modified, added, or deleted theme files are treated as
customizations. Without verified history, a differing existing theme is preserved
conservatively rather than assumed to be stock.

The complete customized theme is copied to an unused `<slug>-preserved` name
before replacement; only its name and slug metadata change. If it was active,
the site switches to that preserved copy. Existing and incoming theme names are
never overwritten by the copy. Inactive customizations are also retained without
changing the active theme. A theme containing hard-coded references to its old
theme paths stays intact in its existing directory instead of being renamed or
mixed with new release files. Linked theme entries stop the upgrade for review.
Separately configured theme stores remain untouched; unused bundled-theme
replacements are skipped. Existing settings-transaction recovery and revision
checks are honored before changing the site document.

The same transaction corrects an extra `/public_html` suffix in `base_url` only
when the configured public directory, web document root, and admin request path
confirm the public mount. It preserves the configured scheme, host, port, and
legitimate subdirectory prefix. Request headers never supply a replacement
origin. Valid subdirectory installations are unchanged. Unknown CLI context,
reverse-proxy prefixes, or a different request host leave the URL untouched and
produce a Settings review notice. A hosting CLI that knows the deployment can
pass trusted server context as the optional second argument to `UpdateRunner::apply`.

Theme activation, URL changes, preserved copies, and the installed-release record
are covered by the pre-upgrade backup and automatic rollback. Failed upgrades
remove only their newly created files and empty directories. Backups use unique
names, including for multiple upgrades in the same second. Successful browser
updates display and audit the preservation and URL repair results.

These safeguards must be present in the updater **executing** the upgrade. An
older updater cannot gain them merely by installing a ZIP that contains them.
For the first protected upgrade of such an installation, bootstrap the complete
verified `radpress/updates/` subsystem (including `UpgradeCompatibility.php`) as
described above. Subsequent upgrades use the shared safeguards automatically;
no site-specific theme migration script or domain rule is required.
