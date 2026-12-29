# Period Model Stage Validation

Date: 2026-12-29. Candidate: `11.10.7-beta.2`.
Branch: `feature/shared-chart-configuration`. Stable Production remains `11.10.6`.

## Scope

Code-only extraction of period rules from the read adapter into
`includes/period-model.php`. No schema changes, analytical imports, publication
changes, saved-widget migration, main merge or public release.

## Automated Checks

- All runtime PHP files passed syntax checks.
- 223 database-free model checks passed on local PHP and server PHP 8.3. They cover
  every quarter subset in both sort directions, gaps, duplicate period rows,
  invalid/open/reversed bounds, annual grouping and latest-period controls.
- 593 one-off comparisons against the pre-extraction implementation matched:
  81 bound combinations and 512 two-year display/sort combinations.
- 30 API checks passed on session-only temporary SQL tables on Stage. They cover
  Q4-only annual records, multi-quarter annual sums, zero/negative values,
  country gaps, previous-year values, explicit absent quarters, selected-indicator
  scoping, mixed sources, partial/reversed ranges, latest selection and record dates.
- Existing regressions passed: 76 chart configuration, 54 builder adapter,
  14 record update-date and 42 source-publication checks, plus YOOtheme integration,
  API rate-limit and JavaScript request-cache smoke tests.

## Real Stage Data

Compared 360 responses from the old and installed read implementations across
Main, Ukraine, Georgia, Armenia and Moldova. Both `get_modern_data` and
`get_periods_split` were exercised for three sources, individual/mixed indicators,
annual/quarter/default/history reads and ranges, including empty results.

The final comparison explicitly bypassed all 360 API transient reads in each
implementation using a non-array `pre_transient` short circuit. Cache writes and
rate-counter updates were disabled only inside those CLI processes. Shared cache
entries, rate-limit configuration and publication settings were not changed.
All old/new responses matched exactly, including update dates.

Record and dictionary hashes stayed unchanged: 224 analytical rows, three sources,
four countries and seven indicators. The deployment comparison also matched
63 saved chart configurations, eight renderer fixtures and all 573 inspected
page/post/builder-metadata content hashes.

## Browser Checks

URL: `https://ukraine.stage.eu4business-ebrdcreditline.wss-develope.uk/dashboard/`.
Chromium on the local Mac, without installing dependencies in the repository.

- All seven charts rendered at desktop 1440x900 and mobile 393x851.
- Chart labels and complete dataset values matched the pre-deployment browser
  snapshot. Completed years remained annual; 2026 retained Q1/Q2 points.
- Existing negative values remained present where enabled.
- No JavaScript console errors or horizontal widget/page overflow were observed.
- Runtime request-cache asset loaded with `ver=11.10.7-beta.2`.
- Inspected desktop/mobile screenshots after dismissing the cookie dialog.

No editor content was created or modified during this step. Interactive builder
save/reopen checks from beta.1 are recorded separately; Elementor remains deferred.

## Deployment And Rollback

Built using `./build.sh` without bump/push/publish options. The runtime ZIP contains
the new period module, but no `bin`, developer tests, `docs` or `.git` directory.
Deployed only to the Stage plugin directory under brief maintenance, with ownership
preserved. Maintenance was disabled after successful comparisons.

Previous Stage plugin backup:
`/var/www/vhosts/eu4business-ebrdcreditline.wss-develope.uk/dashd-backups/stage-period-model.JDt0jG/original-plugin`

Restore that directory to the Stage plugin location under brief maintenance if
required. No database rollback is necessary. The Production plugin file-tree
checksum was identical before and after deployment.
