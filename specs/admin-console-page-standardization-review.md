# Admin Console Page Standardization Review

## Tasks for 24 December 2026

- [x] Load 100 media files at a time and 50 pages or posts at a time. Keep the current filters, row actions and keyboard position. Provide ordinary links without JavaScript.
- [x] Allow more than four widgets. Give Recent Posts a Yes/No publish date choice and apply the saved Post layout settings on individual Versatile posts.
- [x] Bring creation, review, drafts and recent work into the dashboard's first viewport. Match counts and links to the signed-in role.
- [x] Add a keyboard-accessible Admin finder, direct links into Settings, and clearer theme actions. Keep normal navigation available without JavaScript.
- [x] Improve Versatile navigation, typography, responsive layouts, keyboard support and post sidebars. Check menu destinations and theme permissions.
- [x] Exercise desktop and mobile, restricted roles, empty and large libraries, error recovery, and public posts. Verify the local installation without changing its active theme or editorial records.
- [x] Standardize spacing between cards, editor panels, filters and action groups across Press Admin.
- [x] Verify the latest stable UIF, use its chart on the dashboard and show measured coverage in Hosting Health.
- [x] Verify desktop, tablet and phone layouts, including table actions, the sidebar and the dashboard shortcuts.
- [x] Group navigation by task, keep the active page in view and give editors more space with a collapsible sidebar.
- [x] Align admin typography with the Batoi brand and use consistent icons for destinations, actions and status cards.
- [x] Check keyboard access, account actions and small-screen layouts down to 320 pixels.

### Review and acceptance

The Batoi team report contains six requests covering Media, Posts, Pages, Widgets and the individual blog post. Before the upgrade, the lists rendered every row. A long list adds work to the browser before an editor can act. Each additional batch must use the same access checks and deterministic order as the first, with a clear end state. A failed request must leave existing work usable.

The original testsite dashboard repeated the site name, publishing actions and runtime details. It grouped every unpublished record under drafts. Settings had a long form and the installed themes appeared below instructions. Keep frequent tasks visible and give editors direct access to the relevant record or section. The finder must use only destinations available to the current role. No client control grants access.

### Implementation and verification

- **Lists.** Media loads 100 files per request. Pages and Posts load 50 records each. Results retain the selected filters, ordering, page hierarchy and authorized row actions. After a connection failure, select Load More again to retry. If the ordered results change, select Refresh list. Without JavaScript, editors can use ordinary pagination links. The server still reads the inventory to compute counts and order.
- **Widgets.** Add and reorder up to 50 widgets, including the built-in Recent Posts widget. Show publish date defaults to No for existing widgets. The site date format applies when enabled. Saved left and right sidebar settings include title, category, limit, layout, ordering and images. Full-width posts have no sidebar. Owners and administrators can compare both sides with the saved layout in the Versatile preview.
- **Admin.** Find in Admin opens with Control+K or Command+K outside editing fields. It lists permitted tasks and links to filtered content searches. The dashboard separates drafts and review queues. Settings provides section shortcuts. Themes shows the active theme first and requests confirmation before switching. A labeled sample homepage makes Versatile preview usable when the active theme supplies its own empty homepage template.
- **Safeguards.** Check permissions on list requests and theme actions. Reject incomplete widget saves, stale revisions and unsafe imported menu links. Before deleting an asset, compare its file information under the asset lock so an earlier list cannot remove a replacement made through Press.
- **Chrome on testsite.** At 1470 and 390 pixels the dashboard, list actions, Settings and theme previews were usable without page overflow. Media expanded from 100 to 110 files. The page and post lists contained 44 and 27 non-trashed records. Each sidebar preview showed five other articles. Newspaper stayed active. All 26 runtime files matched the checkout. The 447 checked content, configuration and other theme files stayed unchanged.
- **Isolated testing.** Chrome loaded 103 pages, 103 posts and 203 files without duplicate rows. Retry and stale-result recovery kept existing records visible. Adding, moving and saving a fifth widget and switching its dates on and off worked. Versatile checks included mobile and keyboard navigation, delayed scripts, dark mode, archive loading and individual posts. No editorial test data was saved to testsite.
- **Automated checks.** The full suite passed 89 PHP and two JavaScript entrypoints. The final preview and form changes passed 18 focused PHP suites, both JavaScript tests and two Real Estate 1.2.0 reactivation scenarios. Association, E-commerce and Newspaper delivery checks covered inventory only because their reviewed source archives were unavailable. PHP lint and JavaScript syntax checks passed.

### Admin spacing and chart review

Cache, Security and Audit had adjacent cards with no gap. Connections and Media combined grid gaps with card margins and left 30–32 pixels between sections. Each stack now controls its spacing using the UIF tokens for 1 rem on desktop and tablet and 0.75 rem on phones up to 720 pixels wide. Groups inside a card use 0.75 rem. Check the distance between visible edges when a form is hidden or a section expands.

