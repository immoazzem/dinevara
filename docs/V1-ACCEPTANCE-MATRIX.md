# Dinevara v1 Acceptance Matrix — Phase 0 through Phase 2C

**Dinevara v1 technical implementation officially accepted by
MH on 2026-12-20** following independent ChatGPT review of
PR #38 at commit `79e498d8`. All four Phase 2C corrective
rounds are accepted. v1 functionality is frozen: no
additional development or unrelated refactoring. Public
release approval remains separate and pending.

Consolidated acceptance state after the Phase 2C corrective
rounds 1–4 (2026-12-20). Verification is split into three
honest buckets:

- **CI-verified** — proven by GitHub Actions runs on `main` or
  merged PRs.
- **Locally verified** — proven by the local PostgreSQL / SQLite /
  Redis / Reverb / Playwright runs recorded in the phase audits
  and `docs/evidence/`. Local verification is real evidence, but
  it is not CI.
- **Unverified** — implemented but not yet proven by either, or
  proven only in a narrower scope than the claim.

Update 2026-12-22: the repository was made public at MH's
instruction, unblocking Actions (the private-repository
minutes block of 2026-12-18 no longer applies). After the
CI corrective pass (incl. league/commonmark 2.11.1 for
GHSA-3jp3-hwvj-8g9p), all nine outstanding PRs went CI-green
(#38: 260/1187 in CI, matching local) and merged into `main`
in dependency order #31 `30afd3d` → #30 `3969a75` → #32
`f8942a5` → #33 `6b5e805` → #34 `e03ea5d` → #35 `70d5f2e` →
#36 `be7baee` → #37 `0a770a0` → #38 `57a0d3e` (+ `cecef2f`).
Main CI run #310 (`51081964422`) is green, so the full v1
stack is now CI-verified. Independent review of `cecef2f`
then found one financial defect — normal session closure did
not require uninvoiced chargeable items to be billed — fixed
by the session-closure coverage corrective (PR #39,
CI run #311 `51089901840` green). v1.0.0 is not tagged
yet; Phase 3 design remains frozen and unimplemented.

Task IDs below (P0-01…, P1-01…, P2A-01…, P2B-01…, P2C-01…) are
the original specification's phase task IDs, preserved as
written in `docs/SPECIFICATION.md`.

## Phase 0 — Foundation (CI-verified, merged)

| Task | State | Evidence |
|---|---|---|
| P0-01 Repo + stack scaffold (Laravel 13, Livewire 4, Filament 5 ×2 panels, PostgreSQL, Redis) | CI-verified | `docs/PHASE-0-AUDIT.md` §1 |
| P0-02 PHP compatibility gate (8.5/8.6 matrix, ADR-0007/0008) | CI-verified | CI matrix green; exact patches printed per run |
| P0-03 Tenancy core (resolution, global scope, settings, single-tenant mode) | CI-verified | Isolation suite incl. tenant switching |
| P0-04 Identity (users, memberships, branch assignments, role matrix, PIN switch + audit) | CI-verified | Role click-through tests, six roles |
| P0-05 CI pipeline (Pint, Larastan, Pest, audit, build, migration smoke, Horizon/Reverb boot) | CI-verified | Six gates on push/PR |
| P0-06 Docs seed (11 docs + spec, live CURRENT-STATE) | CI-verified | Independent ChatGPT repo review as dry-run |
| P0-07 Foundation seeders (two demo tenants) | CI-verified | Overlapping slugs/settings; isolation suite uses both |
| P0-08 Backup/restore baseline + drill | CI-verified | CI drill verifies counts + joins after restore |
| P0-09 Redis failure test (cache failover, DB sessions, ADR-0009) | CI-verified, limitation documented | Queued jobs pause during outage, resume via retries |
| P0-10 Hosting decision (ADR-0006, nothing purchased) | Accepted | Laravel Cloud Starter demo / Hetzner-class first restaurant |

## Phase 1 — Core operations (CI-verified, merged; officially accepted 2026-12-17)

| Task | State | Evidence |
|---|---|---|
| P1-01 Menu (categories/products/modifiers, branch pricing/86, server pricing) | CI-verified | `MenuTest`; `docs/PHASE-1-AUDIT.md` |
| P1-02 Tables & sessions (open/transfer/merge/close, hashed QR tokens, 04:00 business date) | CI-verified | `TableSessionTest` |
| P1-03 Orders (server pricing, snapshots, idempotency, three status axes, version guards) | CI-verified | `OrderTest` |
| P1-04 Kitchen (station tickets, item flow, KDS, KOT) | CI-verified | `KitchenTest` |
| P1-05 Billing (invoices, VAT modes, service charge, splits, allocations, refunds, voids) | CI-verified | `BillingTest`, `ConcurrencyTest` (PG forked) |
| P1-06 Cash (registers, sessions, movements, reconciliation, Z-report) | CI-verified | Expected-cash formula per spec 8.5 |
| P1-07 POS (Livewire POS, receipt/KOT print, Apple-inspired design) | CI-verified | `PosTest` E2E, `RoleAccessTest`, CI screenshots |
| P1-08 Phase audit + three corrective rounds (POS completeness, visual, modifier display, billing) | CI-verified | Main CI run #127 green at acceptance, 116 tests / 458 assertions (supersedes run #120's 108/395; `docs/PHASE-1-AUDIT.md`) |

## Phase 2A — Public site + CMS (CI-verified, merged; officially accepted 2026-12-18)

| Task | State | Evidence |
|---|---|---|
| P2A-01 Public site shell (tenant site, home/menu pages) | CI-verified | `docs/PHASE-2A-AUDIT.md` |
| P2A-02 CMS editing (Filament "Website" group) | CI-verified | Corrective PRs #22–#25 |
| P2A-03 Live menu (public menu from POS data) | CI-verified | Main CI #162 run `50073880523`, 140 tests / 635 assertions |
| P2A-04 Media pipeline (upload, variants, alt text) | CI-verified | E2E upload evidence in screenshot suite |
| Pre-2A billing correction (MH-ordered) | CI-verified | `docs/PHASE-2A-AUDIT.md` §Billing correction |

## Phase 2B — Floor, QR, KDS, realtime (officially accepted 2026-12-20)

| Task | State | Evidence |
|---|---|---|
| P2B-01 QR guest flow (signed table links, cart, modifiers, idempotent submit, tracking, waiter/bill calls) — PR #27 | CI-verified (merged `d64568f`) | Original QR guest flow as merged; corrective additions locally verified on PR #31 (below) |
| P2B-02 Full KDS (station boards, expo, timers/escalation, sound, 86 action) — PR #28 | CI-verified (merged `0dfee55`) | KDS E2E end-outcome assertions |
| P2B-03 Reverb realtime (tenant/branch channels, auth, polling fallback, connection badge) — PR #29 | CI-verified (merged `9f24491`); realtime behaviour locally verified | Real-Reverb 11/11 local checks (`scripts/realtime-verify.mjs`) |
| P2B-04 Floor plan (visual tables/zones/states, session actions from plan) — PR #27 | CI-verified (merged) | States, open/bill/transfer/close, merge interface as merged |
| P2B-05 Portfolio release (staging demo, README, screenshots, demo script, restore drill) — PR #30 | Locally verified portfolio demo, CI pending | Playwright Visual CI green locally; demo runs locally only — public deployment remains pending (see Unverified / pending) |
| Additional, no specification task ID: product-editor improvements (dietary tags, allergens, verification) — PR #26 | CI-verified (merged `57e0b6c`) | `docs/PHASE-2B-AUDIT.md` §1 |
| Phase 2B corrective rounds 1–3 — PR #31 | Locally verified, CI pending | Corrective additions only (not part of the CI-verified merges above): scan-time session binding, client-bound submission UUID, merge rejection for issued invoices, Livewire authorization, realtime badge. PG 180/808, SQLite 174/788 (6 skipped at round 3; the current suite skips 8 PostgreSQL-only cases), Reverb 11/11, E2E green; `docs/PHASE-2B-AUDIT.md` §7 |

## Phase 2C — Customer experience + management (technically accepted 2026-12-20; corrective rounds 1–4 in PR #38)

| Task | State | Evidence |
|---|---|---|
| P2C-01 Customer accounts (OTP phone-first auth, addresses, history/reorder) — PR #32 | Locally verified, CI pending | `CustomerAccountTest`; corrective: atomic single-use OTP, prior-code invalidation, rate limits, production OTP fail-closed, cross-tenant login fix |
| P2C-02 Online pickup/delivery ordering (zones/fees/minimums, token tracking) — PR #33 | Locally verified, CI pending | `OnlineOrderingTest`; corrective: atomic checkout (order+tickets+invoice+loyalty one transaction), duplicate-submission safety, full tracking breakdown |
| P2C-03 Reservations + waitlist (seat→linked session) — PR #34 | Locally verified, CI pending | `ReservationTest`; corrective: transactional table locking with PG forked concurrency test, locked state transitions |
| P2C-04 Loyalty + verified reviews — PR #35 | Locally verified, CI pending | `LoyaltyReviewTest`; corrective: redemption capped to absorbable blocks, explicit shared-table redeemer, refund/void reversal, zero-total settlement, paid+completed review eligibility |
| P2C-05 Management reports + CSV — PR #36 | Locally verified, CI pending | `ReportsTest`; corrective: invoice-line reconciliation net of refunds, voided/cancelled exclusion, branch-local peak hours, refunded/net columns, CSV formula sanitization |
| P2C-06 v1 audit + release preparation — PR #37 + corrective PR #38 | Locally verified, CI pending | `docs/PHASE-2C-AUDIT.md` §7 (consolidated, incl. §7.13–§7.15), this matrix, `docs/evidence/phase-2c/` |

## Cross-cutting invariants

| Invariant | State | Evidence |
|---|---|---|
| Tenant isolation on every query path | CI-verified through 2B merges; locally verified for 2C | Global scope + `withoutTenantScope()` only where explicit; cross-tenant tests per slice |
| Money in integer paisa; issued history reversed, never edited | CI-verified / locally verified (2C) | `Money` value object; voids/refunds as reversals; loyalty reversals append-only |
| Authorization per action (Livewire + policies + route middleware) | Locally verified (2C corrective) | `billing.charge` enforced server-side on POS bill/split/pay and online cash collection, with unauthorized controls hidden; branch ownership on POS invoice/table/payment selection and on `recordPayment` allocations; cash controls per spec section 10 (`cash.open`/`cash.count` cashier, `cash.close`/`cash.movements` manager, `cash.zreport` restricted) enforced in `CashActions` + `CashPanel`; `DeliveryZonePolicy` + form-level branch enforcement, `ReviewPolicy`, `can:reports.view`; user-correct Gate membership resolution; `PosAuthorizationTest`, `CashAuthorizationTest` |
| Concurrency safety (payments, QR submissions, reservations, OTP) | Locally verified on PostgreSQL (forked tests) | `ConcurrencyTest`, `Phase2cCorrectiveTest` forked cases; SQLite runs skip the PostgreSQL-only cases (8 skipped in the current suite) |
| Bilingual EN/BN UX with Bengali typography | Locally verified | `:lang(bn)` line-height + Noto Sans Bengali/Hind Siliguri stack; E2E font assertion |
| Responsive layouts, 44px touch targets, no clipped/overlapping values | Locally verified | Playwright visual-regression assertions (stats layout incl. ৳1,234,567.89, active-tab contrast, overflow, touch targets) desktop + mobile |

## Unverified / pending (stated plainly)

- **GitHub Actions verification** — resolved 2026-12-22:
  repository public, all nine PRs CI-green and merged, main
  run #310 (`51081964422`) green. The session-closure
  coverage corrective (PR #39) CI run #311 (`51089901840`)
  green, incl. PHP 8.5/8.6, Redis, backup/restore, Playwright.
- **Physical thermal printing** — print views verified as
  rendered 80mm HTML, not on hardware.
- **Production SMS / OTP delivery** — pending: no SMS provider
  is configured; production fails closed by design until MH
  chooses a provider.
- **Real payment gateways** (bKash/Nagad/card online) — methods
  are recorded, not charged through a gateway; Phase 3 scope.
- **Public deployment / hosting** — pending: not purchased or
  deployed; blocked pending MH's explicit approval. The
  P2B-05 portfolio release is a locally verified demo
  (staging-style local run, screenshots, demo script, restore
  drill) — it is not a public deployment.

## Final verification numbers (Phase 2C corrective pass, local)

From the corrective-pass runs recorded in
`docs/evidence/phase-2c/`:

- PostgreSQL suite: **260 passed / 1187 assertions, 0 failed**
- SQLite suite: **252 passed / 1164 assertions, 8 skipped**
  (PostgreSQL-only concurrency tests)
- Redis: healthy (PING/INFO); queue-survival and
  failover-recovery tests pass (`docs/evidence/phase-2c/redis.log`)
- Reverb realtime checks: **11/11**
- Playwright E2E Visual CI: **passed**, 56 screenshots
  inspected; mobile perf within budget (home 282ms/164KB,
  menu 259ms/160KB)
- Pint + Larastan (level 5): clean
- Round-2 regressions: `Phase2cFinalPassTest` (15 tests) —
  split quantities, refund business dates, POS isolation,
  Filament branch enforcement
- Round-3 regressions: `PosAuthorizationTest` (5 tests) —
  POS `billing.charge` enforcement, branch ownership,
  `selectInvoice` loyalty-state clearing
- Round-4 regressions: `CashAuthorizationTest` (5 tests) —
  cash open/count/close/movements/Z-report authorization;
  `TakeawayInvoiceReopenTest` (3 tests) — takeaway context
  derivation and table safety
