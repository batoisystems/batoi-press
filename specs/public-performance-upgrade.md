# Batoi Press public performance upgrade

## Task list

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

### Verification procedure

1. Verify the existing installation, backup and rollback path through batoizone3. Inspect the installed version, active theme and current server rules. Test a copy with production-scale content first.
2. Keep the page cache off for the first comparison. Verify the updated public pages, then compare repeat requests with caching enabled. The updater preserves `public_html/.htaccess`. Merge the static compression block where needed and check HTTP/2 at the host.
3. Repeat the same URLs and static control on fresh and reused connections. Record mobile and desktop first paint, largest contentful paint, layout shifts and interaction latency. Confirm navigation, responsive images and the first linked banner.
4. Treat concurrent PHP-FPM load testing, a persistent cross-request catalog and UIF bundle splitting as separate work. The local sequential fixture cannot establish production throughput or field performance.


Test the exact release on a verified copy before rollout. Compare anonymous requests, analytics cookies and authenticated requests. Inspect compression, cache headers and timing. Check updates, scheduled publications, unpublishing, menus, themes, maintenance and preview isolation. Disable page caching and clear the runtime cache to roll back the caching change. Target a first byte within 800 ms in the serving region and largest contentful paint within 2.5 seconds at the 75th percentile on mobile and desktop. Track interaction latency and layout shifts separately.
