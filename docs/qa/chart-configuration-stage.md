# Chart Configuration Stage Validation

Date: 2026-12-29. Candidate: 11.10.7-beta.1.
Branch: `feature/shared-chart-configuration`, based on stable commit `517ef0a`.

## Scope

Runtime plugin files only, deployed to the Stage network. No page/widget migration,
analytical data import, database schema change or Production deployment.

## Completed Checks

- All PHP runtime files passed syntax checks.
- 67 database-free Chart Configuration behavior checks passed.
- 53 actual Elementor/Gutenberg/YOOtheme adapter-entrypoint checks passed using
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

Interactive editing/saving inside Elementor, Gutenberg and YOOtheme was not
performed. Check those editors before promoting this branch. No merge into main,
Production update, public GitHub release or stable release tag is authorized here.
