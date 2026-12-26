# Batoi Press

Batoi Press is a secure, database-free CMS and publishing engine aligned with Batoi RAD. It runs on standard PHP hosting and supports FTP deployment and cPanel-style `public_html` web roots.

## Features In This Build

- Development toward **5.0** now includes default-off Stripe Checkout commerce, transactional product pricing/stock, a portable UIF theme generator and plugin developer tooling. Start with the [documentation index](radpress/docs/README.md). These changes remain in development and have not been published as a 5.0 release.
- The current stable release, [4.21.0](radpress/docs/releases/v4.21.0.md), adds automatic Content Security Policy management and owner review in **Admin → Security**.
- Recoverable page/post Trash, OG/Twitter metadata, UIF footer icons and reliable progressive blog loading.
- Configurable `public_html` web root.
- RAD-aligned engine under `radpress/`.
- JSON configuration.
- HTML page and post bodies with adjacent JSON metadata.
- Default theme.
- Public routes for `/`, `/about`, `/blog`, `/blog/first-blog-post`, `/sitemap.xml`, and `/feed.xml`.
- Business-ready authenticated admin console at `/admin`.
- Governed editorial workflows for pages, posts, media, professional menus, settings, users, machine connections, security, cache, static export, updates, audit log, and integrated Batoi AIF.
- Searchable admin lists for pages, posts, media, users, and audit review.
- Browser installer at `/install.php`; after installation it creates `radpress/config/installed.lock`.
- Cache clear, static export, and update-check admin surfaces.
- Bundled Batoi UIF primitives for admin and installer UI.
- Integrated, opt-in Batoi AIF authoring assistance with a private offline provider, bounded context, explicit human review, and no publish authority.
- Scoped JSON API at `/api/v2` with safe reads, revisioned/idempotent page/post draft writes, explicit publishing, filtering, cursor pagination, stable errors, ETags, and request correlation.
- Streamable HTTP MCP endpoint at `/mcp` with governed reads/writes, citation-ready search/fetch results, personal tokens, and an external-OAuth resource-server boundary.
- TOTP MFA and recovery, encrypted secrets, session inventory/revocation, security headers, upload signature validation, and signed releases.
- Non-executing theme compatibility inspection with explicit compatible, repairable, convertible, and unsafe classifications plus a governed Batoi Platform Build conversion handoff.

## Requirements

- PHP 8.3 or newer for this major-upgrade development line. Optional extensions enable additional features; local publishing needs no database or Composer command on the server.
- Apache with rewrite support for clean URLs, or query-string fallback through `index.php?route=/about`.
- No database, Node.js, Docker, Composer, Git, or CLI access is required for runtime.

## Local Run

```sh
php -S 127.0.0.1:8081 -t public_html
```

Then open:

- `http://127.0.0.1:8081/`
- `http://127.0.0.1:8081/about`
- `http://127.0.0.1:8081/sitemap.xml`

For first-run setup, open:

- `http://127.0.0.1:8081/install.php`

## FTP Installation

Upload `public_html/`, `radpress/`, `README.md`, and `LICENSE` to the host. Point the web root to `public_html/` when the host allows it. Keep `radpress/` outside the public web root when possible; otherwise the included `.htaccess` files deny direct access on Apache-compatible hosts.

Open `/install.php` in a browser and create the owner account.

## Directory Permissions

Use mode `0644` for files and `0755` for directories on cPanel and other hosts
where PHP runs as the hosting account. Verify these modes after FTP upload or
ZIP extraction. The PHP account needs write access to:

```text
radpress/config/
radpress/content/
radpress/data/
```

Theme files under `radpress/theme/` must be readable. Theme editing also
requires write access there. See the [installation guide](radpress/docs/installation.md)
for shared PHP accounts, automatic updates, and permission recovery.

## Directory Model

