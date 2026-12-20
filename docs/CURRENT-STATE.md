# Current State

Updated: 2026-12-20 (Phase 2B officially accepted after three corrective rounds; Phase 2C approved and implemented: P2C-01 customer accounts with phone-first OTP auth, P2C-02 online pickup/delivery ordering with zones/fees/minimums and token tracking, P2C-03 reservations + waitlist with seat-to-session integration, P2C-04 loyalty earn/redeem with void refunds and verified reviews with moderation, P2C-05 management reports with CSV exports, P2C-06 v1 audit; stacked PRs on the corrected Phase 2B code; PRs #30/#31 and the 2C stack stay unmerged until required CI checks pass — GitHub Actions billing-blocked (included minutes exhausted, reset 2027-01-01), so verification is local: PostgreSQL + SQLite suites, real-Reverb 11/11, Playwright E2E with inspected screenshots; merge order #31 → #30 → 2C stack; Phase 3/hosting/deployment blocked pending MH approval)

## Versions (verified)

- Laravel 13.47.0 · PHP runtime 8.5 latest patch, 8.6 matrix-green (ADR-0008;
  exact patches printed by CI on every run)
- Livewire 4.4.13 · Filament 5.12.6 · Horizon 5.52 · Reverb 1.15 · Predis 3.8.1
- Pest 5.4.0 · PHPUnit 13.4.7 · paratest 7.29 · Larastan 3.16 · Pint 1.33
- Frontend: Vite 8 + Tailwind CSS 4 (`npm ci && npm run build` in CI)

## Phase 1 status (v3.1 task definitions)

- [x] Verification corrections: Redis queue-survival test with real Redis
  (ADR-0011), strict Horizon/Reverb boot checks that fail CI on failure
- [x] P1-01 Menu (categories, products, modifiers, branch pricing/availability,
  Filament admin, bilingual demo menu) — merged PR #2, main CI #61
- [x] P1-02 Tables & sessions (open/transfer/merge, QR tokens hashed at rest,
  04:00 business-date cut-off) — merged PR #2
- [x] P1-03 Orders (server-authoritative pricing, snapshots, idempotency,
  three status axes, version guards, voids) — merged PR #3, main CI #81
- [x] P1-04 Kitchen (station tickets, item flow, Livewire display) — PR #3
- [x] P1-05 Billing (invoices, VAT exclusive/inclusive, service charge,
  discounts, splits, allocations, refunds) — merged PR #4
- [x] P1-06 Cash (registers, sessions, movements, reconciliation, Z-report) — PR #4
- [x] P1-07 POS (Livewire POS, printable receipt/KOT, Apple-inspired design) — PR #5
- [x] P1-08 Phase audit (`docs/PHASE-1-AUDIT.md`) — conditionally accepted 2026-12-17
- [x] Phase 1 corrective pass: POS modifier picker, no-float money parsing,
  session lifecycle (spec 8.2), stable payment idempotency + concurrent
  PostgreSQL tests, cash management UI, POS completeness, CI screenshots,
  revised audit — merged PR #7 (`fd4109d`) + audit PR #8 (`0b34d42`)
- [x] Visual corrective pass: tenant-aware Filament routes (slug-based,
  404 not 500), responsive POS/KDS layouts with CI overflow assertions,
  visual CI validation (error pages, missing components, duplicate
  screenshots rejected), distinct screenshot evidence — merged
  PR #9/#10 + audit PR #11 (`c84b665`); MH accepted the visual corrections
- [x] Modifier display corrective: selected modifiers + preparation notes
  on KDS and printed KOT, modifier snapshots (EN/BN + price) on invoices
  and receipts, snapshot preservation tests — merged PR #12 (`fb72761`)
  + final audit PR #13 (`c0ca364`); 106 tests / 387 assertions, main CI
  run #120 green. MH gave final Phase 1 approval on 2026-12-17 and approved Phase 2A.

## Phase 2B status

- [x] P2B-01 Product editor (dietary tags, allergens, verification) — PR #26
- [x] P2B-02 Secure QR ordering + order tracking + service requests — PR #27
- [x] P2B-03 Floor plan (states, open/bill/transfer/close, requests) — PR #27
- [x] P2B-04 Full KDS (stations, expo, timers, 86 sync, sound) — PR #28
- [x] P2B-05 Reverb realtime with polling fallback + live badge — PR #29
- [x] E2E evidence + portfolio release — PR #30 (open; CI billing-blocked)
- [x] Phase 2B audit (`docs/PHASE-2B-AUDIT.md`) — conditionally accepted
  2026-12-18; corrective pass: QR guest session binding with revocation
  on rotation/closure/transfer/merge, per-action Livewire authorization,
  fingerprint-stable QR submission keys + partial unique indexes +
  PostgreSQL concurrency tests, floor-plan merge interface, real-Reverb
  local verification (11/11), corrected E2E payment assertions.
  Locally verified on PostgreSQL 16 (172 tests / 765 assertions);
  CI verification pending until the GitHub Actions billing block clears.

## Next task

MH resolves the GitHub Actions billing block (Settings → Billing &
plans); PR #30 then runs CI and merges only on green checks. Phase 2C,
hosting purchases and production deployment stay blocked until MH
explicitly approves.

## Known limitations

- Split-by-items supports two guests in the POS UI; the billing engine
  itself supports arbitrary item groups.
- Print views are verified as rendered HTML (80mm layout), not on
  physical thermal hardware.
- Screenshot evidence is captured at 1440×900 desktop and 390×844
  mobile; other viewports are overflow-asserted but not pictured.
- Realtime requires Reverb + a queue worker; without them the UI
  degrades to polling with a visible badge (verified locally).
- QR guest identity is the browser session bound to one dining
  session and token generation; a new device must rescan the table QR.
- Redis queue survival is proven for connectivity outages with data
  retained; dataset-loss survival requires production AOF persistence
  (ADR-0011). Cache failover keeps sessions and cache available during
  outages (ADR-0009).
- Local scaffolding PHP is a static 8.5.8 build (bulk, includes intl);
  CI verifies the real 8.5/8.6 latest patches.
