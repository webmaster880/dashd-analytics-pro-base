# Changelog

All notable changes to this project are documented in this file.

## [11.10.10] - 2027-01-01

- **Full 4-Stage Code Refactoring & Stage QA (`11.10.10-beta.1` – `11.10.10-beta.5`):**
  - **Security, Concurrency & Data Integrity:** hardened GitHub updater URL/host checks and Multisite transients, hardened XLSX reader against row-index DoS and zip bombs while allowing benign worksheet hyperlinks and skipping `<rPh>` phonetic runs, unified `dashd_network_sync_lock()` on single-site and Multisite, hardened numeric/CSV parsing and calculated indicator topological sort, moved Excel rollback conflict checks inside SQL transactions (`FOR UPDATE` on MySQL), fixed CSV formula injection and secret masking in admin UI, and fixed Elementor/YOOtheme preview when `table1` is unpublished.
  - **Frontend Runtime & Asset Performance:** extracted inline widget scripts into a single cached `assets/widget-runtime.js` driven by `data-dashd-config`, removed unused `html2canvas.min.js` (194 KB), lazy-loaded `jspdf.umd.min.js` + `widget-pdf-report.js` on PDF click, split `assets/style.css` into conditionally loaded `assets/widget.css` (`dashd-style`) and admin-only `assets/admin.css`, unified Dark Mode observer, and improved semantic HTML/ARIA controls.
  - **SQL, Cache, Sync & Streaming:** reduced transient cache bloat (formatting update dates on read), sargable period range SQL and compact `IN (...)` filters, eliminated N+1 anomaly queries during sync, streamed Excel storage and chunked CSV exports, added orphaned staged-file GC, paginated Leads admin view, and removed dead `includes/legacy-api.php`.
  - **Architecture & Admin UX:** slimmed `dashd-analytics-pro.php` by extracting `includes/helpers.php` and `includes/admin-settings-handlers.php`, unified capabilities to `manage_options`, unified Source Visibility into a single `Save visibility` control with `Public`/`Private` badges and private-source warnings, fixed Excel Import `Reset History` and `Rollback` vertical button alignment, and restored plugin version display in the widget footer note.
  - **Chart Modes (`Line`, `Donut`, `Bar + Log`):** switched single-indicator `All Countries` `Line` and `Donut` charts (and Line detailed table) from cumulative sums to per-country series/slices with interactive country flag pill legends (using solid country colors), percentage tooltips, visible-only negative-value checks, and clean logarithmic axis bounds.
- Published runtime ZIP to GitHub Releases (`v11.10.10`) and deployed to Stage and Production.

## [11.10.9] - 2026-12-31

- **Direct Client Excel (`.xlsx`) Import Pipeline (`XLS-01` – `XLS-05`, `XLS-07a`):**
  - **Zero-dependency XLSX Reader & Security Scanner (`includes/services/class-dashd-xlsx-reader.php`):** parses OOXML `.xlsx` using built-in `ZipArchive` + `DOMDocument` with XXE/`DOCTYPE`, zip-bomb, path traversal, row/column limits, and active blocking of `.xlsm`/`.xlsb`/OLE2 `.xls`, hidden VBA (`vbaProject.bin`), Excel 4.0 XLM macrosheets, ActiveX controls, embedded OLE/executable objects, external workbook links/relationships, and dangerous DDE/exfiltration formulas (`WEBSERVICE()`, `CALL()`, `CMD|...`).
  - **Private Upload Storage (`includes/services/class-dashd-excel-storage.php`):** stores staged/archived `.xlsx` uploads outside direct web access using `.htaccess`, `web.config`, `index.php`, random hex tokens, and a PHP 403-guard wrapper (`.xlsx.php`) verified to return HTTP 403 on Stage.
  - **First-Sheet Read-Only Validator (`includes/services/class-dashd-excel-validator.php`):** validates strictly the first worksheet (ignoring extra sheets with notice), auto-detects `Fact Sheet Total <Q# YYYY>`, maps 4 active countries (`Armenia`, `Georgia`, `Moldova`, `Ukraine`; `Azerbaijan` ignored), maps 7 indicators to `table1`–`table3` with configurable typo/alias rules, and distinguishes numeric `0`, empty cells, missing cells, cached formulas, and formula errors with exact sheet/row/cell coordinates.
  - **Change Preview & Stale Revision Guard (`includes/services/class-dashd-excel-preview-service.php`):** computes `Delta(P) = Cumulative(P) − Baseline(P_prev)` (from prior Excel cumulative snapshot or `SUM(dashd_data_records < P)`), blocks identical re-uploads (`already_imported`), preserves original `record_date` on updates while fixing initial load date on new records, warns on negative deltas and subsequent quarters, and pins SHA-256 `baseline_revision` to reject stale previews.
  - **Atomic Apply, Dedicated History, Safe Rollback & Source Priority (`includes/services/class-dashd-excel-import-service.php`, `includes/admin-excel-import.php`):** applies inside a SQL transaction under `dashd_network_sync_lock()`, recalculates calculated indicators and clears network caches, preserves `dashd_public_sources` default-deny, adds dedicated Multisite network table `dashd_excel_imports` (DB schema `11.1.0`, independent of truncated `dashd_snapshots`), protects newer edits during rollback (`rollback_conflict`), adds manual history cleanup (`Keep last 10`, `Keep last 5`, `Delete rolled-back & failed`, `Clear all`), and introduces Variant A source priority (`Excel Managed — CSV Paused` vs `Remote CSV/API` in `includes/sync-engine.php`).
  - **Regression Tests:** added 124 automated Excel tests (`bin/smoke-excel-validate.php`, `bin/smoke-excel-preview.php`, `bin/smoke-excel-apply-rollback.php`) verified locally and on live Stage MySQL.
