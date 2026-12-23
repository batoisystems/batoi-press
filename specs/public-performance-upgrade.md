# Batoi Press public performance upgrade

## Task list

### Third performance upgrade · Odia Samaj

- [x] Capture current HTML and timings for seven public routes and verify the 4.17.2 installation, active theme, storage and rollback path.
- [x] Keep the mobile menu collapsed from first paint. Preserve navigation without JavaScript, keyboard controls, desktop layout and carousel behavior.
- [x] Correct Recent Post thumbnail sizing. Prepare smaller responsive images offline where they save bytes, keep originals, and defer redundant footer downloads.
- [x] Reduce blocking CSS requests while preserving the cascade, custom styles and page-specific features. Check public asset reuse and HTML compression without exposing private responses.
- [x] Verify the changes on a copy at mobile, tablet and desktop sizes. Test slow or unavailable scripts, menus, gallery, carousel, forms and content parity.
- [x] Back up affected files and deploy only the verified changes to Odia Samaj. Retest cache behavior, transfer sizes, visual stability and PageSpeed. Document rollback and outstanding hosting work.
- [x] Assess HTTP/2 and CDN options separately. Keep shared hosting, DNS, billing and account limits unchanged.

### Second performance upgrade · Odia Samaj

- [x] Establish the baseline for first paint, image choices, asset reuse and anonymous versus analytics-only cache behavior. Keep the layout, artwork, navigation, forms and carousel behavior.
- [x] Match News and gallery image sizes to actual columns. Reduce blocking font and stylesheet requests and defer nonessential work. Retain mobile controls and desktop rotation.
- [x] Test a smaller initial JavaScript download with the existing UIF controls, icons and lightbox. Keep the full library available for unsupported components.
- [x] Reuse public HTML for eligible analytics-only visits. Preserve isolation for private requests, sessions, cookies, forms, previews, queries and authorization. Extend caching to verified public Blog and Gallery routes and improve versioned asset reuse.
- [x] Run cache and rendering regressions, test an isolated copy and verify the site backup and recovery path before deployment.
- [x] Deploy to Odia Samaj and compare phone and desktop performance, navigation, images, cache hits and form exclusions. Confirm content and link parity.
- [x] Check HTTP/2 availability and assess optional CDN delivery. Keep infrastructure changes within this site's hosting scope and existing plan.

### Odia Samaj design and image delivery

- [x] Record markup and layout on Home, About, Odisha Parba, the photo gallery, Blog, an article and Contact. Sample image transfers on representative routes.
- [x] Prepare an isolated preview and a reversible site-only change. Preserve the header, section order, navigation, brand, articles, original images and full-size links.
- [x] Size thumbnails for their actual columns. Defer offscreen listing images and prepare lightweight logo and About banner variants before deployment.
- [x] Refine English and Odia typography, spacing, actions and the footer. Fix narrow galleries and excess mobile event banner space without changing desktop structure.
- [x] Check phone, tablet and desktop layouts, navigation, carousel controls, image quality, link parity and form preservation on a copy.
- [x] Back up affected files, apply to Odia Samaj, refresh the affected cache and compare live results with the baseline. Verify rollback materials.

### Press runtime

- [x] Record the Odia Samaj baseline and identify the expensive public rendering paths.
- [x] Reuse post metadata within a request, restrict body reads to rendered records and defer block dependencies.
- [x] Add bounded, opt-in public HTML caching with safe exclusions, source validation, scheduled visibility and manual clearing.
- [x] Improve browser caching and compression for public assets and analytics-only visits. Keep session and private responses isolated.
- [x] Prioritize linked carousel banners and defer secondary images without overriding explicit author choices.
- [x] Validate the four Odia Samaj routes using isolated public fixtures, compare with the original code and run the regression suite.
- [x] Deploy through the verified Odia Samaj installation and repeat public tests. Verify compression and the negotiated HTTP protocol separately.
- [x] Test a large image inventory, standard post templates, selected routes and the mobile carousel on Odia Samaj.
- [ ] Confirm the Studio Live connection in batoizone3 separately. The installation was updated through Press Admin.

