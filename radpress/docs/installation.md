# Installation

Batoi Press is designed for FTP deployment to PHP hosting.

## Preferred Layout

Keep these directories outside the public web root when the host allows it:

```text
radpress/
```

`radpress/` contains private app code, config, authored content, data, docs, tests, and themes.

Use `public_html/` as the web root on cPanel hosts.

## File Permissions

The release ZIP declares mode `0644` for files and `0755` for directories.
When uploading by FTP or extracting on the server, verify ownership and modes
before opening the installer. On cPanel with suPHP, PHP runs as the hosting
account. PHP entry points such as `index.php`, `admin.php`, and `install.php`
can return HTTP 500 when group or world writable. Correct these modes through
the hosting file manager or terminal if the installer cannot load.

The PHP account needs write access to config, content, and data, including
their runtime subdirectories. Theme editing needs write access to the theme
store. In-app updates also require PHP to write the managed release files and
create files in their directories. On hosts with a separate PHP account, grant
that account access through ownership, a dedicated group, or an ACL. Use
`0775` and `0664` only where a trusted group needs write access and the PHP
handler permits it. Keep web PHP entry points free of group and world write
permissions. Use host-side deployment when PHP has read-only access to code.

The installer and in-app updater repair legacy `0777` entries under the
standard `radpress/` tree that PHP can chmod. The updater also uses
restrictive staging permissions.
Symlinks, hard-linked files, and deliberate group-writable runtime modes are
excluded from that repair. Check ownership and access for linked storage and
custom paths through the host. Sites upgrading from an older updater with an
HTTP 500 permission error need the hosting-side correction first.

## Installer

The installer entrypoint is:

```text
public_html/install.php
```

When `radpress/config/installed.lock` or an owner account exists, the installer is disabled. Removing the lock alone does not permit replacing an owner. Corrupt account storage requires server recovery.

For a genuinely fresh deployment with no owner and no installation lock, open:

```text
/install.php
```

The installer creates or updates:

```text
radpress/config/site.json
radpress/config/users.json
radpress/config/security.json
radpress/config/installed.lock
```

It also ensures writable runtime directories such as:

```text
radpress/content/media/
radpress/data/backups/
radpress/data/cache/
radpress/data/export/
radpress/data/log/
radpress/data/sessions/
radpress/data/tmp/
radpress/data/versions/
```

## Public homepage checks

Use the final HTTPS address during setup. If a proxy terminates TLS, configure
the trusted web server to pass the secure request status to PHP. Confirm that
the proxy preserves the security headers. Plain HTTP cannot pass the HSTS check.

After installation, run the 13 public homepage checks in Press Studio. Repeat
after activating a theme. Studio needs a public HTTPS origin that serves the
homepage directly with HTTP 200. Localhost and subdirectory URLs require local
verification.

## Finding content and managing widgets

Use **Find in Admin** to open a task, jump to a Settings section or search
Pages, Posts and Media. Outside an editing field, press **Ctrl+K** or
**Command+K** to open the finder. Press **Escape** to close it.

Pages and Posts load 50 records at a time. Media loads 100 files. Select
**Load More** to keep the current filters and see the next batch. If someone
changes the list while you are working, select **Refresh list**.

In **Appearance → Widgets**, add and reorder up to 50 widgets including
Recent Posts. Set **Show publish date** to **Yes** to use the site date
format. For a Versatile post with a sidebar, choose widgets assigned to that
side or to all sidebars. A post with no matching widgets uses the full width.

## Installing and customizing a theme

In **Admin → Themes**, review the pages, posts, collections, media and navigation
in a Studio delivery. Leave **Import demo content and complete design** unchecked
to install the theme alone, or select individual examples. Selecting the complete
demo can change the homepage. Review conflicts and the private preview before
activation.

Owners can use **Customize → Review demo content** later if the verified package
is still available. Press keeps existing records on populated sites and creates
a separate backup for the import. Roll back the import first if you also intend
to reverse the installation. Press stops if a file it needs to restore has changed.

Use **Customize** to choose, preview, save or reset the theme header and footer.
The last ten selections are available for restoration. Shared headers and footers
keep their latest edits. Individual page settings take priority.

On Real Estate 1.2.0, open an imported page in **Pages** and use **Theme sections**
to edit the collections that supply its content. Publish collection changes
separately. Additional page blocks stay in the page editor.

## Local Fonts

In **Settings → Appearance**, upload a WOFF2, WOFF, TTF or OTF font (up to 5 MB,
subject to your server upload limit), then save Settings. One regular face is
active at a time; the browser synthesizes bold and italic. Use a font licensed
for web use. Font collections, SVG fonts and executable uploads are not accepted.
No font-conversion library or additional PHP extension is required.