- Published runtime ZIP to GitHub Releases (`v11.10.9`) and deployed to Stage and Production.

## [11.10.8] - 2026-12-30

- Stable Production and Stage release promoted from `main` (includes all Stage-verified `11.10.7` changes: shared chart configuration, shared period model, modular widget renderer with theme/lifecycle isolation, and A4 Portrait PDF report engine with bundled static **Noto Sans** Unicode fonts across `EN`, `UK`, `RO`, `HY`, `KA`).
- Published runtime ZIP to GitHub Releases (`v11.10.8`).

## [11.10.7] - 2026-12-30

- Promoted the Stage-verified `11.10.7-beta.1` – `11.10.7-beta.9` release to `main` and Production:
  - **Shared Chart Configuration (`includes/chart-configuration.php`):** unified chart defaults, preset palettes, HEX/RGBA normalization (including 4-digit alpha HEX and YOOtheme RGB/RGBA pickers), switch defaults and builder adapters without migrating saved widgets.
  - **Shared Period Model (`includes/period-model.php`):** extracted pure annual/quarterly period rules shared across analytical reads while preserving authorization-before-cache, `record_date` semantics and response formats.
  - **Modular Widget Renderer (`includes/widget/`):** separated view, controller, chart/table and PDF export partials; isolated per-instance Chart.js theme colors without mutating global defaults; added full widget lifecycle disposal/remount cleanup and PDF failure recovery.
  - **A4 Portrait PDF Report Engine (`assets/widget-pdf-report.js`) + Noto Sans Unicode Fonts (`assets/vendors/fonts/`):** replaced DOM screenshot export with selectable-text A4 PDFs (identical output on desktop and mobile, FlateDecode compression reducing file size to ~107–154 KB), site-local `Report Brand Title` and YoY/QoQ growth toggle in `PDF Branding`, 3-column metadata strip, whole-block table placement with repeated headers on continuation pages, and lazy-loaded static **Noto Sans** (`EN`, `UK`, `RO`, `HY`, `KA`).
- Verified across all 4 Stage country subdomains (`ukraine` EN/UK, `georgia` KA, `armenia` HY, `moldova` RO) and 114 automated PDF checks + full PHP/JS regression suites.

## [11.10.7-beta.9] - 2026-12-30

- PDF-04: enable FlateDecode compression in jsPDF (`compress: true`) and `'FAST'`
  PNG image compression for chart and logo assets, reducing downloaded Stage PDF
  size from ~6.1 MB to ~150–250 KB at full print sharpness.
- Cap rasterized site logo dimensions to 600 px on an opaque white background to
  eliminate unnecessary uncompressed alpha masks in generated PDFs.
- Harden the Stage Playwright smoke test to wait for `load` and the target
  widget chart before triggering PDF export.

## [11.10.7-beta.8] - 2026-12-30

