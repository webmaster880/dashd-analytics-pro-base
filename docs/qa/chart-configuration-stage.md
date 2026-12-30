# Chart Configuration Stage Validation

Date: 2026-12-29. Candidate: 11.10.7-beta.1.
Branch: `feature/shared-chart-configuration`, based on stable commit `517ef0a`.

## Scope

Runtime plugin files only, deployed to the Stage network. No page/widget migration,
analytical data import, database schema change or Production deployment.

## Completed Checks

- All PHP runtime files passed syntax checks.
- 76 database-free Chart Configuration behavior checks passed.
- 54 actual Elementor/Gutenberg/YOOtheme adapter-entrypoint checks passed using
  minimal host stand-ins, not interactive builder sessions.
- Existing YOOtheme, source-record, request-cache and rate-limit smoke checks passed.
- 44 date-format checks passed against Stage WordPress core on server PHP 8.3.
- 42 publication checks passed using session-only temporary database tables.
- Isolated candidate and installed Stage configurations matched 63 saved charts
  and eight fixtures. Color letter case was normalized for comparison.
- All 573 inspected page/post/builder-metadata content hashes stayed unchanged.
- Main, Ukraine, Moldova, Georgia and Armenia Stage period reads returned HTTP 200
  with successful responses and seven available years.
- Ukraine Stage dashboard rendered all seven charts at desktop 1440x900 and mobile
  393x851; no chart error states or JavaScript errors. No widget overflow on mobile.
- Browser loaded runtime assets with version 11.10.7-beta.1.
- Constructor markup rendered successfully on the owner site; published sources
  remained table1, table2 and table3. Maintenance mode was removed after deployment.
- Production plugin file-tree checksum stayed unchanged. Main remains on 11.10.6.

## Rollback

Stable Stage plugin backup (11.10.6):
`/var/www/vhosts/eu4business-ebrdcreditline.wss-develope.uk/dashd-backups/stage-chart-config.uSpZUo/original-plugin`

Restore that plugin directory on Stage only under short maintenance, preserving
ownership. No database rollback is required for this code-only change.

## Remaining Acceptance

Elementor is not installed on Stage. The user chose not to install it for this QA,
so interactive Elementor saving/reopening remains unverified. No merge into main,
Production update, public GitHub release or stable release tag is authorized here.

## Interactive Editor QA

Tested on the Main Stage site using two temporary draft pages, not published pages
or shared templates. Authentication used a dedicated expiring session without
changing the administrator password or role.

- Gutenberg: inserted the registered Analytics Pro Dashboard block, saved a custom
  palette with 3/4/6/8-digit HEX colors, multiple indicators, period bounds, escaped
  date format, lowercase month name, country order and explicit off switches.
  Reloaded the editor and checked both block attributes and visible controls;
  the block remained valid. Changed to Professional Blue, saved/reopened again
  and verified the frontend used that preset rather than retained custom text.
- YOOtheme Pro 5.0.60: created an individual draft layout with Analytics Widget.
  Saved/reopened multiple indicators, line/log, vertical/non-stacked, period bounds,
  lowercase month/date format, country order, gating and explicit off switches.
  Confirmed the saved JSON and reopened controls. Changed to EBRD Blue Theme and
  bar/linear/horizontal/stacked, saved/reopened again and checked frontend colors.
- The native YOOtheme picker serializes alpha HEX input as `rgba()`. A regression
  first reproduced its omission from the normalized palette. The adapter now
  converts validated RGB/RGBA to HEX, including alpha. Stage frontend rendered
  the stored `rgba(17, 34, 51, 0.27)` as `#11223345` without shifting color slots.
- YOOtheme Advanced field labels (Name, Status, Dynamic Content, ID, Classes,
  Attributes, CSS and Transform) are present. Their values were not modified.
- One Gutenberg preview had a PageSpeed-rewritten jQuery decoding failure and
  a dependent jquery-migrate error; the DashD chart still rendered. Subsequent
  previews loaded jQuery normally. YOOtheme also emitted browser unload-policy
  and view-transition messages. No server/PageSpeed configuration was changed.

Temporary draft pages and their revisions were deleted, the dedicated login session
was revoked and its local/server authentication files were removed. The final
snapshot still matched 63 saved charts, eight fixtures and all 573 content hashes.
The Production plugin file-tree checksum remained unchanged.
The Stage-only RGB/RGBA patch has a file backup at:
`/var/www/vhosts/eu4business-ebrdcreditline.wss-develope.uk/dashd-backups/stage-editor-qa.qdiJSp/chart-configuration.php`