The uploaded face takes precedence over the configured font family and external
font stylesheet on the public site. The bundled theme uses it automatically;
custom themes must honor the site font-family setting. Fonts use same-origin
asset delivery and `font-display: swap`. Admin-console typography is unchanged.

Replacing a font retains the previous file. **Stop using the local font** restores
the configured fallback settings and also retains the file in Media. Font files
live under `radpress/content/assets/fonts/site/`, are preserved with site content,
and are included in static exports with page-relative URLs. Runtime upload checks
validate container signatures, lengths and table bounds; full font decoding is
performed by the browser.

## Date and Time Display

In **Settings → Localization**, choose the site timezone, Date Format and Time
Format. Presets include day/month/year and ISO-style dates, and 12- or 24-hour
times. Select **Custom** for PHP date-format characters; previews update as you
type and use the selected timezone. Save Settings to apply the preferences.
Formats are limited to 80 bytes; literal letters require backslash escaping.
Month and weekday names remain English; no optional internationalization library
is required. Existing sites keep `M j, Y` and `H:i` until changed.

The bundled theme and human-facing admin timestamps use these preferences.
Custom themes using `bp_date()` also inherit them; `bp_time()` formats a time.
Both helpers return plain text that templates must escape for HTML. Stored dates,
scheduling inputs, feeds, API values and exported machine timestamps retain their
original formats.

## Release Package Notes

A release ZIP should contain the runtime files needed for FTP upload:

```text
public_html/
radpress/
README.md
LICENSE
```

Do not include generated runtime state in release packages:

```text
radpress/config/installed.lock
radpress/data/backups/*.zip
radpress/data/cache/*
radpress/data/export/*.zip
radpress/data/log/*.jsonl
radpress/data/sessions/*
radpress/data/tmp/*
radpress/data/versions/*
```

Keep `.gitkeep` and `.htaccess` files in protected runtime directories so uploads preserve the expected folders and deny direct access on Apache-compatible hosts.

Installers should use the verified ZIP attached to the corresponding GitHub release or published through the stable manifest.

## Static Export Notes

The Static Export admin workflow generates a ZIP containing published pages, published posts, the blog index, uploaded media files under `media/`, `sitemap.xml`, and `feed.xml`.

Each generated package is verified after creation. The verification checks expected static paths, rejects unsafe archive entries, and reports status on the export completion screen.

## Asset delivery and hosting performance

PHP public asset routes stream in 64 KiB chunks, with HEAD, ETag/Last-Modified,
conditional GET, and single byte ranges. Valid ranges return 206; unsatisfiable
ranges return 416 with the total size; matching validators return 304. Malformed
or multiple ranges are ignored with a full 200 response. If-Range mismatch also
returns 200. HEAD ignores Range and emits the full representation headers only.
File responses have an empty `Response::content()`; callers should use `send()`.
Existing path restrictions, MIME handling and private preview controls remain.

An optional integer `asset_cache_max_age` in the existing `site.json` config sets
mutable public asset freshness in seconds (3600 by default, capped at 86400), always
with revalidation. Set it to 0 to revalidate on each use.
Only theme URLs whose `h` parameter matches their current SHA-256 fingerprint
receive one-year immutable caching. Filename suffixes and library versions are
not assumed to identify content. Responses vary on Cookie and Authorization.
With cookies, browsers can privately reuse public theme styles, scripts, fonts
and images for up to 600 seconds. The bundled Hosting Health checklist uses
the same private cache limit. This also applies to query-free public images
and styles under `/assets/images/` and `/assets/styles/` for visitors with
only Google Analytics cookies (`_ga` and `_ga_*`). A shorter site setting
applies to all three cases. For visitors with only these analytics cookies,
a verified fingerprint on a public theme asset permits one year of private
immutable caching. Zero disables cookie-based reuse, including this exception.
Requests with authorization headers and other asset
requests with cookies use `private, no-store`. Admin responses are
private and non-stored. Direct files served by Apache/CDN use hosting policies,
not these PHP policies.

The strong ETag hashes the opened representation in bounded memory, using xxh128
when available for ordinary assets and SHA-256 for theme fingerprints/fallback.
These are response validators, not signature/trust decisions. Even HEAD/304/range
requests currently read the file for validation; benchmark large-video workloads
before rollout. Concurrent in-place modifications by external FTP software are
outside the atomic application replacement contract.