- PDF-01 – PDF-03: replace the DOM screenshot PDF export with a dedicated A4
  Portrait Report Model and jsPDF renderer (`assets/widget-pdf-report.js`)
  producing selectable text and identical output on desktop and mobile.
- Capture charts on a fixed-size light print canvas without mutating widget DOM
  or live dark-mode themes; preserve email-gate, concurrency guard and button
  restoration.
- Add site-local `PDF Branding` fields for `Report Brand Title` (replacing the
  hardcoded header) and optional YoY / QoQ percentage change sublines in PDF
  matrix tables.
- Display a 3-column metadata strip (Displayed Period, Chart View, record-based
  Last updated), whole-block table placement (page 1 if it fits, otherwise page 2
  with repeated headers on page 3+) and a vertical-divided `Total` column.
- Bundle static **Noto Sans** TTF fonts (`NotoSans`, `NotoSansArmenian`,
  `NotoSansGeorgian`, SIL OFL 1.1) with lazy loading, memory caching and
  mixed-script run routing across `en`, `uk`, `hy`, `ka` and `ro`.
- Add 109 Node/jsPDF PDF regressions (`bin/smoke-pdf-report.js`) and extend the
  Stage Playwright smoke test to validate downloaded `%PDF-` bytes.

## [11.10.7-beta.7] - 2026-12-30

- T4: add an external-Playwright Stage browser smoke test for desktop and
  mobile theme isolation, widget disposal/remount and PDF download.
- Document how to run the test without adding browser dependencies to the plugin.
- Verified the installed Stage candidate at desktop and mobile sizes. Retained
  Playwright and Chromium in the personal Codex browser-tools directory.

## [11.10.7-beta.6] - 2026-12-29

- T3: dispose removed widgets, disconnect theme observers, cancel scheduled
  callbacks and destroy chart and sparkline instances.
- Remount reinserted widget elements and ignore stale asynchronous responses.
- Stage verified removal, remount, repeated initialization and dark-mode changes
  with seven live charts and no chart retained on the detached canvas.

## [11.10.7-beta.5] - 2026-12-29

- T2: isolate chart text, grid and border colors in per-instance options instead
  of mutating global Chart.js defaults.
- Redraw on actual dark-mode transitions, not unrelated document class changes.

## [11.10.7-beta.4] - 2026-12-29

- T1: restore widget DOM and the export button in a finally block even when
  PDF preparation fails before capture. Preserve header nodes and legend styles.
- Prevent overlapping PDF exports per widget. Stage verified injected preparation
  and capture failures, double-click protection and a successful PDF download.
- Continue the Stage-only architecture work; Chart.js isolation, widget lifecycle
  and broader browser regression coverage remain separate tickets.

## [11.10.7-beta.3] - 2026-12-29

- Split the widget renderer into a view, per-widget controller, chart/table
  rendering and PDF export partials.
- Preserve the existing closure state, PHP translations, script queue and AJAX
  preview behavior without changing saved widgets or database schemas.
- Stage-only candidate on `feature/shared-chart-configuration`; Production is
  not part of this change.
- Verified four rendered HTML snapshots against the previous implementation on
  Stage, seven dashboard charts and a PDF download.

## [11.10.7-beta.2] - 2026-12-29

- Stage-only period-model extraction on `feature/shared-chart-configuration`; stable Production remains 11.10.6.
- Moved range normalization, annual/quarterly display planning, annual summation-quarter selection and latest-period controls into a database-free module shared by both read methods.
- Preserved Q4-only annual values, quarterly sums for completed years, separate incomplete-year quarters, range behavior, zero/negative values and existing response formats.
- Kept SQL, publication checks before cache reads, source/indicator filtering, caching and record-date handling in the existing read adapter. No database or saved-widget migration.
- Added exhaustive period-model regressions and temporary-table API checks for sums, gaps, selected indicators, multiple sources, negative/zero values, latest periods and reversed ranges.
- Stage validation matched 360 explicitly uncached old/new responses across five sites, existing saved chart/content snapshots and seven rendered dashboard charts on desktop/mobile. Production remained unchanged.

## [11.10.7-beta.1] - 2026-12-29