Press and testsite already matched [Batoi UIF 4.2.0](https://github.com/batoisystems/batoi-uif/releases/tag/v4.2.0), the latest stable release at review. Run `php .github/scripts/sync-batoi-uif.php --check-latest` to check the release and local hashes. The dashboard uses the UIF grouped bar chart with exact counts in a table. Hosting Health separates saved content coverage from public response checks. Unavailable totals and empty inventories have no meter. On narrow screens, simple admin tables pair each value with its column heading. Complex tables and tables without JavaScript keep native scrolling.

**Local verification**

- Chrome measured all 25 sidebar pages and ten additional creation, editing and customization views at 1470, 820 and 390 pixels. All 627 measured vertical gaps across the main stacks and card grids were 16, 16 and 12 pixels respectively. No page exceeded the viewport width.
- The chart matched the table with 40 published pages, 26 published posts, four draft pages and one draft post. Each draft shortcut opened the matching filtered list. At 320 pixels the chart remained legible and Escape returned focus to Menu.
- The full suite passed 89 PHP and two JavaScript entrypoints. After the responsive table changes, 13 focused PHP checks and all three JavaScript tests passed. The additional test checks column labels and fallback behavior for incomplete tables, merged cells and editors.
- All 27 runtime files matched the checkout. The same 447 content, configuration and other theme files matched the original snapshot.

No database migration or production deployment was required. Preserved and independently customized theme copies retain their own templates and may need equivalent sidebar changes.

### Navigation, typography and icons

The previous phone header used two rows and the expanded menu pushed the page down. Several unrelated destinations shared the same icon. The header now keeps Find in Admin, View site and the account menu on one row. Updates stays in the sidebar on phones. The account menu contains Account security and Log Out. The desktop sidebar remembers its collapsed state for each installation. The mobile drawer returns focus to Menu when dismissed.

Use Proxima Nova when installed, with the system sans-serif stack as fallback. The test machine had no installed Proxima Nova and the project includes no licensed webfont for distribution. Titles range from 22 to 26 pixels at the default browser size. Desktop navigation uses 15 pixels at weight 500, with weight 600 and a blue indicator for the current destination. Phone navigation and form fields use 16 pixels. The bundled UIF icons identify destinations in both navigation and search. Inline SVGs keep essential controls and dynamically added rows independent of icon initialization.

**Local verification**

- Chrome checked all 25 sidebar destinations plus Create Page, Create Post, Upload Media and Customize Newspaper at 320, 390, 820 and 1470 pixels. The final checks found no horizontal page or header overflow and no missing UIF icons. The mobile header measured 57 pixels and the desktop header 64 pixels.
- Checked sidebar persistence after reload, the current page near the end of navigation, keyboard focus in the drawer, Escape, the account menu and keyboard search. Load More showed all 110 media files. The tests covered restricted roles, Unicode initials, output escaping and the logout form's CSRF field.
- The regression run passed 89 PHP and three JavaScript entrypoints. Association, E-commerce and Newspaper delivery checks covered inventory only. After the final icon changes, 18 focused PHP checks including smoke and all three JavaScript checks passed. All 38 runtime files matched testsite. The original 447 protected files remained unchanged.

## Earlier review

## Objective

Review every Admin Console page reachable from the left sidebar and its associated pages. Each page should be professional, standardized, and provide adequate user guidance for safe operation.

## Review Standard

- Clear page title and purpose.
- Primary actions are visible and use icons.
- Supporting sections explain impact, safety, and next steps.
- Empty states are useful.
- Forms include field-level help and validation expectations.
- Operational pages explain what will happen before users run actions.
- Governance and security-sensitive pages expose audit, retention, and recovery expectations.

## Task List

### Overview

- [x] Dashboard (`/admin`)

### Publish

- [x] Pages list (`/admin/pages`)
- [x] Page editor (`/admin/pages/new`, `/admin/pages/edit/{slug}`)
- [x] Posts list (`/admin/posts`)
- [x] Post editor (`/admin/posts/new`, `/admin/posts/edit/{slug}`)
- [x] Media library (`/admin/media`)
- [x] Media upload action (`/admin/media/upload`)
- [x] Menus editor (`/admin/menus`)

### Site

- [x] Settings (`/admin/settings`)
- [x] Themes (`/admin/themes`)
- [x] Theme templates (`/admin/theme-templates`, `/admin/theme-templates/edit/{theme}/{file}`)
- [x] Static Export (`/admin/export-static`)
- [x] Cache (`/admin/cache`)

### Governance

- [x] Users list (`/admin/users`)
- [x] Create user (`/admin/users/new`)
- [x] Updates (`/admin/updates`)
- [x] Audit Log (`/admin/audit`)

### Intelligence

- [x] Batoi AIF (`/admin/aif`)

## Associated Action Routes

- `/admin/pages/save`
- `/admin/posts/save`
- `/admin/media/upload`
- `/admin/menus/save`
- `/admin/settings/save`
- `/admin/themes/activate`
- `/admin/themes/upload`
- `/admin/theme-templates/save`
- `/admin/theme-templates/restore`
- `/admin/users/save`
- `/admin/updates/check`
- `/admin/updates/backup`
- `/admin/updates/stage`
- `/admin/cache/clear`
- `/admin/export-static/run`
- `/admin/audit/export`
- `/admin/audit/cleanup`
- `/admin/aif/assist`