Admin → Hosting Health reuses updater runtime checks and reports PHP extensions,
Sodium, ZIP, OPcache, writable directories and application cache policies. It is
restricted to owners/admins and makes no outbound diagnostic requests. Compression
and actual proxy/static-file headers require browser inspection; the view reports
“not verified” rather than guessing. Optional encoders and OPcache are separated
from blocking runtime or operation prerequisites.

### Public page cache

Settings → Performance → Public page cache is off by default. Enable it only
for themes that serve identical HTML to anonymous visitors. Leave it off for
personalized themes, external data feeds or custom code that varies by request.
Use the exact public Base URL, including the scheme and any installation path.
Keep `radpress/data/cache` writable and outside the public directory.

An eligible first GET returns `X-Press-Cache: MISS`. A repeat visit without
cookies can return `X-Press-Cache: HIT` for up to 60 seconds. The header is
absent on bypass. Authorization, query strings, forced refreshes, active plugins,
maintenance, commerce and private routes bypass reuse. Cookies and forms
also bypass reuse by default.

On sites where analytics never changes the HTML, set
`public_page_cache_analytics` to `true` in `site.json` to let visits carrying
only the Google Analytics cookies described above read an existing anonymous
entry. These visits cannot create or refresh entries. Other cookies still
bypass the cache.

The cache checks source changes and publication schedules on each lookup.
It stores up to 129 entries of 512 KiB each. Validation stops above 8,192
entries or 16 MiB of source files. Large sites and slow disks can make these
checks expensive. Compare hits and misses with caching off before enabling it.
Turn it off and clear the runtime cache from Admin to revert.

On busy sites, optionally set `public_page_cache_paths` in `site.json` to an
array of exact route paths such as `["/", "/about"]`. Other routes skip
inventory validation and render normally. An empty array bypasses all routes.
Omit the setting for automatic eligibility of pages and articles. To include
the first page of a public post archive, list its exact path, such as `/blog`.
Only the standard Press category filter can appear as a form on a cached
archive. Filtered requests, pagination queries and additional forms bypass reuse.

Custom themes receive complete related posts by default. If the article
layout and widgets use only metadata for recent, previous and next posts,
set `related_post_bodies` to `false` in `site.json` to skip those body reads.
Set it to `true` for customized default layouts that require those bodies.

### Public compression and images

Batoi Press negotiates gzip for eligible public HTML and XML with PHP zlib,
including visits with only the analytics cookies described above. Admin,
private and authenticated HTML, CSRF fields and byte ranges stay excluded.
PHP-served CSS and JavaScript from 1 KiB through 1 MiB can also use gzip.
Set `public_compression` to `false` in `site.json` if the host manages this.
For direct static files, the bundled Apache configuration uses mod_filter and
mod_deflate for CSS and JavaScript. Updates preserve `public_html/.htaccess`.
Merge the static compression block into the existing file if the host permits
it, or configure compression on the server or CDN. Verify Content-Encoding and
Vary on the actual assets after deployment.

Native carousel images keep their original URLs and explicit loading settings.
Batoi Press gives the first visible carousel image priority when it is the first
content image and defers inactive slides without explicit loading settings.
Published pages can use WebP variants for existing local JPEG and PNG images.
Where PHP GD supports WebP, public requests can prepare one eligible image at a
time for later requests. On CPU-limited hosts, set `generate_webp_on_request`
to `false` in `site.json` and prepare new variants in Media. Existing variants
continue to work. Originals remain available, including on hosts with
read-only media storage. Page-level hero and lazy-loading settings are available
in the editor.

For offline preparation, call `ImageVariants::generate()` with
`extendedWebp: true` on the configured instance. This adds 192, 640 and
800 pixel WebP options where the source is large enough and encoding saves
space. Ordinary requests retain the standard generation budget. The image
and its preload share the available widths. Keep the original available
when only a small thumbnail fits the size budget.

### Search metadata and crawl files

The configured site URL determines canonical URLs and sitemap entries. Public
GET and HEAD requests on the matching www or non-www alias redirect to the
configured host. The configured homepage also redirects from its page URL to
the site root. Existing admin and API URLs continue to work on their host.

The generated robots file points to the sitemap. On Apache, an existing static
robots file takes precedence. For a subdirectory installation, configure the
host's root robots file to advertise the sitemap. The renderer fills missing
search metadata from the page and site settings, while themes can supply their
own tags. The defaults take effect when the application renders the site.

## Major-upgrade hosting contract

This development line requires supported PHP 8.3+ with native JSON, sessions, hashing, filters, password hashing and secure random support. Reliable local locking and rename are required. No database, Composer command, Node, shell, cron, external identity provider or network access is required for local publishing. Release dependencies/assets arrive prebuilt; Firebase JWT loads only for optional OAuth.

