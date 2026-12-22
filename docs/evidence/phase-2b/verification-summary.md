# Phase 2B verification evidence (local, 2026-12-20)

These results were produced **locally** while GitHub Actions is
billing-blocked. They are not GitHub Actions results; CI
verification remains pending and PR #30 / PR #31 stay unmerged
until required checks pass.

Environment: PostgreSQL 16, Redis, Laravel Reverb (real server),
Playwright Chromium, PHP 8.5.

| Check | Result | Log |
|---|---|---|
| Full suite, PostgreSQL 16 | 180 passed / 808 assertions, 0 failed | `full-suite-postgres.log` |
| Full suite, SQLite | 174 passed / 788 assertions, 6 skipped | `full-suite-sqlite.log` |
| Realtime vs real Reverb | 11/11 checks passed | `realtime-reverb.log` |
| Playwright E2E | green, 42 screenshots, Visual CI validation passed | `e2e-playwright.log`, `screenshots/` |
| Pint | pass | (in suite run) |
| Larastan (level 5) | no errors | (in suite run) |

New regression coverage: client-bound submission UUID — a retry
after a lost response (browser still holds the original UUID, no
server-session manipulation) returns the original order; an
intentional identical repeat after the received success response
creates a second order; simultaneous same-UUID submissions
produce exactly one order and one kitchen ticket set (QR
interface and forked PostgreSQL concurrency). Earlier passes:
merge rejection for unpaid / partially paid / paid invoices
(voided proceeds); scan-time session binding, first-post-scan
binding, no silent inheritance of a subsequent session.

Screenshots were visually inspected (QR receipt: Invoice #4,
Paid ৳504.00, Balance ৳0.00; floor-plan merge; reconciliation
variance ৳0.00). Logs are sanitized (ANSI codes and local paths
removed); no secrets are included.
