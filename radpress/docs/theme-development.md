# Theme Development

Themes live under:

```text
radpress/theme/{theme-name}/
```

The default theme uses PHP layouts:

```text
base.php
page.php
post.php
blog.php
archive.php
404.php
landing.php
shop.php
product.php
cart.php
checkout.php
account.php
contact.php
```

Theme layouts receive sanitized content and metadata from the engine plus normalized `$theme` and `$branding` contexts.

## Manifest And Assets

`theme.json` uses schema version 1. Existing minimal manifests remain compatible. Themes can declare ordered CSS and JavaScript entry points below their own `assets/` directory:

```json
{
  "schema": 1,
  "slug": "example",
  "name": "Example",
  "version": "1.0.0",
  "author": "Example Studio",
  "supports": ["pages", "posts", "menus", "seo", "brand_logo"],
  "menu_locations": {
    "primary": "Primary navigation",
    "footer": "Footer navigation"
  },
  "assets": {
    "styles": [{"file": "css/theme.css", "media": "all"}],
    "scripts": [{"file": "js/theme.js", "defer": true}]
  }
}
```

`menu_locations` declares the named, independently revisioned menus available
to administrators. Location keys use lowercase letters, numbers, underscores,
and hyphens. Existing themes without the field retain a compatible `primary`
location backed by `content/menus/main.json`. The bundled theme also declares
`footer`, backed by `content/menus/footer.json`, and renders its nested groups
without requiring JavaScript.

Themes may declare additional page templates in the manifest. Existing themes without this field continue to expose the standard page template.

```json
"page_templates": {
  "page": {"label": "Standard Page", "layout": "page"},
  "landing": {"label": "Landing Page", "layout": "landing"},
  "shop": {"label": "Shop / Collection", "layout": "shop"}
}
```

Template keys and layout names use lowercase letters, numbers, underscores, and hyphens. Declared layouts must exist below `layouts/`. Missing or unsupported selections fall back to `layouts/page.php`.

Bundled files resolve from `/theme-assets/{theme}/{path}`. Use `bp_theme_asset('images/example.webp')` inside a template instead of calculating filesystem or public paths. Keep site-owned logos and content images in the typed site asset store, and keep reusable third-party packages in Media Libraries.

### Browser permissions in Press 4.21

Keep scripts and styles in the theme's declared assets. Existing themes can
use automatic CSP assessment without changing their manifests. Press inspects
the package offline, follows local CSS and JavaScript imports, and calculates
hashes for literal inline scripts in trusted layouts and partials. It does
not execute templates or download third-party resources during inspection.

Suppose a gallery on `/work` uses a vendor stylesheet. Add this optional
`security` section to the existing `theme.json`. In this example the theme
contains `layouts/page.php` and `assets/css/theme.css`. The latter imports
the stylesheet. The declaration requests access. It does not load the resource.

```json
{
  "security": {
    "schema": 1,
    "dependencies": [
      {
        "type": "style",
        "source": "https://cdn.example.org/gallery/2.1/gallery.css",
        "component": "assets/css/theme.css",
        "purpose": "Display the project gallery",
        "required": true,
        "layouts": ["page"],
        "pages": ["/work"]
      }
    ]
  }
}
```

| Field | How Press uses it |
| --- | --- |
| `type` | Use `script`, `style`, `image`, `font`, `media`, `frame`, `connect`, `worker`, `form` or `manifest`. Press selects the CSP directive. An optional `directive` must match. |
| `source` | Use the exact HTTPS host and path. Omit query strings, fragments, credentials and wildcards. A path ending in `/` covers that directory. Use `assets/…` for a packaged file. Press checks that it exists and matches the resource type. |
| `component` | Name the existing theme file requesting access, relative to the theme root. Use the file containing the reference, including for nested CSS imports. |
| `purpose` and `required` | Describe the feature in at most 180 bytes. Set the Boolean to `false` only if the feature can work without the resource. A required pending permission stops activation. An optional one remains unavailable until approved. |
| `layouts` and `pages` | Optional lists of up to 32 layout names and site-relative paths each. Both conditions apply when both are present. Omit the installation prefix. A reference in `layouts/contact.php` defaults to the contact layout. Shared components such as `layouts/base.php` have no default page restriction. |
| `integrity` | Optional `sha256-` followed by the base64 digest. Press verifies packaged files. For external resources, apply the matching browser integrity attribute and configure CORS with the provider. Press has no remote bytes to verify. |

Use up to 64 dependencies and 64 integration names. Press derives provenance
and approval status locally. The manifest cannot set them, add raw directives,
change enforcement or supply an inline script hash.

**Integration names.** A theme can request a service using, for example,
`"integrations": ["maps"]` inside `security`. Use individual dependency records
when a feature needs narrower page or layout restrictions.

- Press recognises Google Maps embeds (`maps`), Google Fonts (`fonts`),
  standard and privacy-enhanced YouTube (`youtube`), `vimeo`, `facebook`,
  `instagram` and `linkedin`. Only the registered resource types and paths
  qualify. A frame permission does not authorise a provider's scripts.