Installer and Hosting Health use the same capability registry. DOM enables rich HTML editing; without it new content is stored as escaped plain text with an editor notice. Fileinfo is required for new uploads; GD is optional for derivatives. ZIP enables package/archive features. Sodium is required for signed automatic updates; use verified manual deployment when unavailable, never unsigned update fallback. Encrypted-secret features require Sodium or OpenSSL AES-256-GCM. Existing Sodium v1 secrets still need Sodium. cURL enables remote adapters; mbstring improves multilingual case folding; neither is a core install requirement.

Data Collections use private JSON and support CSV on the core hosting profile. XLSX is available when PHP has ZIP, DOM, XMLReader, libxml, and Fileinfo. Hosting Health shows Excel availability. The required library ships with the release and loads on demand.

Forms and Webhook delivery are optional, default-off modules under Admin → Plugins. Queued form email and webhook jobs require encrypted storage. Ordinary contact forms remain on their existing delivery path. An optional cron/CLI runner can process one queued job per invocation; without it use Forms → Process next delivery. Public requests never drain the queue.

Private storage must remain outside the document root or be denied by verified server rules. On Nginx, set the root to public_html; Apache .htaccess protections are not Nginx protections. Do not assume a health screen proves HTTP access is denied. Test direct requests to configuration, sessions, logs and backups on the actual host.

Plugin and form package contracts, recovery and delivery operation are documented in [Plugin SDK and custom forms](plugins.md).

### Restricted-function verification profile

`php radpress/tests/minimal_runtime.php` verifies local login, publishing, rendering and store-only forms using private synthetic data, and checks that optional Composer dependencies stay unloaded. A stricter local profile can run:

```sh
php -n -d pcre.jit=0 -d disable_functions=curl_init,sodium_crypto_sign_verify_detached,sodium_crypto_aead_xchacha20poly1305_ietf_encrypt,sodium_crypto_aead_xchacha20poly1305_ietf_decrypt,openssl_get_cipher_methods,openssl_encrypt,openssl_decrypt,imagecreatetruecolor,mb_strtolower,mb_stripos radpress/tests/minimal_runtime.php
```

This tests unavailable functions and fail-closed integration activation. It does not remove compiled-in DOM/Fileinfo/ZIP classes, replace shared-host filesystem tests, or establish measured coverage of the hosting market. Validate those environments separately before release.

### Server configuration examples and migration

The official [PHP support schedule](https://www.php.net/supported-versions.php), checked on 2026-10-04, lists PHP 8.3 security support through 2027-12-31, 8.4 through 2028-12-31 and 8.5 through 2029-12-31. Local focused fixtures pass on 8.3.30 and 8.5.2; the complete local suite runs on 8.4.17. This is not measured shared-host market coverage. Older sites should back up private content/configuration and custom code, switch both web and CLI PHP to a supported version, then follow the verified upgrade/recovery procedure. Keep the prior runtime and backup available for rollback.

Apache should use the release's `public_html` as its document root, with its shipped rewrite rules enabled:

```apache
DocumentRoot /srv/press/public_html
<Directory /srv/press/public_html>
    Require all granted
    AllowOverride All
</Directory>
```

A corresponding Nginx server excerpt is below. Replace the root and PHP-FPM socket with host-provided values. Keep private `radpress` outside this root and do not create aliases into it.

```nginx
root /srv/press/public_html;
index index.php;
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~ ^/(index|admin|install)\.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.4-fpm.sock;
}
location ~ \.php$ { return 404; }
location ~ /\. { deny all; }
```

These are configuration examples, not executed Apache/Nginx acceptance. On the actual installation verify public pages, authenticated administration and the installer lock, then confirm direct requests for configuration, session, submission, queue, log, backup and staged files return 403/404 with no private body. Test root/subdirectory routing and HTTPS cookie behavior after any proxy configuration change. Never expose private folders to make asset URLs work.


## Editorial maintenance mode

Settings → **Maintenance mode** can temporarily replace public pages with a
selected static page or the built-in notice. The selector excludes Trash but
includes drafts: selecting a draft explicitly makes that page's content visible
to visitors while maintenance is on. Other drafts remain private. Visitors get
HTTP 503, Retry-After, no-store and noindex headers; media and theme assets remain
available, and admin sign-in stays accessible. Active authenticated owners and
administrators see the normal site with private/no-store preview responses.

This setting is independent of the updater's operational maintenance lock. The
updater lock always takes priority, including for administrators. Disabling
editorial maintenance restores public routing without changing page status,
content, theme or domain. A separately hosted static export is not controlled by
this runtime setting.