- `public_html/` is the browser-facing web root.
- `radpress/` is the private RAD-aligned application root.
- `radpress/core/` contains the reusable Batoi Press engine.
- `radpress/app/` is reserved for site-level modules and hooks.
- `radpress/config/` stores JSON configuration.
- `radpress/content/` stores page/post HTML bodies and JSON metadata.
- `radpress/data/` stores cache, logs, sessions, backups, versions, and exports.
- `radpress/uif/` stores native UIF metadata and component notes.
- `radpress/aif/` contains the integrated AIF service, guarded provider adapters, and assisted-authoring actions.
- `radpress/theme/` stores render templates and theme assets.

Empty `bin/`, `ms/`, and `vendor/` directories are intentionally omitted from MVP. Add them only when a concrete CLI, RAD module-service, or bundled dependency requirement exists.

## Content Format

Each page or post is stored as a directory containing:

```text
meta.json
body.html
```

This keeps metadata structured and content human-readable.

## Stable Contract

Batoi Press 2.0 preserves the stable content, route, theme, installer-lock, and deployment contracts established in 1.0 while adding compatible workflow metadata and signed update trust.

## Security Notes

Batoi Press uses password hashing, TOTP MFA, encrypted secrets, bounded file-backed sessions with inventory/revocation, CSRF tokens, rate limiting, MIME/signature upload validation, browser security headers, audit logs, Ed25519-signed updates, and installer locking through `radpress/config/installed.lock`.

## Admin Setup

The installer creates the first owner user in `radpress/config/users.json`. After installation, use `/admin/login` to manage pages, posts, media, menus, settings, users, cache, static export, and updates.

## Admin Console

The dashboard shows published content, drafts and work awaiting review. Use **Find in Admin** or press **Ctrl+K** (**Command+K** on macOS) outside an editing field to find tasks and search content. The sidebar shows the destinations available to your role.

- **Content** groups Pages, Posts, Media, Collections, Forms, Comments and Proposed changes.
- **Appearance** groups Themes, Menus and Widgets.
- **Store** groups Products, Orders when enabled, and Commerce.
- **Site** groups Settings, Plugins, Connections, Social Publishing and Batoi AIF.
- **Administration** groups Users, Security, Updates, Backups & Recovery, Cache, Hosting Health, Static Export and Audit Log.

Collapse the sidebar for more editing space. Press remembers this preference in your browser for each installation. On a phone, open **Menu** to navigate. Select your initials to access account security or log out.

Pages and posts use structured list screens, publication badges, preview links, and editor panels for content, publishing, and SEO. Pages can select manifest-declared layouts, with bundled templates for standard content, landing pages, contact pages, and presentation-ready shop, product, cart, checkout, and customer-account journeys. Media organizes images, documents, multimedia, custom styles, and scripts into typed paths while preserving existing `/media/` URLs. Owners and admins can install versioned frontend library ZIPs with dependency-preserving manifests, activation controls, and automatic public CSS/JS loading. Menus use stable item IDs, typed links, validated hierarchy, revision checks, drag/drop and button reordering, structural preview, theme-declared primary/footer locations, dropdowns, nested child menus, and responsive mega menus; the legacy `Label|/url` import remains available. Settings are grouped by identity, branding, URL, localization, editor configuration, and theme; branding supports text, logo, and logo-plus-text public header modes. Theme management supports validated manifests, bundled assets, activation, multi-layout preview, upload/upgrade, and constrained template editing. Users show roles, creation dates, account status, filtering, edit flows, password reset, and disable/reactivate controls with owner safeguards.