- Configure built-in Analytics, reCAPTCHA, Maps, fonts and hosted checkout
  through the installation settings. Theme declarations for `analytics`,
  `gtm`, `recaptcha`, `adobe-fonts`, `stripe` and `stripe-elements` request
  separate permissions. Review each Tag Manager tag and its destinations.
- `batoi-uif` uses local assets. `batoi` server connections do not require
  browser access. For a different CDN or service, declare the exact source.
  Include dependencies loaded by remote stylesheets, such as web fonts.
- Press permits its pinned MathJax loader for prose that contains TeX
  delimiters. A theme requesting `mathjax` separately requires approval.

Use `Response::withInlineScript()` only for trusted application code, passing
the exact script body without tags. For request-specific code, first call
`withScriptNonce()`, use that response's escaped `scriptNonce()` in the
trusted script tag and return the same response with `withContent()`.
Press bypasses the public cache for nonce responses. Never copy a nonce to
every script tag or register a script extracted from arbitrary HTML.
See [CSP Level 3](https://www.w3.org/TR/CSP3/) for browser processing rules.

**Migrating a theme.** Move event attributes and `javascript:` links into a
local script using `addEventListener`. Replace dynamic script generation and
`eval` with static functions. Pass values through escaped data attributes.
Content, comments, query strings and browser reports cannot grant permissions.
For URLs determined at runtime, check the destination and declare the fixed
service path. The analyser reports uncertain references for review. Static
assessment cannot establish every runtime dependency.

Keep PHP templates and `theme.json` within 512 KiB each, CSS, JavaScript and
SVG within 2 MiB each, total analysed text within 8 MiB and nested imports
within eight levels. Reduce long policies by hosting assets locally.

### Data attributes in saved HTML

Press preserves CSS class names on supported HTML elements. Built-in UIF
presentation attributes are accepted according to their component's element
and value rules. For example, an expandable table uses a
`data-uif-table-view` wrapper with one `data-uif="table"` and a
`type="button"` control with `data-uif-table-expand`.

For tabs, place each `data-uif-role="tab"` button and its corresponding
`data-uif-role="tabpanel"` inside a `data-uif="tabs"` container in one HTML
block. An overlay button can use `data-uif-action="open"` with
`data-uif-target="#details"` when the matching supported overlay and a unique
`id="details"` are in the same block. Press scopes the saved selector to content
overlays so it cannot operate theme controls.

In Press Admin, open **Themes → Edit active theme → Theme Manifest** to declare
additional attributes in `theme.json`. For a signed deployment, include the
updated manifest in the signed theme package and activate it through **Themes**.
Save the manifest before saving markup that uses the attributes.

```json
"content_data_attributes": {
  "data-theme-example-layout": {
    "elements": ["section", "article"],
    "type": "enum",
    "values": ["wide", "compact"]
  },
  "data-theme-example-columns": {
    "elements": ["section"],
    "type": "integer"
  }
}
```

Use a stable `data-theme-<namespace>-<name>` name across theme versions.
Each rule lists the supported elements explicitly. Value types are `enum`
(one of the declared tokens), `token` (up to 64 letters, digits, underscores,
or hyphens), `integer` (up to six digits, optionally negative), `boolean`
(`true` or `false`), and `text` (up to 256 UTF-8 bytes of plain text).
Theme scripts should treat these values as content input and use text or
typed DOM APIs when consuming them.

The active theme's declarations apply when content is saved and rendered.
Copy the declarations to successor themes that use the same markup. The
theme namespace keeps UIF actions, endpoints, and Press runtime attributes
under their existing validation rules.

## Versioned compatibility contract

`contract` defaults to `1.0.0` for legacy manifests; other contract versions are rejected until supported. Optional `compatibility.php` and `compatibility.press` use three-component `min` and `max_exclusive` bounds. An incompatible theme remains available for inspection but public rendering returns 503 before executing its layouts. Review compatibility in Themes and preview before activation.

Optional `tokens.light` and `tokens.dark` provide palette defaults using the names in `Appearance::LABELS` and six-digit hexadecimal colors only. Site palette settings override theme defaults. Optional `partials` lists required names: `email`, `block-posts`, `block-gallery`, `block-products`, `block-widget`. Declared files must exist; undeclared partials retain bundled fallbacks. Their PHP paths are respectively `partials/email.php` and `partials/blocks/{posts,gallery,products,widget}.php`.

For an existing custom theme, first retain its layouts/assets and omit new optional declarations. Add bounds after testing supported PHP/Press versions; add palette defaults and required partials incrementally. Theme upgrades do not rewrite site content, custom templates or palette settings. Native theme PHP is trusted executable code.

## Template Context

`$branding` includes `display`, `site_name`, `logo_url`, `logo_alt`, and `favicon_url`. A theme should support `text`, `logo`, and `logo_with_text` display modes and fall back to the site name when no valid logo is available.

For Exchange and prompt-generated themes, include a square `favicon.png` or `*-site-icon.png` in the signed media inventory. Keep it within 1 MB and 4096 pixels per side. Press prefers this file, then a square brand icon or logo. If none qualifies, Press creates a local icon from the theme initial.

Private preview shows the proposed favicon. Activation sets it in Press Admin even for a theme-only installation. An owner-uploaded favicon takes priority. The public page and `/favicon.ico` use the same setting. Rolling back restores the previous setting.

`$theme` includes normalized manifest metadata, declared assets, validation status, and errors. The renderer injects declared asset tags; layouts should not duplicate those entry points.

Page layouts also receive `$latestPosts`. It is an empty array unless the page enables its Latest posts section; otherwise it contains up to the page's configured limit of newest published posts. Custom themes can render this collection directly. The bundled Standard and Landing layouts use `partials/latest-posts.php`.

### Website search

Website search is enabled on fresh browser installations. On an existing site,
open **Settings → Website search**, enable it, and save. Versatile adds a Search
link to the main navigation. For a custom theme that uses Press menus, add a
link to `/search` under **Menus**. In a custom PHP header, use
`bp_url('/search')` to build the link. Press renders the bundled results layout
inside the active theme. A theme can override it with `layouts/search.php`,
which receives `$search` with `query`, `results`, `count`, `page`, and
`lastPage`. Each result has a `title`, `type`, `excerpt`, and site-relative
`path`.

The implementation uses a server-rendered GET form and searches live pages,
posts, and published products. Titles rank above matches in the summary, body,
or headings of standard page blocks and grid cells. Search works with
subdirectory installations and requires a running Press installation. Static
exports omit Versatile's built-in Search link.

Implementation and verification plan:

1. Add an installation setting with a check for existing pages, archives, and
   public files at `/search`.
2. Build the public route from the existing repositories and visibility rules,
   with ranked, paginated results and no indexing of query URLs.
3. Add the Versatile navigation link and a reusable results layout. Verify
   enabled and disabled states, custom themes, nested URLs, and draft exclusion.

Chrome verification covered desktop, mobile dark mode, JavaScript disabled,
pagination, and enabling and disabling search from Settings. PHP regression
coverage includes the custom theme fallback, subdirectory links, published
content rules, and existing `/search` routes.

The Admin Themes preview supports home, standard, landing, ecommerce, post, blog, archive, and 404 layouts without activating the candidate theme. Static export uses the same page-template resolver and copies active-theme assets to matching public paths.

### Collection layouts

A theme can provide a custom layout by declaring a key and label in `theme.json` and adding a corresponding PHP partial. The following declaration uses `partials/collections/member-directory.php`.

```json
"collection_layouts": {
  "member-directory": "Member directory"
}
```

Place `cards.php`, `list.php`, or `table.php` in the same directory to override a built-in layout. The partial receives `$title`, `$layout`, `$fields` (selected field keys, labels, and types), `$items` (filtered and ordered records containing the selected public values), `$site`, and `$escape`. Escape displayed values and attributes and use `bp_url()` for site-relative links. Values are strings or null, with dates in ISO format and numbers in canonical decimal form. Match on a field key such as `$item['name']` for custom markup.

Owners and admins can edit available collection layouts in **Theme Templates**. A declared custom layout uses the bundled cards until its PHP file is available. Use **Collections → Preview draft** to check the layout against sample records. Page blocks choose the layout independently of the stored collection.

## Integrating the 2.3 Appearance and Widget Features

The bundled default theme (Batoi Versatile 3.2.0) implements these features.
Saving their Settings values does not automatically change a custom theme.
Integrate them into the theme's existing shell and declared assets; do not load
a second copy of the default shell or overwrite a site-owned theme.

| Feature | Custom-theme integration contract |
| --- | --- |
| Palette | Emit `Batoi\Press\Core\Appearance::css($site)` in a style element and consume its validated CSS variables in the theme stylesheet. Tokens are `--bp-body-bg`, `--bp-header-bg`, `--bp-footer-bg`, `--bp-link-hover`, `--bp-header-text`, `--bp-body-text`, `--bp-primary-button`, `--bp-secondary-button`, `--bp-primary-hover`, and `--bp-secondary-hover`. |
| Appearance mode | Validate `appearance_mode` against `light`, `dark`, and `system`, then set `data-bp-color-mode` on the root element. Respect system preference for `system`. |
| Visitor switch | Honor `show_theme_toggle`. Adapt the default script's `data-bp-mode-toggle` handler, pressed state, and optional `bp-color-mode` local-storage preference. Keep the control hidden until JavaScript initializes. |
| Footer | Read `footer_top_columns` and `footer_bottom_columns` as integers clamped to 1–4; retain responsive stacking. Escape `footer_text` and `footer_bottom_text`. Parse `footer_icon_links` with `Appearance::footerLinks()`, escape labels/icons, and localize URLs with `bp_url()`. Icons are text, not trusted HTML. |
| Load More | Honor `posts_load_more`. The default script expects a `data-bp-load-more` container, `.bp-post-grid > .bp-post-card`, and `.bp-pagination a[rel="next"]`. Preserve ordinary pagination without JavaScript and after a failed fetch. Use the supplied `archivePath`, not a hard-coded `/blog` path. |
| Scroll to top | Adapt `data-bp-scroll-top` behavior from the default script: hide on non-scrollable pages, honor reduced motion, and provide keyboard focus handling. |
| Widgets | Use `WidgetRenderer::render($widget, $publishedPosts, $postUrls)` for gallery, current-month calendar, and provider signup. Supply published records only and URLs keyed by slug. Recent-post and tag-count rendering remain separate; see the default post layout and `PageBlockRenderer`. |

Reference implementations: `theme/default/layouts/base.php`,
`theme/default/layouts/blog.php`, `theme/default/layouts/post.php`,
`theme/default/partials/footer.php`, and `theme/default/assets/` under
`radpress/`. Declare adapted CSS/JavaScript in the custom manifest so the
renderer loads each asset once. Render text with `bp_esc()`, attributes with
`bp_attr()`, and local links/assets through the URL helpers. Do not print raw
Settings values as CSS or executable markup.

### Custom-theme acceptance checklist

- Use one meaningful H1, descriptive H2 headings, a main landmark and an
  alt attribute on every image. Use HTTPS or site-relative resource URLs.
- Keep the document head available for search metadata and canonical links.
  On a published homepage, Press adds WebSite JSON-LD from the configured site
  name and URL when the theme supplies no structured data. Preview banners
  and error pages do not receive this fallback.
- Test on a fresh HTTPS installation with CSP enforced. Check navigation,
  images and scripts in Chrome and verify the 13 public checks in Press Studio.
  The local delivery check evaluates the rendered HTML and the target policy.
  Only the public check sees changes made by the web server or CDN.

- Preview all supplied layouts before activation, including custom post-type
  archives and nested details. Do not assume compatibility inspection tests
  feature behavior or visual accessibility.
- Check light, dark, and system modes, saved visitor preference, keyboard
  controls, narrow screens, and contrast with configured palette values.
- Verify footer links/grids, gallery alt text, calendar links, provider signup,
  and Load More completion/error/no-JavaScript behavior.
- Test a subdirectory installation and static export. Confirm links/assets
  retain the correct base path and do not assume the site lives at `/`.
- Round-trip UTF-8 header, CSS, and JavaScript through the encoded admin save
  form; verify redirects, snapshots, and rejection of invalid CSRF/source.
  `tests/theme_page_templates.php` covers these controller-level saves with
  an isolated custom theme. It does not emulate an affected host's WAF.
- Retain host-specific reports until the exact deployment has been retested.
  Never bypass signing, authentication, or hosting protections to pass a test.

## Upload Compatibility And Conversion

`/admin/themes` inspects every uploaded ZIP before installation without
executing supplied PHP, JavaScript, hooks, build scripts, or template engines.
The versioned `press-theme-1` report checks archive paths and limits, links and
encryption, supported file types, credentials, PHP syntax and prohibited
operations, direct request-global output, browser inline code, remote asset
dependencies, manifest validity, required layouts, and declared assets.

An upload is classified as:

- **compatible**: a complete Press theme that may be installed inactive;
- **repairable**: a Press-shaped package requiring contract repair or migration;
- **convertible**: a static, Bootstrap, WordPress-presentation, Twig, Liquid, or
  other presentation source that must be converted by Batoi Platform Build;
- **unsafe**: a package that must be rejected before conversion.

Compatible does not mean approved. Preview every provided layout before an
owner explicitly activates the theme. Press does not retain or install rejected
source archives. A convertible report includes the exact source SHA-256 for a
governed Platform conversion record.

### Check permissions before publishing a package

1. Inspect the ZIP and preview the installed candidate. In **Themes**, select
   **Review permissions**. In **Security**, the owner can assess each request
   and its purpose. Remove unnecessary dependencies or approve the specific
   permission before retrying the change.
2. Test permitted and excluded pages, cached responses, contact forms, media,
   navigation and the mobile menu in Chrome. Check the browser console and
   **Security** after activation. If a hosting policy still blocks a required
   resource, follow the [security and migration guide](security.md).
3. For Theme Delivery 2, include the exact bytes of `theme/theme.json` in the
   signed `batoi.press.package/2` inventory. A declaration change needs a new
   reviewed build and signature. An Exchange update needs its approved
   inventory. Generated themes must retain the trusted templates, local
   executable assets and compiler checks. Signing cannot grant site consent.
4. Recheck the active policy after a switch, update, template restore or
   rollback. Verify that permissions exclusive to the outgoing version are
   absent. Retain the previous working package and its approval record.

### Include a sample site

In a Press build with starter support, add `"starter": "starter.json"` to
`theme.json`. Keep both files at the theme root. Upload the ZIP under
**Themes → Inspect or upload theme**. The site owner can review the counts,
choose whether to enable Google Maps, and select **Install sample site**.
**Activate theme only** leaves the site's content and homepage in place.

The starter file uses schema `1`. Set `theme` and `version` to the manifest
slug and version, and `homepage` to the slug of an included page. Supply the
following data as ordinary JSON.

| Field | Contents |
| --- | --- |
| `pages` | An array of page titles, slugs, declared templates, SEO titles and descriptions. Page sections use the published collections. |
| `posts` | An array of posts with an archive prefix, category, publication date, article body, SEO and featured image fields. Use an unused archive prefix. |
| `collections` | Each collection key maps to a title, field definitions and rows of values. Press validates and publishes these through its collection repository. |
| `media` | Each filename maps to the SHA-256 digest of a PNG, JPEG or WebP file in `assets/img/`. Reference it as `/assets/images/<theme-slug>/<filename>`. |
| `menu` | A declared menu location and an ordered `items` array. Each item has a label and a URL for an included destination. |

See `radpress/tests/theme_starter.php` for a complete example. Press checks the
package and destination paths again before installation. Existing content
that would conflict stops the import. Press stages the records privately,
publishes new files and switches the theme and homepage together. A completed
installation is recorded so that repeating the action preserves later edits.
Use a theme-only ZIP for subsequent design changes.

### Convert an Exchange template

1. Keep the original ZIP. In Press, copy **Compatibility report JSON** from the
   inspection screen and save it as `compatibility-report.json`.
2. In Batoi Build, select a **Batoi Press App** and open **Press Theme Converter**.
   Under **Start Conversion**, supply the exact original ZIP and the saved JSON.
3. Run inspection and conversion. Review the generated layouts, accessibility
   and rendering checks, and any discarded behavior. An authorized reviewer
   approves the exact result and signs it through the App’s configured signer.
4. Download the ZIP and its detached signature envelope. Use the server
   deployment workflow below for signature verification, preview, and activation.

If the App lacks conversion or signing access, port the template locally on a
test installation. Duplicate the bundled default theme, retain its `theme.json`
and required layout files, and adapt its markup and local assets. Reuse Press’s
layout data and asset helpers. Review any template scripts before including them.
Package the resulting theme and use the same inactive upload and preview flow.

### Deploy a signed theme from the server

Use a new versioned Build conversion name such as `press-deploy-uccil-1-0-1`.
Build derives the manifest slug from that name. The `press-deploy-` prefix
identifies themes managed by this workflow.

For changes to an existing native theme, prepare a reviewed copy of the theme
with its own versioned `press-deploy-` slug and ZIP the directory containing
`theme.json`. For example, keep the current header, Blog Layout, and assets in
that copy and apply only the reviewed changes. An installation owner can
approve a separate offline Ed25519 theme signer for that installation.

The installation owner pins the trusted Build workspace, Press App, and
registered Ed25519 public key in `radpress/config/theme-deployment.json`. Get
the key and validity dates from the workspace’s trusted key registration.
Keep the file private to the site account. The signing key stays with Build.

```json
{
  "workspace_uid": "<Build workspace UID>",
  "app_uid": "<Build Press App UID>",
  "keys": {
    "<Build key ID>": {
      "status": "active",
      "public_key": "<Build base64url Ed25519 public key>",
      "not_before": "<UTC validity start>",
      "not_after": "<UTC validity end>"
    }
  }
}
```

For an offline signer, add a separate key entry with `"source": "native"` and
the same public key and date fields. Keep the private seed on the signing
workstation in an owner-readable file containing the base64url-encoded
32-byte Ed25519 seed. On that workstation, configure the same workspace, app,
and public key, then sign the reviewed ZIP.

```sh
php radpress/updates/deploy-theme.php sign-native theme.zip native-key-id /private/theme-seed > theme.signature.json
```

In Chrome, sign in as the site owner and open **Themes → Signed theme deployment**.
Choose the signed ZIP and its matching signature JSON, then click **Stage signed
theme**. In the staged theme card, preview **Home** and **Blog** before choosing
**Activate signed theme**. The active signed theme card offers **Roll back theme**
to restore the previous selection. Press rechecks signing trust during preview,
activation, and rollback to a signed theme. Keep the private seed on the signing
workstation. The admin forms require only the signed archive and its signature.

For command-line deployments, transfer the signed ZIP and envelope outside the public document root over
SFTP or SSH. Run the commands as the site account from the Press installation
root with PHP Zip and Sodium available.

```sh
php radpress/updates/deploy-theme.php stage /private/theme.zip /private/signature.json
php radpress/updates/deploy-theme.php activate press-deploy-uccil-1-0-1
php radpress/updates/deploy-theme.php rollback press-deploy-uccil-1-0-1
```

Run `stage` first. It verifies the envelope, archive digest, and compatibility
and installs a separate theme version. Sign in to Press and open the
`preview_path` returned by the command. Review the Public Header and Blog
Layout there before running `activate`. Press checks the current signing trust
and expiry again before activating an inactive theme. If the signature has
expired, have the same ZIP signed again and restage it. Use a new slug whenever
the ZIP contents change.

Run `rollback` if verification after activation fails. It reselects the
previous theme and retains both versions on disk. A previously activated
signed theme can be restored after its envelope expires if approval is still
trusted and the installed files match. Mark a compromised or withdrawn key
`revoked` to block future previews, activations, and rollbacks that rely on it.
If its theme is currently active, switch to a trusted theme separately.
Stage, activate, and rollback events appear in the Press audit log. Menus,
branding, and content can still be managed from Press Admin.

For **Public Header** and **Blog Layout** on an installed signed theme, open
**Themes → Template drafts**. **Save Template** downloads a local
`.press-draft.json` file tied to that signed version. Give the draft to the
deployment operator through the same private channel used for theme packages.
The browser keeps PHP source out of save requests.

```sh
php radpress/updates/deploy-theme.php prepare press-deploy-uccil-1-0-2 /private/theme-next.zip /private/header.press-draft.json /private/blog.press-draft.json
```

You can prepare one draft or both drafts from the same signed base. Review the
new ZIP, sign it using the trusted workflow above, then stage it and preview
Home and Blog before activation. The previous theme remains available for
rollback.

## Header and Footer Ownership

Site owners and administrators can create reusable alternatives under **Pages →
Manage headers and footers**. Editors choose **Site default**, a named alternative,
or **Hide** independently for each region in the page editor. **Preview page**
shows the unsaved selection without publishing it.

Press replaces the theme’s single semantic `<header>` before page content or
`<footer>` after it. The base layout must emit the page content once. When a
theme has ambiguous or missing landmarks, the preview identifies the affected
region and Press retains that theme markup. Existing pages use the theme’s
default regions. Editing a shared alternative updates every page using it.

Open **Custom HTML template** on an alternative to supply HTML with your own
classes, navigation, and logo images. Copy the logo URL from Media and use it
in an <code>&lt;img src="…" alt="…"&gt;</code> element. You can enter one matching
outer `<header>` or `<footer>`, or let Press supply the landmark. Press sanitizes
the HTML using the active theme's declared content attributes. After saving,
the editor reopens the saved alternative. Clear the HTML field to use the
saved title, text, and links again.

Use the canonical Batoi header/footer knowledge base at
`https://www.batoi.com/resources/docs/press/header-footer-standards` for shared
Batoi brand, public navigation, footer, and admin shell standards. Keep this
repository focused on Batoi Press-specific file ownership.

For Batoi Press public pages:

- Edit `radpress/theme/default/layouts/base.php` for the shared public page
  shell, including the document head and UIF asset loading.
- Edit `radpress/theme/default/partials/header.php` for the public header.
- Edit `radpress/theme/default/partials/footer.php` for the public footer.
- Use `/admin/theme-templates` when header/footer changes should be managed
  through the admin console.
- Use `bp_is_current_url($url)` to add an `is-active` class and
  `aria-current="page"` to the current menu link. It also treats a parent route
  as active on nested child routes and accounts for subdirectory installations.
- Read navigation through `Batoi\\Press\\Content\\MenuRepository`. Schema 2 menu
  documents use stable `mi_*` item IDs and `parent_id` relationships; themes
  must not infer hierarchy from URLs. Respect `enabled`, `type`, `presentation`,
  `column`, `target`, and `description`, and bound recursive rendering to
  `MenuRepository::MAX_DEPTH`.
- Keep a parent destination and its submenu disclosure as separate controls.
  Dropdown and mega-menu panels must work by click, keyboard, and touch, expose
  `aria-expanded`/`aria-controls`, close with Escape, and remain usable without
  hover. Heading and separator items are non-links; headings that own children
  still require an operable disclosure on narrow screens.
- Use the Contact Layout editor for theme-owned contact form handling. Keep
  validation, CSRF protection, rate limiting, and output escaping in place; do
  not place credentials in theme source. If a custom theme declares a Contact
  page template but has no `layouts/contact.php`, the constrained editor can
  create a safe starter layout on first save.
- Edit `page.php`, `post.php`, `blog.php`, `archive.php`, or `404.php` only
  for page-type content structure.
- Do not duplicate global header or footer markup inside content files,
  controllers, or individual page/post bodies.

For Batoi Press admin pages:

- Edit `radpress/admin/AdminLayout.php` for the shared admin shell, topbar,
  sidebar navigation, admin header actions, icon rendering, and admin UIF asset
  loading.
- Edit individual admin controllers only for page-specific panels, forms,
  tables, and actions.
- Keep logout, account, update, and view-site actions in the topbar rather than
  in the lower sidebar.

## Template save recovery and diagnostics

The editor submits to the existing `admin.php` entry point with the template
save route, using the installation’s path prefix. This avoids the rewrite that
serves pretty URLs. Existing save and editor POST routes remain available.
JavaScript sends UTF-8/base64 source and asks for a JSON acknowledgement. A
native form POST preserves source whitespace and redirects to the editor with
HTTP 303 after a successful save. Both paths retain owner/admin access,
CSRF validation, source validation, the 2 MiB limit, and pre-save snapshots.
Failed validation returns the submitted source escaped in an editable form;
JavaScript transport failures leave the original editor open. **Download source**
creates a local text file only on explicit request. Without JavaScript, copy the
source from the recovery textarea. Source is not saved in browser storage.
Edits made while an earlier save is pending remain in the editor.

A server-generated `X-Request-ID` connects the authenticated request audit record
(method and route) with `theme.template.save_result` (method, status, reference).
Application errors show the reference. Neither record includes template bodies,
cookies, credentials, or CSRF tokens. Requests blocked before PHP cannot receive
an application reference. Download the source before refreshing or signing in
again after session expiry.

If the direct POST still fails on a host, collect the exact timestamp, status,
sanitized redirect chain, and request reference (if present), then correlate
web server, proxy, and hosting-filter logs. A GET never writes a template.

## Page media performance

Page editors can select an existing local asset URL as the hero and separately
choose preload and high fetch priority. Insert the image in the page body;
selection does not insert or move it. Press injects an escaped image preload in
the head of that page only and makes matching body images eager. Theme rendering
adds intrinsic dimensions to local raster images when neither dimension was
specified. Review custom theme CSS after adopting this behavior.

Optional lazy loading applies to later local body images, excluding the first
image and every matching hero. Enable it only after reviewing above-the-fold
placement. Existing explicit loading and responsive-image attributes are retained
except that a selected hero is always eager. The `sizes` field describes the
actual CSS layout (default `100vw`); review it for narrower image columns.

Media upload can create bounded 480/960/1600px WebP and AVIF copies using available
GD encoders. Originals remain unchanged; no upscaling occurs. Unsupported
encoders, unsupported/animated images, inputs over 12 million pixels/16 MiB or insufficient
PHP memory skip optimization. Derived files appear in Media. WebP copies supply
responsive `srcset`; AVIF copies are available for explicit selection. Replacing
an original invalidates its derivative manifest by checksum, and old derivatives
are not automatically deleted. Clearing runtime cache discards derivative manifests; Press can still discover
existing matching copies by their original-content fingerprint. Regenerate by opting in on a new upload. Budget
storage for these optional copies. PHP without DOM leaves image markup unchanged.

Video/audio embeds retain controls, safe URLs, caption tracks and fallback text;
unspecified preload defaults to `none`. Autoplay is not enabled. Page saves report
removed unsupported elements and unsafe attributes without displaying removed
values. Arbitrary `<link>`, script or head markup is still not allowed in bodies.

## Email and page-block presentation

Theme Templates includes **Email Template**, **Blog Posts Block**, **Image Gallery
Block**, **Products Block**, and **Widgets Block** cards. These optional PHP files
can be created from bundled starter templates in existing custom themes. Source
editing retains the normal owner/admin permission, CSRF validation, encoded
transport, PHP syntax checking and prior-file snapshots. Duplicate the default
theme before long-lived customization so a release does not replace its files.

| Template | Relative theme file | Presentation context |
| --- | --- | --- |
| Email Template | `partials/email.php` | `$site`, `$name`, `$email`, `$subject`, `$message`, `$escape` |
| Blog Posts Block | `partials/blocks/posts.php` | `$site`, `$title`, `$block`, `$items`, `$escape` |
| Image Gallery Block | `partials/blocks/gallery.php` | `$site`, `$title`, `$block`, sanitized `$body`, `$escape` |
| Products Block | `partials/blocks/products.php` | `$site`, `$title`, `$block`, `$items`, `$escape` |
| Widgets Block | `partials/blocks/widget.php` | `$site`, `$title`, `$block`, `$widget`, rendered `$body`, `$escape` |

`$escape($text)` escapes text and quoted HTML attributes. Email contact values are
visitor text: escape them and use `nl2br($escape($message), false)` for line breaks.
Use inline styles, presentation tables and absolute HTTPS URLs for email. The
bundled email uses the site name in a Batoi-styled panel and identifies Batoi Press
in the footer. Delivery provider, recipients, CAPTCHA and rate limiting stay in
the application. Settings → Mail and integrations → **Copy to Sender** adds the
validated submitter as Cc to the same message for either supported provider; it is
off by default. The recipients can see each other's address. A sender already
matching Default To is not added again. Mailgun retains its plain-text alternative.

Post and product `$items` are already restricted to published records, the block's
category and its limit. Each includes a backend-generated `url`; post items also
include a validated `image_url`. Preserve escaping and the `show_image`,
`show_date`, and `show_read_more` flags when changing markup. Gallery and widget
bodies are prepared by the existing sanitization/rendering pipeline. Template
changes apply to every matching block in that theme. Use page CSS for a
page-specific variation. Public rendering, theme preview and static export use
the same partials. A theme missing an optional file uses the bundled default;
existing themes do not need a migration or new manifest capability.


### Composing blocks without changing PHP

The page builder offers category dropdowns populated from existing posts/products,
item limits, and **Custom class**. Classes are validated space-separated CSS
identifiers, applied outside the theme partial so existing custom partials need
no changes. Add page-specific rules in **Page CSS and JavaScript**.

**Grid** contains 1–12 ordered cells and 1–4 desktop columns. Each cell supports
HTML, posts, products, gallery, widget, form or trusted plugin blocks. Nested
grids are rejected. Columns collapse on smaller screens; shared container CSS is
added only to pages containing grids, including custom themes and static export.
Cell source remains editable as JSON when JavaScript is unavailable.

**Image gallery** uses **Choose from Media**, with alt text, ordered selection,
move/remove controls and an item limit (1–24). The selection is stored as
`gallery_images`, one safe URL `|` alt text per line. A nonempty selection takes
precedence over gallery HTML; clearing it restores the retained HTML. Existing
HTML-only galleries remain compatible. Public and exported rendering use the
same gallery partial.

Page HTML blocks offer Source, Visual editor, and Live preview. Switching views
does not rewrite the source; deliberate visual edits may normalize HTML. Preview
runs in a sandbox with scripts, forms and navigation disabled. Saved carousel
roots retain validated `data-uif-autoplay` booleans and `data-uif-interval` values
from 500 to 300000 milliseconds. Other active UIF commands remain forbidden.

Settings → **Archive widgets** selects a configured widget separately for each
post type. The default blog layout places it outside the paginated post grid.
Custom archive layouts receive optional `$archiveWidget` HTML and can place it
without modifying content or widget storage. Empty selections preserve existing
layouts. Static exports include configured archive widgets.

The default theme uses Settings → Appearance → **System** to follow OS colour
preference on all pages, including live OS changes; explicit site/visitor choices
continue to take precedence. Colour-scheme also adapts native browser controls.
Existing custom theme files are preserved and retain their own appearance UI.

These remain trusted PHP source files with the same privileges as existing theme
layouts. They separate presentation from repository logic; they are not a PHP
sandbox. Do not insert credentials, delivery calls or content mutations into them.

## Portable UIF theme generation

The development **Press Theme Kit for Batoi UIF 1.0.0** provides a file workflow
for Claude, Gemini, ChatGPT or any tool that can return JSON. It does not require
a model account inside Press, a particular connector or a Batoi cloud account.

1. As the owner, open **Themes → Create UIF theme**. Download the starter and
   schema, also available in [examples](examples/uif-theme-starter.json) and
   [schemas](schemas/uif-theme.schema.json).
2. Give them to your assistant with this request:

   > Return only valid Press UIF Theme Kit 1.0.0 JSON for my site. Choose a new
   > slug, name, author and version. Use the corporate, editorial, shop or newspaper preset,
   > documented six-digit color tokens and a 60–90rem width. Introduction sections
   > support heading, text and local-link buttons. Preserve the schema. Include no
   > credentials, PHP, JavaScript, arbitrary CSS, remote assets or extra fields.

3. Paste the result into the owner form. Press validates bounded data, generates
   templates/assets from its bundled implementation and runs the ordinary ZIP
   compatibility inspector before download.
4. Upload the ZIP through the existing Themes workflow. It installs inactive.
   Preview every layout, phone/tablet/desktop widths, long titles, empty states,
   navigation, contrast and keyboard behavior before activating it.

For a news site, select **Newspaper starter** in the kit. Enable **Latest Posts**
on the homepage to show the lead story and supporting headlines. The starter
uses the existing post URLs, archives, and published content.

The compiler accepts approved data only; it does not execute assistant-supplied
source. All executable templates and UIF scripts come from bundled Press code.
Introduction sections appear after a Landing page's normal content and retain
its main heading. Contact pages use regular content and governed Forms blocks or
links rather than embedding remote CAPTCHA code. Existing page/post/product
content, menus, branding, responsive layouts and theme asset handling remain
owned by their normal Press services.

Generated ZIPs carry deterministic file ordering/timestamps and provenance hashes.
Presets and token validation do not establish WCAG conformance. Native generated
themes still go through the existing trusted-theme review; inspection is not a
malware certification. Stage files remain private under `data/tmp/theme-kit/` and
are excluded from releases.

`php radpress/tests/uif_theme_kit.php` checks all three presets, reproducible
packages, ordinary compatibility inspection, PHP syntax and hostile/unsupported
inputs. It does not prove actual model generation in a named client.

### Connected theme drafts (5.0 development)

An owner can explicitly grant **theme:read** and **theme:write** in a Connections
custom profile. Existing content/site scopes grant no theme authority. Theme
scopes require a current owner principal and do not permit executable source
uploads, installation or activation.

Compatible clients use `theme_kit_get`, `theme_validate`, `theme_draft_create`
and `theme_draft_get`. Creation requires a unique idempotency key. A retry with
the same key and definition returns the same draft; changes require a new key.
Return the resulting `review_url` to the owner. Never ask the assistant to obtain
the owner's password or approve on the owner's behalf.

The owner reviews an immutable JSON definition and downloads its validated ZIP.
Downloads bind to the reviewed definition and generated-file revision; a source
change requires a fresh draft. The ordinary inactive upload, layout/device
preview and activation workflow follows. Drafts are encrypted under private
`data/integrations/theme-drafts/`, bound to the installation and connection, and
expire within 24 hours or at the connection's expiry. Revocation blocks download.
Draft history is bounded at 1,000 records / approximately 64 MiB and is retained
for operator archival. Draft status never means installed or active; manual
installation/activation is not reported back as an applied machine proposal.

See the [machine interface contract](machine-interfaces.md#connected-uif-theme-drafts-50-development)
for JSON endpoints. `php radpress/tests/theme_drafts.php` exercises both transports,
scope/connection isolation, retries, owner review, revocation and source conflicts.
Visual diffs/restoration, a single reviewed activation proposal, and actual
Claude/Gemini/ChatGPT acceptance remain planned. Responsive browser layouts are
supported; this kit does not build native mobile/desktop application binaries.


## Post category filters

Press supplies a category filter on live post archives, including custom blog
layouts. A theme can place it with
`\Batoi\Press\Core\PostCategoryView::filter($archivePath, $categories, $category ?? '')` or use
`data-bp-post-category-filter` on its own filter. The default category layout
uses the site’s layout and metadata settings from **Posts → Category
appearance**. Themes providing `layouts/category.php` receive those settings
as `$categoryView`.
