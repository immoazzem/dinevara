# Dinevara v1 Acceptance Matrix — Phase 0 through Phase 2C

Consolidated acceptance state after the Phase 2C corrective pass
(2026-12-20). Verification is split into three honest buckets:

- **CI-verified** — proven by GitHub Actions runs on `main` or
  merged PRs.
- **Locally verified** — proven by the local PostgreSQL / SQLite /
  Redis / Reverb / Playwright runs recorded in the phase audits
  and `docs/evidence/`. Local verification is real evidence, but
  it is not CI.
- **Unverified** — implemented but not yet proven by either, or
  proven only in a narrower scope than the claim.

GitHub Actions has been billing-blocked since 2026-12-18 (the
account exhausted its 2,000 included minutes; they reset
2027-01-01). Everything merged through Phase 2B's first five PRs
is CI-verified; PRs #30/#31 and the Phase 2C stack (#32–#37 plus
the corrective PR) are locally verified and stay unmerged until
CI passes. Merge order: #31 → #30 → #32 → … → #37 → corrective.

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
| P1-08 Phase audit + three corrective rounds (POS completeness, visual, modifier display, billing) | CI-verified | Main CI #120 green, 106 tests / 387 assertions at acceptance |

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
| P2B-01 Product editor (dietary tags, allergens, verification) — PR #26 | CI-verified (merged `57e0b6c`) | `docs/PHASE-2B-AUDIT.md` §1 |
| P2B-02 Secure QR ordering + tracking + service requests — PR #27 | CI-verified (merged `d64568f`) | Session-bound guest identity, scan-time binding |
| P2B-03 Interactive floor plan — PR #27 | CI-verified (merged) | States, open/bill/transfer/close, merge interface |
| P2B-04 Full KDS (stations, expo, timers, 86 sync, sound) — PR #28 | CI-verified (merged `0dfee55`) | KDS E2E end-outcome assertions |
| P2B-05 Reverb realtime + polling fallback + live badge — PR #29 | CI-verified (merged `9f24491`); realtime behaviour locally verified | Real-Reverb 11/11 local checks (`scripts/realtime-verify.mjs`) |
| P2B-06 E2E evidence + portfolio release — PR #30 | Locally verified, CI pending | Playwright Visual CI green locally; PR open |
| Phase 2B corrective rounds 1–3 — PR #31 | Locally verified, CI pending | PG 180/808, SQLite 174/788 (6 skipped), Reverb 11/11, E2E green at round 3; `docs/PHASE-2B-AUDIT.md` §7 |

## Phase 2C — Customer experience + management (conditionally accepted 2026-12-20; corrective pass in this PR)

| Task | State | Evidence |
|---|---|---|
| P2C-01 Customer accounts (OTP phone-first auth, addresses, history/reorder) — PR #32 | Locally verified, CI pending | `CustomerAccountTest`; corrective: atomic single-use OTP, prior-code invalidation, rate limits, production OTP fail-closed, cross-tenant login fix |
| P2C-02 Online pickup/delivery ordering (zones/fees/minimums, token tracking) — PR #33 | Locally verified, CI pending | `OnlineOrderingTest`; corrective: atomic checkout (order+tickets+invoice+loyalty one transaction), duplicate-submission safety, full tracking breakdown |
| P2C-03 Reservations + waitlist (seat→linked session) — PR #34 | Locally verified, CI pending | `ReservationTest`; corrective: transactional table locking with PG forked concurrency test, locked state transitions |
| P2C-04 Loyalty + verified reviews — PR #35 | Locally verified, CI pending | `LoyaltyReviewTest`; corrective: redemption capped to absorbable blocks, explicit shared-table redeemer, refund/void reversal, zero-total settlement, paid+completed review eligibility |
| P2C-05 Management reports + CSV — PR #36 | Locally verified, CI pending | `ReportsTest`; corrective: invoice-line reconciliation net of refunds, voided/cancelled exclusion, branch-local peak hours, refunded/net columns, CSV formula sanitization |
| P2C-06 v1 audit + release preparation — PR #37 + corrective PR | Locally verified, CI pending | `docs/PHASE-2C-AUDIT.md` (revised), this matrix, `docs/evidence/phase-2c/` |

## Cross-cutting invariants

| Invariant | State | Evidence |
|---|---|---|
| Tenant isolation on every query path | CI-verified through 2B merges; locally verified for 2C | Global scope + `withoutTenantScope()` only where explicit; cross-tenant tests per slice |
| Money in integer paisa; issued history reversed, never edited | CI-verified / locally verified (2C) | `Money` value object; voids/refunds as reversals; loyalty reversals append-only |
| Authorization per action (Livewire + policies + route middleware) | Locally verified (2C corrective) | `billing.charge` on cash collection, `DeliveryZonePolicy`, `ReviewPolicy`, `can:reports.view`; user-correct Gate membership resolution |
| Concurrency safety (payments, QR submissions, reservations, OTP) | Locally verified on PostgreSQL (forked tests) | `ConcurrencyTest`, `Phase2cCorrectiveTest` forked cases; SQLite runs skip PG-only cases (6 skipped) |
| Bilingual EN/BN UX with Bengali typography | Locally verified | `:lang(bn)` line-height + Noto Sans Bengali/Hind Siliguri stack; E2E font assertion |
| Responsive layouts, 44px touch targets, no clipped/overlapping values | Locally verified | Playwright visual-regression assertions (stats layout incl. ৳1,234,567.89, active-tab contrast, overflow, touch targets) desktop + mobile |

## Unverified / pending (stated plainly)

- **CI for PRs #30, #31, #32–#37 and the corrective PR** — blocked
  by the GitHub Actions minutes limit until 2027-01-01 (or MH
  raising the budget / providing a self-hosted runner). Local
  runs mirror the CI gates (Pint, Larastan, Pest on PostgreSQL +
  SQLite, Reverb, Playwright) but are not CI.
- **Physical thermal printing** — print views verified as
  rendered 80mm HTML, not on hardware.
- **Production OTP delivery** — no SMS provider is configured;
  production fails closed by design until MH chooses a provider.
- **Real payment gateways** (bKash/Nagad/card online) — methods
  are recorded, not charged through a gateway; Phase 3 scope.
- **Hosting/deployment** — not purchased or deployed; blocked
  pending MH's explicit approval.

## Final verification numbers (Phase 2C corrective pass, local)

From the corrective-pass runs recorded in
`docs/evidence/phase-2c/`:

- PostgreSQL suite: **247 passed / 1092 assertions, 0 failed**
- SQLite suite: **239 passed / 1069 assertions, 8 skipped**
  (PostgreSQL-only concurrency tests)
- Redis: healthy (PING/INFO); queue-survival and
  failover-recovery tests pass (`docs/evidence/phase-2c/redis.log`)
- Reverb realtime checks: **11/11**
- Playwright E2E Visual CI: **passed**, 56 screenshots
  inspected; mobile perf within budget (home 304ms/164KB,
  menu 267ms/160KB)
- Pint + Larastan (level 5): clean
- Round-2 regressions: `Phase2cFinalPassTest` (15 tests) —
  split quantities, refund business dates, POS isolation,
  Filament branch enforcement
