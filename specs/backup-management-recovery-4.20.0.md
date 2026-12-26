# Batoi Press 4.20.0 — Backup management and recovery

## Tasks

- [x] Review 4.19.0 Admin, the Studio connection and the local testsite archives.
- [x] Add Backups & Recovery to Admin and connect it to Updates.
- [x] Inventory current, legacy and unrecognized files. Report storage, version, date, origin, protection and integrity consistently.
- [x] Support private downloads, manual backups, verification and protected restore with a safety copy.
- [x] Add single and bulk deletion, preview, confirmation, protection and opt-in retention.
- [x] Separate obsolete update files from rollback archives and preserve pending updates.
- [x] Serialize operations with updates, restrict access and audit changes.
- [x] Document and test the authenticated Press interface for future Studio management.
- [x] Run isolated destructive tests, release regressions and a testsite review. Compare archive hashes before and after.

## Decisions

Installing 4.19.0 left 54 ZIPs on testsite. The Admin list included every ZIP. Health counted 36 current filenames. Sixteen earlier Press archives had no random suffix and two other files had no Press manifest. A file's name alone cannot establish whether it is safe to restore or remove.

Use one installation service for Admin and the API. Keep state private to the installation. Avoid new dependencies, database tables and background services. Missing ZIP support must leave normal site operation intact. Older archives without a recorded origin stay out of automatic cleanup. Show unrecognized archives separately and leave them untouched.

Owners and administrators can create, check, protect and manage local backups. Only an owner can download an archive or restore it. Backups include private configuration and site content. Recovery replaces files and may revert edits. It cannot replace an independent full hosting backup. Keep restore local and create a fresh safety copy before writing.

Default to manual cleanup. Start with a 30-day age threshold and retain the two newest pre-update copies. Owners and administrators can change both settings. Apply both rules together. Run opt-in retention only after successful upgrades. Exclude manual, safety, legacy and protected copies. Never delete the last usable restore point. Preview exact selections and bytes, require confirmation and check again under the update lock. Protect active and unrecognized staging files. Keep cleanup separate from restoring and from the theme, plugin and hosting recovery mechanisms.

## Studio handoff

Press owns local files, retention and recovery. Expose site-scoped metadata and authorized operations through the machine API. Keep credentials, filesystem paths, archive downloads and live restore out of Studio. Existing reporting credentials must gain no additional permission. The [machine interface](../radpress/docs/machine-interfaces.md#backup-management-for-press-studio) describes discovery, credentials, requests, retries and confirmation. The [recovery guide](../radpress/docs/update-recovery.md) covers local operations.

Platform work remains separate. Detect `backup_management_v1`, connect to the canonical installation over HTTPS and check the installation ID. Use an expiring Owner credential with the required backup scopes. Keep the secret on the server. Show the exact selection and bytes for human approval, then submit the single-use confirmation within ten minutes. Refresh on conflicts and after partial results. Preserve a local Admin route for downloads and recovery.

## Acceptance

Exercise root and mounted installations, restricted roles, confirmation replay, stale inventory, busy locks, missing ZIP support, invalid archives and low-space or failed operations. Verify that recovery preserves the site identity and commerce safeguards. Use disposable copies for mutations. On the original testsite, preserve the full backup inventory, staged files, content and unrelated configuration. Keep the release unpublished until requested.

## Validation results

- Applied the 20 runtime files to [local testsite](https://localhost.exp/testsite/public_html/admin/backups) as a development preview. The signed release record stays at 4.19.0. No SQL, production change, remote credential or public release was needed.
- Compared 26,161 protected paths before and after. The 54 original ZIPs, staged updates, public assets, configuration, content, themes and app files stayed unchanged. All 52 recognized archives passed streamed verification, including 16 timestamp-only names. Two unrelated ZIPs remained outside the managed list. No original backups qualified for automatic retention. Review identified 52 obsolete update items totalling 230,162,173 bytes. Nothing was removed from testsite.
- Rendered the mounted Admin controller with a private test session. Anonymous HTTPS requests redirected to sign-in for Admin and returned 401 for the API. Checked an isolated, read-only rendering at desktop and phone widths, including the expanded action menu and retention settings.
- Tested creation, verification, protection, restore, recovery from the safety copy, individual and bulk deletion and the last-copy safeguard on a private testsite copy. A separate copy running the 4.19.0 updater installed 582 files from a 4.20.0 build signed with a disposable test key. Package and health checks passed. Restored 4.19.0, checked its health in another process and verified its 4.20.0 safety archive.
- All 93 PHP and three JavaScript regression entrypoints passed. Ran Real Estate 1.2.0 with local Platform fixtures and the Association, E-commerce and Newspaper delivery tests with their reviewed archives. Checked all four backup suites against testsite code on PHP 8.3, 8.4 and 8.5. Exercised a 65 MiB file under a 20 MiB memory limit, missing ZIP support, failed safety capture, failed health checks and interrupted replacement.
- Verified credential issuance and scope separation using a disposable Owner. Tested mounted API authorization, token expiry requirements, rotation, revocation, idempotent retries, confirmation expiry and replay, stale selections and audit redaction. Live Studio pairing and its user interface belong to the Platform phase.

## Release checks

The release verifier checks both ZIP inclusion and the installable manifest for backup classes starting with 4.20.0. Before signing a release, check the install-only files against the known installer sets in `UpdateStorage`. Their fingerprint is SHA-256 over a key-sorted JSON map from relative path to file SHA-256, using unescaped slashes and excluding `release.json` and manifest-listed files. A new set requires review. A mismatch leaves the stage or package on disk.