- Stage-only chart configuration refactor on `feature/shared-chart-configuration`; production release remains 11.10.6.
- Centralized chart defaults, preset values and normalization behind one shared module used by the renderer and builder adapters.
- Preserved existing builder field names, saved palette formats, legacy source fallback, switch defaults and shortcode date escaping without a content migration.
- Unified HEX validation, including four-digit alpha colors accepted by builders but previously discarded by the renderer.
- Added database-free configuration and actual-builder-entrypoint regressions; existing YOOtheme Advanced controls remain intact.
- Verified actual Stage save/reopen cycles in YOOtheme Pro and Gutenberg with custom/preset palettes and saved chart settings; Elementor remains deferred by request.
- Fixed YOOtheme native RGB/RGBA color-picker serialization dropping alpha colors and shifting subsequent country colors. Values are converted to validated HEX without rewriting saved widgets.

## [11.10.6] - 2026-12-20

- Completed the four Loco Translate catalogs and regenerated their MO files.
- Made additional chart/PDF, settings, sync status and YOOtheme builder labels translatable.

## [11.10.5] - 2026-12-20

- Bundled Loco Translate-compatible PO/MO catalogs for Ukrainian, Armenian, Georgian and Romanian, combining existing translations with approved WPML strings.
- Refreshed the gettext template and corrected the plugin text domain and language directory metadata. Site-specific WPML settings remain untouched.

## [11.10.4] - 2026-12-08

- Added explicit network-wide source publication controlled on the data management site; new sources are private by default, and grants are bound to source IDs.
- Both read APIs authorize all requested sources before cached responses. Mixed private-source and malformed indicator requests fail closed instead of falling back to a whole source.
- Added permission- and nonce-protected private previews, separate public/preview caches and cache invalidation on publication changes. Sources with orphaned records no longer become public automatically.
- Promoted the Stage-verified publication controls to Production; explicitly published existing table1, table2 and table3 to preserve the approved public charts. Other installations must approve their sources after upgrading.
- Added 42 isolated publication regressions, including actual sources-tab rendering, numeric source keys, permission/nonce enforcement, mixed requests, revocation and private/public cache separation.

## Operations - 2026-12-08

- Transferred shared-data administration on Stage and Production from Ukraine (site ID 2) to the main network site (ID 1), including daily synchronization scheduling and notification settings. Existing shared tables, identifiers, values and record dates were preserved; plugin version remains 11.10.3.

## [11.10.3] - 2026-12-08

- Restricted previously unguarded release/test PHP entrypoints to CLI before file operations; WP-CLI helpers also require CLI SAPI.
- Runtime ZIPs now use an explicit allowlist and omit developer tooling, tests, repository metadata, and build scripts. Operational WP-CLI helpers are packaged separately for deployment outside web document roots.
- GitHub updates require the matching runtime ZIP and no longer fall back to repository source archives, CLI archives, or unrelated assets.
- Moved the local development repository out of the local WordPress web directory. Updated deployment and maintenance instructions for the split packages.
- Promoted the Stage-verified runtime-only package to the production release.

## [11.10.2] - 2026-12-08

- Patch republish of the fixed default country palette to Stage and Production. Runtime behavior is unchanged from 11.10.1; asset versions are refreshed.

## [11.10.1] - 2026-12-08

- Fixed the default country palette: Ukraine `#7FD3F7`, Armenia `#BEE00F`, Moldova `#AF9BE2`, Georgia `#336DFF`, including translated country labels and existing widgets using the standard palette.
- Default country colors no longer depend on country ordering. Custom palettes and other presets retain their existing behavior.

## [11.10.0] - 2026-11-09

- Added opt-in network storage for analytical data with a WP-CLI plan, copy, enable, and rollback flow. The authoritative site supplies the shared data; local tables and saved indicator IDs are preserved.
- Restricted shared data administration to network administrators on the owner site. Shared synchronization runs only on the owner with a database lock, network logs and cache revision; sync and notifications start disabled until the rollout is verified.
- Kept lead data, presentation settings, and widget configuration local. Shared record dates use the owner's timezone.
- Promoted the Multisite build verified on stage to the production release.

## [11.9.24] - 2026-10-25

### Fixed
- The chart/PDF `Last updated` label now uses the latest stored `record_date` among the chart's selected records instead of the last synchronization run. Unchanged imports no longer advance this label.
- Update dates follow indicator/source selection, period bounds, annual quarter aggregation, and country selection; records from unrelated charts do not affect the date. Missing dates display `--`.

