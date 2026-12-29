# ADR 0002: Shared Annual And Quarterly Period Model

Status: accepted for Stage validation, 2026-12-29.

## Context

The analytical read module combined source authorization, SQL, caching, record
dates, range normalization, display grouping and latest-period controls. Annual
summation-quarter selection and period discovery must agree without rewriting
saved widgets or changing the public response format.

## Decision

Extract `DashD_Period_Model` with the public operations `range`, `display`,
`quarters_for`, `controls` and `source_key`. It accepts already scoped raw periods
and returns plans/keys, not database results. It has no WordPress, cache, SQL,
authorization or clock dependency. Test its behavior through this interface.

Q4 is the completion marker. Q4 alone is an annual value; Q4 alongside other
quarters groups all available quarters into the annual sum. Without Q4, available
quarters remain separate. The read adapter keeps numeric summation (`SUM` and
history accumulation), filtering, row limits and date aggregation unchanged.

Apply ranges before display planning. Preserve reversed-bound swapping, partial
annual sums inside selected ranges, legacy invalid-bound handling, explicit
missing-quarter requests, scoped quarter unions and existing zero-fill behavior.
Do not reinterpret historical data using the current calendar year. Mixed annual
and quarterly records require the existing input convention; this extraction does
not guess whether Q4 might already contain other quarters.

## Verification And Consequences

Use exhaustive quarter subsets, old/new characterization comparisons, SQL checks
on session-local temporary tables and uncached Stage response snapshots. Preserve
authorization before cache returns. Compare real records and saved content before
and after deployment and verify charts in the browser.

This is a code-only Stage prerelease in `feature/shared-chart-configuration`.
No schema migration, saved-content migration, main merge, Production deployment
or public stable release is part of this decision.