## Scope

The Odia Samaj follow-up uses the installation's theme and presentation settings. Retain manual phone navigation on the homepage, desktop carousel rotation and the original brochure destination. Keep public requests free of image generation. Measure bytes actually transferred with a consistent viewport and pixel density, including a first visit without scrolling. Check both languages for clipping, image loads for errors and public cache eligibility after deployment. Roll back by restoring the previous presentation files and settings and clearing the public page cache. No database migration is planned.

This covers public rendering, response caching and asset delivery in the Batoi Press 5 performance plan (P01–P03). Keep the file-based installation and recovery locks. No database, worker, CDN or new PHP extension is required. A server configuration change or a UIF rebuild must be tested separately from a Press runtime change.

## First validation site

[Odia Samaj](https://www.odiasamaj.org/) took 8.46 seconds to deliver the first byte of the homepage in the median of three fresh requests on 22 December 2026. About took 6.68 seconds, Odisha Parba 2026 took 5.95 seconds and the Manabasa Gurubara article took 12.64 seconds. The static CSS control took 1.19 seconds. At 390 pixels wide Chrome showed the first content after 4.44 seconds. These are individual lab measurements.

Use the public markup in a disposable installation. Keep production content, credentials and configuration out of Git. Compare identical routes and content with and without the changes, separating PHP execution time from network time. Verify article navigation, the first slide, the next publication boundary, content edits, cache isolation and repeat requests.

## Implementation

- Public requests reuse the post catalog and URL map within the request. Archives, latest posts and post blocks load and sanitize selected bodies under the existing recovery locks. Simple blocks skip unused repositories.
- The bundled theme uses metadata for related articles. Custom themes retain full bodies. Review the active article layout, partials and widgets before setting `related_post_bodies` to `false`. Set it to `true` for an edited default theme that depends on these bodies.
- Settings → Performance controls the optional page cache. Cache only visitor-independent pages and articles. Check canonical URL, source files, active theme, settings, pending transactions and publication times. Keep the cache outside the public root. Reapply security headers, request identity, health sampling and compression for each hit. See [installation guidance](../radpress/docs/installation.md#public-page-cache) for exclusions and limits.
- Permit private browser reuse of selected public assets and gzip for eligible pages with only Google Analytics cookies. Maintain separate validators for compressed assets and preserve identity byte ranges. The static Apache rule requires mod_filter and mod_deflate.
- Prioritize the first active linked carousel image, respect explicit loading choices and defer later article images. Reuse responsive candidates within one rendering pass. Reuse the image digest when scheduling a WebP conversion.

## Odia Samaj validation on 22 December 2026

A second read-only production sample returned HTTP 200 on all four pages with first bytes between 1.65 and 3.05 seconds. The CSS control returned in 1.32 seconds over HTTP/1.1 without compression. These observations show variability before deployment. The [Studio Live panel](https://www.batoi.com/ws/batoizone3/bpstudio/dashboard/2759c201-14a3-44ae-b666-39a47c7364ba/) still showed “Public address required”. No production files or settings changed.

### Local PHP times in milliseconds

| Public content | Original | Updated, cache off | First cache fill | Repeat hit |
| --- | ---: | ---: | ---: | ---: |
| [Home](https://www.odiasamaj.org/) | 332.05 | 61.55 | 120.20 | 9.45 |
| [About](https://www.odiasamaj.org/about) | 290.00 | 20.03 | 38.13 | 8.76 |
| [Odisha Parba 2026](https://www.odiasamaj.org/odisha-parba/page-odisha-parba-2026) | 286.94 | 17.04 | 34.51 | 8.63 |
| [Manabasa Gurubara](https://www.odiasamaj.org/blog/manabasa-gurubara-celebrating-faith-and-preserving-prosperity) | 549.09 | 13.77 | 32.58 | 9.13 |

The disposable installation used public main content with scripts removed, the bundled theme, a parent page and 51 posts including 50 synthetic copies to exercise article navigation. Compare commit `8213317` with this checkout using PHP 8.4.17 CLI. Run six GETs per route through App, record the first fill separately and take the median of the remaining five. The timings exclude network, production theme code, browser rendering and the actual image library.

A separate copy of the bundled theme under a custom slug tested backwards compatibility. Its article went from 547.20 to 281.81 ms with full related bodies, 13.81 ms with metadata alone and 10.06 ms on a cache hit. All eight route and theme combinations matched the original HTML hashes. Verify the live theme before opting into metadata alone.

### Scale and verification

- On a local fixture with 100 pages and 500 posts, 20 sequential warm requests per route produced uncached p95 times of 39.66–91.22 ms and a PHP peak of 8 MiB. Homepage median fell from 87.47 to 56.33 ms on hits. Validation cost made hits slower on the three lighter routes (54.59–54.93 ms versus 38.83–51.09 ms). Start with caching off. Measure misses, repeat traffic and the real file inventory before enabling it.
- The full test runner passed 88 PHP and two JavaScript entrypoints on PHP 8.4. Three unrelated theme inventory checks lacked source ZIPs for their optional delivery lifecycles. After final refinements, post, delivery, media, asset, settings and smoke checks passed on PHP 8.3.30, 8.4.17 and 8.5.2. PHP lint and UIF synchronization passed.
- Twenty local HTTP requests checked fill, hit, analytics, session and preview behavior across four routes. Tests also cover cache expiry, same-size edits, scheduled publish and removal, form and plugin bypass, image changes, maintenance, unavailable storage and manual clearing.
- Local Apache served the site's 511 KB UI script in about 132 KB and its 108 KB stylesheet in about 17 KB. Both decoded to the original bytes. Chrome verified the rendered Settings control at widths of 1470 and 390 pixels without horizontal overflow.

## Release checks

### Odia Samaj follow-up, 22 December 2026

Press Admin confirmed 4.17.0. Version 4.17.1 incorporates the three runtime changes tested on the site. The old entry budget was exceeded by the combination of pages, posts and responsive images. The revised budget checks up to 8,192 entries while retaining the 16 MiB source limit. The standard post template is eligible when comments are off. Hosts can select specific routes to limit the cost of checking the source inventory and disable WebP generation during public requests.

The homepage, About, Odisha Parba 2026 and Manabasa Gurubara article each returned a miss and two hits in both final runs. The contact form bypassed caching. HTTP/1.1 and gzip were observed. Two earlier requests returned HTTP 508 before the hosting limits changed. Four rapid requests in separate isolation tests returned HTTP 403 with server configuration denials. Normal navigation and individual forced refreshes passed.

### Odia Samaj design and image delivery, 23 December 2026

Applied the changes to the installation's `odiasamaj` theme in `assets/css/theme.css`, `partials/header.php`, `layouts/blog.php` and `layouts/base.php`. The Press distribution, database, original media, content records and hosting settings are unchanged.

- Kept the existing section order, palette and navigation. Made Contact visible on phones, named the menu button and improved keyboard focus, heading spacing, English and Odia line heights, button targets and footer readability.
- At 390 CSS pixels, gallery thumbnails grew from 43 to 157 pixels wide. The gallery uses two columns through 959 pixels and retains four on desktop. Reserve columns before carousel startup to avoid downloading hidden slides while scripts load. The event heading moved from 812 to 347 pixels below the top of the page. The homepage still uses manual phone controls and the original brochure URL.
- Added a 240-pixel Odisha Parba logo and 768-pixel About background. Their combined file size fell from 742,832 to 82,780 bytes. Generated 30 WebP variants offline for ten large homepage photos using Press. Responsive homepage images increased from 51 to 61. Kept full-size gallery links.
- Used column widths for linked thumbnails and listing images. Deferred 11 of 12 Blog listing images. The listing skips 11 exact repeats of the title in subtitle fields and keeps the distinct subtitle.

Chrome samples below show first-party image transfer bytes before scrolling, with the browser cache disabled and device pixel ratio 2. Lazy loading and the timing of carousel startup can vary. These are samples of network traffic, not page load times.

| Page | CSS width | Before | After | Reduction |
| --- | ---: | ---: | ---: | ---: |
| About | 390 | 903,384 | 210,117 | 77% |
| Blog | 390 | 1,131,955 | 543,853 | 52% |
| Blog | 1,470 | 2,219,023 | 1,520,027 | 31% |

The desktop gallery selected 960-pixel WebP variants in place of 1,600-pixel ones for the first thumbnails. On phones it selected 480 instead of 960. The desktop network log overflowed on a repeat visit, so no percentage is claimed for the gallery.

Verified the preview and live pages in Chrome, including widths of 390, 820 and 1,470 pixels for the gallery. Tested the menu, next slide controls and a lightbox opening the 1,600-pixel original and closing. Compared links, non-logo image sources, visible text apart from duplicate subtitles, form actions and field definitions across seven routes. All 109 gallery links matched. No form was submitted. All changed PHP templates passed syntax checks. The theme revision changed automatically and the homepage subsequently returned HTTP 200, gzip and `X-Press-Cache: HIT`.

The site account retains checksum-verified originals and a manifest outside the web root. Restore the media changes before the presentation changes, then repeat the cache and link checks. The generated media copies can remain in place.

### Second performance upgrade, 23 December 2026

Applied to [Odia Samaj](https://www.odiasamaj.org/) on its existing Press 4.17.1 installation. The public theme retains the same layout, copy, links, image originals and navigation. Press 4.17.2 includes the core cache changes. The presentation assets remain specific to the installation.

- Match the News image selection to its card width at each breakpoint and retain separate dimensions for the gallery and Blog. Only change default image sizes. The preview selected 960-pixel desktop News images in place of 1,600-pixel images.
- Combine the UIF and Press base styles without the duplicate import. Keep the theme and custom styles separate. Use the original Verdana font declaration with swap and remove the blocking external font stylesheet.
- Load a small public entry built from Batoi UIF 4.2.0 with the carousel, lightbox and eleven icons. Pause secondary automatic rows outside the viewport. Keep the full scripts for reCAPTCHA, previews and unsupported controls.
- Allow analytics-only reads of warm anonymous pages when explicitly enabled. Only anonymous requests populate entries. The selected first archive page can include the exact built-in category filter. Additional forms and filtered requests bypass reuse. Allow private immutable browser caching for verified theme fingerprints with analytics-only cookies when caching is enabled.

| Measurement | Before | After |
| --- | ---: | ---: |
| Shared scripts on the six compact pages, gzip | 156,309 bytes in 3 files | 5,437 bytes in 1 file |
| Base CSS, gzip | 29,917 bytes in 2 files | 28,068 bytes in 1 file |
| Home HTML, gzip | 17,948 bytes | 18,137 bytes |
| Home first byte, analytics only, reused connection | 874 ms | 459 ms on a hit |
| Blog repeat first byte, anonymous | 495–501 ms | 428–433 ms |
| Gallery repeat first byte, anonymous | 556–559 ms | 431–450 ms |

The script comparison excludes the unchanged theme script and external tags. These are individual lab samples. The first uncached render of Blog and Gallery took 639 and 705 ms respectively. Review the hit rate before expanding the 60-second cache to other routes.

**Verification**

- PHP lint, public delivery, asset responses, media performance and smoke checks passed on an isolated copy. The preview covered mobile, tablet and desktop layouts, the gallery lightbox, carousel controls and menu.
- Three rounds of live anonymous requests to Home, About, Odisha Parba 2026, Blog, Gallery, a Manabasa Gurubara article and Contact returned 21 HTTP 200 responses. Six routes each produced a miss and two hits. Contact retained its full scripts and bypassed reuse. Text, headings, link destinations, image sources, responsive candidates, form actions and field definitions matched on all seven pages. No form was submitted.
- With Chrome's browser cache disabled and DPR 2, a successful 390-pixel run recorded first contentful paint at 2.53 seconds and load at 2.91 seconds. The earlier load range was 5.45–5.68 seconds. At 1,470 pixels a successful run recorded first contentful paint at 1.90 seconds and load at 3.10 seconds against an earlier load range of 8.28–8.90 seconds. The page fit both widths. Checked Next, Previous, menu toggling, desktop rotation and the live 2026 gallery opening a 1,600-pixel original and closing.
- During repeated testing, Chrome and curl intermittently received HTTP 403 for pages and assets. Restoring the previous deployment reproduced the problem. All 71 such responses in the reviewed portion of the server log from 14:00 through 14:44 came from the test connection. The exact cause remains unconfirmed. Exclude incomplete page loads from speed comparisons. Leave hosting protections intact.
- The final public check returned HTTP 200 for Home with a cache hit and for both new assets with one-year immutable caching. Monitor the intermittent errors independently of those successful responses.
- The server negotiated HTTP/1.1 and the shared Apache HTTP/2 package was absent. Consider host-level HTTP/2 separately. If testing a CDN later, start with fingerprinted public files and verify invalidation. Keep private responses and dynamic HTML out of shared caches. No DNS, hosting plan or server-wide changes were made.

**Recovery and maintenance**

The site account retains original files and configuration outside the web root. Validate the installed version and backup hashes before restoring. The restore, reapplication and final digest check passed on 4.17.1. For later versions use the backup taken by the Press updater. Recheck all six cached routes and Contact after restoration.

Keep the installation-specific sources and timing records in private release storage. Rebuild the base CSS and public script against the matching Press assets and UIF sources when either changes. The deployed bundle used UIF revision `baa78f8bd0b9c14a7e872dc6d57793b6398f639b`.

### Third performance upgrade, 23 December 2026

First applied to [Odia Samaj](https://www.odiasamaj.org/) on Press 4.17.2. The public site keeps its existing sections, menus, artwork and layout. Press 4.17.3 includes the two core changes and the Versatile navigation fix. The Odia Samaj theme and site media stay with the installation.

**Implementation**

- Keep the mobile navigation collapsed while deferred scripts load. Retain the expanded list when scripting is disabled. If a script fails to load, focusing the navigation reveals its links. Apply the same rule to the bundled Versatile theme.
- Prepare additional WebP widths offline. The normal generation path keeps its three existing widths. Recognize valid offline files alongside existing manifests and after cache clearing. Keep the original available for larger cards when only small copies exist. Check that the hero preload and image select the same sources.
- Install 56 smaller copies at 192, 640 or 800 pixels, totalling 2,413,082 bytes on disk. Keep original files and full-resolution gallery links. Let lazy Recent Post images use their rendered widths. Reserve up to 82 pixels in the site sidebar, where the former phone grid left zero pixels for the image.
- Serve the base and theme rules in order through one fingerprinted theme stylesheet. Keep custom and page-specific CSS independent. Rebuild the combined stylesheet if the base rules change. Reuse the byte-identical header logo in the footer and lazy-load both footer images.

**Homepage lab results**

| Metric | Previous mobile | Mobile runs 1 / 2 | Previous desktop | Desktop runs 1 / 2 |
| --- | ---: | ---: | ---: | ---: |
| PageSpeed performance | 72 | 96 / 96 | 94 | 94 / 93 |
| First contentful paint | 1.5 s | 1.4 / 1.4 s | 0.7 s | 0.7 / 0.7 s |
| Largest contentful paint | 2.6 s | 1.4 / 1.4 s | 1.0 s | 0.9 / 1.1 s |
| Cumulative layout shift | 0.893 | 0 / 0 | 0.001 | 0.001 / 0.001 |
| Total blocking time | 20 ms | 90 / 0 ms | 0 ms | 0 / 0 ms |

[First run](https://pagespeed.web.dev/analysis/https-www-odiasamaj-org/wfm875kx0zzjyz3cto4uzp?form_factor=mobile) and [repeat run](https://pagespeed.web.dev/analysis/https-www-odiasamaj-org/6i35dqscuz1xqr59tgmqzh?form_factor=mobile) used Lighthouse. PageSpeed reported no field data. Desktop scores varied by one point. The repeat mobile Speed Index was 5.0 seconds.

**Verification**

- Chrome at 390, 820 and 1,440 pixels showed no horizontal overflow on Home and Blog. The phone header measured 84 pixels before and after initialization. Tested delayed and missing scripts on a copy, then disabled scripting in live Chrome and confirmed navigation remained available. Verified keyboard menu toggling, Next, Previous, desktop rotation and opening and closing a 1,600-pixel gallery original. Contact fields displayed without submitting the form.
- At 390 pixels and DPR 2 the hero selected 800 pixels (41,880 bytes) instead of 960 (52,242 bytes). The five current Blog sidebar files totalled 28,974 bytes versus 872,121 bytes for the previous full-width desktop choices. These are asset sizes, not total page transfers. The homepage now uses two blocking stylesheets instead of three. The combined file transferred 37,736 bytes compressed with a one-year immutable lifetime.
- Home, About, Blog, event, gallery, article and Contact returned HTTP 200 with gzip. Repeated reads hit all six eligible pages, including analytics-only Home requests. Contact bypassed reuse. Cookie-bearing asset checks returned private caching. The fresh homepage and its subsequent cache hit both contained the full-size News fallback after the old 60-second entry expired.
- Link destinations, headings, form definitions, image descriptions and source images matched after accounting for the duplicate logo. The only text differences were 17 month abbreviations expanded on Home and Blog. No editorial or date settings were written.
- PHP lint and the media performance, widgets, public delivery and smoke suites passed in an isolated checkout. Rehearsed installation, restoration and reapplication on a fixture. Verified all five original and deployed file hashes and linted four deployed PHP files. Keep the private backup outside the web root. Before recovery check the version and current hashes, restore the five files from the matching backup and verify fresh and cached responses. Additional image copies can remain unused.

**Remaining work**

The server negotiated HTTP/1.1. Warm repeat Home responses on a reused connection took about 0.44 seconds to first byte. One Blog hit took 1.19 seconds and one gallery miss took 2.66 seconds. Monitor latency separately. Evaluate HTTP/2 with the host and test a CDN first on fingerprinted public assets. Profile unused styles and third-party scripts before further changes. No shared hosting, DNS, billing, limits or cache exclusions changed.

### Verification procedure

1. Verify the existing installation, backup and rollback path through batoizone3. Inspect the installed version, active theme and current server rules. Test a copy with production-scale content first.
2. Keep the page cache off for the first comparison. Verify the updated public pages, then compare repeat requests with caching enabled. The updater preserves `public_html/.htaccess`. Merge the static compression block where needed and check HTTP/2 at the host.
3. Repeat the same URLs and static control on fresh and reused connections. Record mobile and desktop first paint, largest contentful paint, layout shifts and interaction latency. Confirm navigation, responsive images and the first linked banner.
4. Treat concurrent PHP-FPM load testing, a persistent cross-request catalog and UIF bundle splitting as separate work. The local sequential fixture cannot establish production throughput or field performance.


Test the exact release on a verified copy before rollout. Compare anonymous requests, analytics cookies and authenticated requests. Inspect compression, cache headers and timing. Check updates, scheduled publications, unpublishing, menus, themes, maintenance and preview isolation. Disable page caching and clear the runtime cache to roll back the caching change. Target a first byte within 800 ms in the serving region and largest contentful paint within 2.5 seconds at the 75th percentile on mobile and desktop. Track interaction latency and layout shifts separately.