### Changed
- Read API responses include record-based `last_updated_at` and formatted country-specific dates while preserving the `last_sync` field for compatibility. Cache keys distinguish the new date semantics.
- Added API regression checks using session-only temporary tables; existing date formats, month case options, timezone behavior, and PDF labels are preserved.

## [11.9.23] - 2026-10-21

### Added
- Per-chart `Last updated: date format` and `Month name` controls in Constructor, YOOtheme Pro, Elementor, and Gutenberg, with WordPress/PHP format templates and inheritance from Settings > Display.
- A lowercase month option for full and abbreviated month names, also available in global display settings and its live preview. Localized grammatical forms, literal text, and the WordPress timezone are preserved.

### Changed
- Chart data cache keys include each chart's effective date format and month case; PDF reports use the same formatted update label.
- Extended WordPress-core date checks cover month case inheritance, Unicode/genitive forms, locale restoration, and escaped date templates passed through a builder shortcode.

## [11.9.22] - 2026-10-15

### Fixed
- Public chart API rate limiting now uses a fixed expiry window: rejected requests no longer prolong a 429 block, and responses include `Retry-After`.
- Cached chart and period responses no longer consume the public API rate limit.
- Widgets reuse in-flight and recently loaded API responses across identical charts, debounce rapid period changes, and redraw already loaded data when switching chart type.
- Failed chart requests now replace the spinner with a readable error and retry button; repeat builder initialization no longer attaches duplicate event handlers.

## [11.9.21] - 2026-10-05

### Added
- `Custom Palette` alongside preset color schemes in Constructor, Elementor, Gutenberg, and YOOtheme Pro; country colors now follow `Country Display Order` in this mode, while widgets without a palette mode retain their saved appearance.
- A database schema migration from `DATE` to `DATETIME` for raw-data `record_date`, preserving legacy dates with unknown time set to midnight.

### Fixed
- External sync, CSV import, and manual raw-data edits now preserve each record's timestamp when `val` is unchanged; new and changed values receive WordPress-local date and time.
- `Updated` counts only actual value changes, so unchanged syncs report `New: 0` / `Updated: 0` in logs and Telegram; calculated indicator writes are included in the totals.
- Added a database-free source-record regression check for insert, unchanged repeat, and value update behavior.

## [Unreleased] - 2026-10-02

### Added
- Per-widget `show_negative_values` switch in Constructor, Elementor, Gutenberg, and YOOtheme Pro; hidden negative values are omitted from charts, tables, totals, and exports without changing stored raw data.
- `Settings → Display`: Last updated date format presets, a custom WordPress/PHP template, and a live server-rendered preview.
- A shared date formatter for chart/API update timestamps and PDF reports, with WordPress timezone and page-language support when the language pack is installed.
- Empty format uses WordPress date/time settings; the existing `d.m.Y H:i` format remains the default.
- Date-format smoke checks using WordPress core cover presets, timezone offsets, locale restoration, missing dates, and template validation.
- Verified manual update-check results: installed/latest DashD versions, available update count, and provider error messages stored per administrator.
- A WP-CLI helper for running only due plugin update checks, including Multisite subsite callback registration, plus updater regression checks.

### Fixed
- `Check updates now` no longer reports success after failed or skipped WordPress.org/GitHub checks; manual checks bypass provider caches without deleting the shared plugin update transient.
- Multisite subsite cron now checks DashD GitHub releases even when WordPress does not register its own `wp_update_plugins` callback; existing provider TTL and other plugins' update entries are preserved.

### Changed
- Widget data cache keys include the effective date format, locale, and timezone; saving the setting invalidates plugin caches.
- README documents date templates, localization, preview, and fallback behavior.

## [Unreleased] - 2026-05-27

### Changed
- Admin operations layout restructured:
  - `Global Synchronization`, `Auto-Synchronization (WP Cron)`, and `Danger Zone: Wipe Data` moved from main dashboard to `Settings → Data Sources & Raw Data` (placed above `Connected Sources`).
  - `Recent Sync Logs` moved to dedicated `Settings → Logs` tab.