Data Collections let teams define fields, edit records, preview bulk CSV and XLSX imports, and publish directory, list, card, or table views through page blocks. See the [Data Collections guide](radpress/docs/content-format.md#data-collections).

Admin routes are role-aware. Owners and admins have full access. Editors can manage pages, posts, media, menus, and Batoi AIF assist, plus records in collections where they have been enabled. Authors can use post workflow routes for posts assigned to their username. Viewers can access only the dashboard. Blocked route and post ownership attempts return a 403 page and are written to the audit log.

Operations are separated from publishing work. Static Export renders through the active theme and creates verified downloadable ZIP packages containing the public shell, branding, application assets, theme assets, typed assets, complete library dependency trees, and legacy media at their stable public paths. Cache explains safe maintenance actions and runtime directory status. Updates shows the installed version and available releases, and lets you stage a package or create a backup. Audit Log provides paginated search, filters, CSV/JSONL export, and retention cleanup with a 90-day minimum while recording authenticated admin views, actions, downloads, semantic changes, outcomes, and safe request details.

## Installer Lifecycle

After a successful install, `radpress/config/installed.lock` disables the installer. An existing owner also closes setup, even if that lock is removed. Account recovery requires controlled server access; browser setup cannot replace an existing owner.

## Updates

The default stable update manifest is:

```text
https://www.batoi.com/pub/press/latest.json
```

Batoi Press can authenticate the Ed25519-signed release index and internal package manifest, verify the ZIP and every installable checksum, stage a package, create a backup, apply manifest-listed files in maintenance mode, clear cache, run health checks, roll back automatically after failed checks, and restore manually from a selected backup ZIP.

Use [Backups & Recovery](radpress/docs/update-recovery.md) to check archive integrity, protect a copy or review files before deletion. Automatic cleanup is off by default. Only an owner can download or restore a backup. Press creates a safety copy before replacing files.

## Release Packages

Release ZIPs should include `public_html/`, `radpress/`, `README.md`, and `LICENSE`, while excluding generated runtime files such as sessions, cache, backups, exports, logs, and `radpress/config/installed.lock`. See `radpress/docs/installation.md` for package notes.

Every repository release increments `radpress/config/update.json`. The resulting verified ZIP is attached to the matching GitHub release and published through the stable update manifest.

The generated files are:

```text
dist/batoi-press-{version}.zip
dist/latest.json
dist/latest.json.sig
dist/release-public-keys.json
```

`latest.json` is published to:

```text
https://www.batoi.com/pub/press/latest.json
```

Versioned ZIP packages are published to:

```text
https://www.batoi.com/pub/press/releases/batoi-press-{version}.zip
```

## Release Publication

Official packages are attached to versioned GitHub releases and mirrored through the stable update manifest. Check the published SHA-256 value before installing a package.

## Theme Development

Themes live under `radpress/theme/{theme-name}/` with PHP layouts and optional bundled files below `assets/`. The active theme is configured in `radpress/config/site.json`; declared theme files are served from `/theme-assets/{theme}/{path}`. See `radpress/docs/theme-development.md` for the manifest and template-context contracts.

The bundled Batoi Versatile theme supports corporate, service, editorial, campaign, and ecommerce presentation pages. Ecommerce templates provide the public experience layer; inventory, payments, tax, shipping, customer authentication, and order processing require an external integration or a future commerce module.

## Batoi UIF and AIF

Batoi UIF primitives are bundled locally under `public_html/assets/uif/` and documented in `radpress/docs/uif-aif.md`.

Batoi AIF is the integrated, opt-in outbound intelligence layer. It is disabled by default through `radpress/config/aif.json`; an owner can enable the bundled offline local provider for content health, SEO, summary, tag, and outline assistance without sending content over the network. External providers remain disabled until explicitly configured and approved. Page and post editors require human review before applying suggestions, and AIF has no publication authority. The inbound JSON API and MCP interface remain provider-neutral and do not call an AI model. See `radpress/docs/uif-aif.md` and `radpress/docs/machine-interfaces.md` for configuration, security, and protocol contracts.

## Roadmap

See `radpress/docs/roadmap.md`.

## License

MIT License.

## Contributing

Keep runtime requirements minimal, avoid database dependencies, preserve the JSON and HTML content model, and update tracked documentation when implementation status changes.