- Main `Analytics Pro Dashboard` simplified to overview cards plus quick links to new `Settings` locations.
- Action redirects updated to the new structure:
  - manual sync now returns to `Settings → Data Sources & Raw Data` with `status=synced`;
  - auto-sync schedule save now returns to `Settings → Data Sources & Raw Data` with `status=cron_saved`;
  - wipe action now returns to `Settings → Data Sources & Raw Data` with `status=wiped`.
- Constructor button styling aligned:
  - dashicons in constructor action buttons now use unified vertical centering and spacing.
- Admin settings header polish:
  - `Update cache` control rebuilt as compact TTL dropdown (`12h..24h`) with unified styling next to `Check updates now`;
  - improved spacing/alignment and responsive behavior for header action controls.
- Admin action buttons unified:
  - toolbar buttons now use consistent spacing, height, and alignment;
  - colored action/danger buttons now force white dashicons for better contrast.
  - plugin action submit buttons now override third-party admin CSS margins (for example WPML button rules) to prevent vertical jumping.
  - header action buttons now explicitly preserve plugin hover/focus/active colors against third-party button rules.
- Raw data period interpretation updated:
  - years with `Q4` are treated as completed annual periods;
  - completed years aggregate all available quarters into one annual chart value;
  - years without `Q4` remain quarter-by-quarter in charts and trend tables.
- Negative raw values are now treated as soft data quality warnings instead of being blocked:
  - admin Raw Data rows with negative values are highlighted and marked as `Needs review`;
  - frontend chart points/bars and detailed table cells show warning markers/tooltips;
  - `Donut` view falls back to `Bar` and `Log` scale falls back to `Linear` when negative values are present.
- Frontend data quality warnings can now be controlled per widget via `show_data_warnings`.
- Frontend/API widgets can now limit chart output with optional `period_start` / `period_end` shortcode attributes (`YYYY-QN`).
- Negative stacked bar segments now receive rounded outer edges on the negative side of the axis.
- Country flag legend now renders as rounded color pills matching each chart series color.
- Country flag markers in chart legends now render without an outline while keeping circular clipping.

### Added
- Admin Constructor period range dropdowns for selecting the visible chart window.
- Period range controls added to YOOtheme Pro, Elementor, and Gutenberg integrations.
- Country `Flag URL` field in `Countries Translation`, including CSV import/export support.
- Optional frontend HTML legend with circular country flags; falls back to circular color markers when no flag URL is set.
- New `Settings → Logs` management actions:
  - export sync logs to CSV;
  - clear sync logs (with confirmation).
- New settings notice for logs cleanup status (`status=logs_cleared`).
- Documentation update for `build.sh` options:
  - `--comment`;
  - `--yes`;
  - auto commit/push and final status line behavior.
- `get_dashd_periods_split` response extended with period availability metadata:
  - `year_quarters` map of available quarters per year;
  - `latest` period object (`year` + `quarter`) for deterministic default selection.
- GitHub-based plugin updater module:
  - WordPress admin now can show new-version notifications from GitHub Releases;
  - supports private repositories via token (`DASHD_GITHUB_TOKEN`);
  - update metadata and plugin info are injected through native WP update hooks.
- `Settings` header now includes `Check updates now` action to force refresh plugin update metadata.
- Release automation in `build.sh`:
  - new `--publish-release` option creates/pushes tag and publishes (or updates) GitHub Release ZIP asset via `gh` CLI.
- GitHub updater cache TTL control:
  - new admin setting in `Analytics Pro → Settings` (`Update cache (hours)`);
  - saved option `dashd_github_updater_cache_ttl_hours`;
  - bounded cache window `12..24` hours with instant cache reset after save.
- New data quality warning toggle added to shortcode generation and builder integrations:
  - Admin Constructor;
  - Elementor;
  - Gutenberg;
  - YOOtheme Pro.

### Fixed
- PDF report export now preserves the custom HTML legend styling:
  - country legend pills keep their chart colors in generated PDFs;
  - circular flag/color markers are normalized before `html2canvas` capture;
  - a temporary PDF-only legend is injected from visible chart datasets when the interactive or canvas legend is hidden;
  - the PDF-only legend now uses an isolated class and inline layout styles to avoid being hidden by frontend legend CSS;
  - PDF-only legend is now drawn into the final captured canvas after `html2canvas`, bypassing DOM capture issues;
  - PDF legend placement now uses the capture scale from the chart width so it is inserted below the chart instead of overlapping the X axis;
  - PDF legend insertion now anchors just below the chart box and shifts the full table block down instead of drawing inside the table wrapper;
  - Chart.js canvas legend is temporarily disabled during PDF capture to avoid duplicate legends;
  - export uses safer image capture options to avoid cross-origin flag images breaking PDF generation.
- Multi-indicator default period selection:
  - widget no longer defaults to `Q4` for the latest year when `Q4` data is missing;
  - default now resolves to the latest actually available quarter of the latest year.
- Quarter controls stability:
  - quarter buttons/select are now rebuilt per selected year and guarded against unavailable quarter picks.
- README expanded with step-by-step `DASHD_GITHUB_TOKEN` generation guide (Fine-grained PAT) and public/private repo requirements.

## [11.7.16] - 2026-05-18

### Added
- Bar behavior controls across all builders/integrations:
  - `bar_orientation` (`horizontal` / `vertical`);
  - `bar_stacked` (`stacked` / `normal`).
- New optional widget parameter `country_order` for manual country sorting (comma-separated country names).
- Country order control added to:
  - Admin Constructor;
  - Elementor widget settings;
  - Gutenberg block inspector;
  - YOOtheme widget settings + render helpers.

### Improved
- Frontend chart controls updated:
  - country selector moved to top and centered;
  - legend moved below chart with circular color markers;
  - bar-orientation and stacked/normal controls hidden on frontend UI while logic remains active from saved settings.
- Single-indicator yearly bar mode upgraded:
  - chart now renders by years;
  - yearly value is resolved from the latest available quarter for each year.
  - years direction is now orientation-aware:
    - `horizontal`: ascending left-to-right;
    - `vertical`: ascending bottom-to-top.
- Bar rendering quality:
  - unified corner rounding strategy bound to bar thickness;
  - `normal` bar mode now applies rounding per each bar;
  - grouped `normal` bars now include spacing between country bars.
- Default color palette updated to:
  - `#336DFF, #AF9BE2, #3B82F6, #BEE00F, #7FD3F7`
  - applied consistently in shortcode defaults, constructor presets, preview fallback, and builder integrations.

### Fixed
- Indicator-based data source rendering:
  - fixed cases where selected indicator(s) still rendered by full table;
  - fixed multiple-indicator rendering regressions in frontend and builder previews.
- Restored reliable chart rendering in constructor/frontend after indicator-mode refactor regressions.

## [11.4.6] - 2026-04-22

### Added
- Sync service layer expanded:
  - `DashD_Sync_Dictionary_Service` for indicator/country ID resolution.
  - `DashD_Sync_Source_Record_Store` for per-source records map, snapshot preparation, and upsert operations.

### Improved
- `dashd_sync_repository()` refactored to delegate dictionary lookup and source record persistence to dedicated services.
- Bootstrap loading order updated to register sync services before `sync-engine` execution.

### Performance
- Snapshot path optimized for large sources:
  - initial existing-record preload no longer fetches `val` field;
  - full snapshot rows with `val` are now loaded lazily only when full snapshot mode is actually used.

## [11.3.2] - 2026-04-22

### Improved
- Frontend mobile UX (portrait smartphones): chart controls are now rendered as compact dropdowns (`View`, `Scale`, `Year`, `Quarter`) to prevent control overflow.
- Chart axis labels now support adaptive multi-line word wrapping (up to 2-3 lines) for long indicator names on both mobile and desktop.

### Performance
- Sync engine (JSON/CSV ingestion) optimized to reduce query pressure:
  - in-memory caches for indicator/country ID resolution;
  - per-source in-memory upsert map for `dashd_data_records`;
  - reduced repeated point lookups in hot loops.
- Snapshot preparation path optimized to reuse already loaded source records instead of extra repetitive reads.
- Calculated indicators engine optimized by replacing per-period value lookups with batched preloading and in-memory maps.
- Added DB indexes for high-frequency lookup paths in `dashd_data_records`:
  - `(source_key, indicator_id, country_id, data_year, data_quarter)`
  - `(indicator_id, country_id, data_year, data_quarter)`

### Security
- Public lead-capture endpoint no longer performs synchronous DNS checks (`checkdnsrr`) in request path; replaced by fast domain syntax validation to avoid latency amplification under load.
- Constructor preview hardening:
  - AJAX preview now accepts only sanitized `dashd_widget` attributes (instead of generic shortcode execution);
  - preview executes only widget bootstrap script marked with `data-dashd-widget-boot="1"`.
- `Danger Zone: Wipe Data` updated to perform full plugin data wipe (records, snapshots, leads, sync logs) with clearer UI/confirmation messaging.

## [11.2.15] - 2026-04-21

### Added
- Data Sources admin: edit workflow for existing sources (`type`, `method`, `label`, `url`, `headers`) with immutable `source_key`.
- New formula documentation section in `README.md` with syntax, limits, and valid/invalid examples.

### Improved
- Public API (`get_dashd_modern_data`, `all=true`) performance safety:
  - bounded periods/rows/countries/indicators;
  - SQL `LIMIT` guards;
  - faster period indexing;
  - optional `truncated` flag in response when limits are reached.
- Public API (`get_dashd_periods_split`) now returns a bounded year list.
- Calculated indicators engine hardening:
  - strict formula normalization/validation before execution;
  - safe target-source normalization;
  - guardrails for invalid operands and out-of-range periods;
  - bounded processing scope for indicators/periods/target sources.

### Security
- Sensitive settings handling upgraded:
  - constants-first resolution for runtime secrets (`Telegram`, `CRM webhook`, `Slack webhook`);
  - safer persistence path with `autoload = no` for sensitive options;
  - admin UI masks/disables fields when values are managed via `wp-config.php`.
- CSV import hardening for dictionaries and raw data:
  - upload validation (errors, MIME/extension, size, readability);
  - row/column caps;
  - strict column whitelisting and sanitization on import (prevents mass assignment from arbitrary CSV headers).
- Formula pipeline hardening:
  - invalid calculated formulas are rejected on create/import and auto-disabled on bulk save.
- Admin schedule save hardening:
  - `dashd_auto_sync` now strictly whitelists `enabled|disabled`.

## [11.2.0] - 2026-04-17

### Added
- YOOtheme Pro widget: custom HEX palette override (`Custom Palette`) in addition to preset palettes.
- CSRF nonce protection for public lead-capture AJAX endpoint.

### Improved
- YOOtheme Pro widget settings schema aligned with standard editor behavior; `Advanced` tab structure stabilized.
- PDF export layout for wide `line` datasets optimized to reduce truncation and excessive empty space.
- Admin dashboard action cards visual consistency: action buttons aligned to a shared baseline.

### Fixed
- Restored chart legend toggle behavior (show/hide datasets by legend click).
- Fixed SVG logo handling in PDF export pipeline (admin preview/save + generated report output).
- Fixed YOOtheme integration regressions that could leave widgets in perpetual loading state.
- Removed html2canvas tainted-canvas warnings from hidden/zero-size sparkline canvases during export.

### Security
- Hardened source/webhook input validation and URL sanitization (safer external target handling).
- Strengthened lead-capture abuse controls (validation, throttling/deduplication, request integrity checks).
- Safer client IP resolution defaults for rate limiting; forwarded headers now opt-in via filter.

## [11.0.24] - 2026-04-16

### Added
- Automated version bump flow via `bin/bump-version.php` integrated into release process.

### Improved
- PDF export reliability with SVG logos: image preloading and SVG-to-PNG conversion before `html2canvas`.
- Runtime and API hardening: safer defaults, stricter input validation, and fail-safe guards.
- Admin input safety for source creation and raw value update handlers.
- Documentation and release instructions aligned with current build scripts.

### Fixed
- YOOtheme Pro widget initialization regression that caused infinite loader spinner in builder/frontend contexts.
- Chart legend interaction restored (dataset show/hide toggle on click).
- Language fallback aligned with DB schema (`EN/UK/HY/RO/KA`) to prevent invalid localized SQL column lookups.
- Legacy AJAX compatibility endpoints restored and missing callback wiring fixed.
- Duplicated frontend style enqueue removed; CSV export guarded against empty table state.

## [10.1.x]

### Added
- SVG upload support for administrators.
- PDF logo width control.
- PDF branding improvements.

## [10.0.9]

### Improved
- Custom display sorting (`sort_order`) for indicators and countries.
- Instant recalculation path improvements.

## [10.0.5]

### Added
- Webhook integrations for leads.
- Anomaly alerting integrations.
- Formula engine expansion.
