# Current State

Updated: 2026-12-18 (Phase 2A officially accepted by MH after independent ChatGPT review; Phase 2B in progress — product editor PR #26, QR ordering + floor plan PR #27 and full KDS PR #28 merged, main CI green at 154 tests / 702 assertions; realtime, E2E evidence and portfolio release in flight; Phase 2C/hosting/deployment blocked)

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

## Next task

Phase 2A (public site/CMS) is approved and in progress; Phase 2B stays
blocked until MH approves the Phase 2A audit.
until MH explicitly approves. No hosting purchase or production
deployment without MH's explicit approval.

## Known limitations

- Split-by-items supports two guests in the POS UI; the billing engine
  itself supports arbitrary item groups.
- Print views are verified as rendered HTML (80mm layout), not on
  physical thermal hardware.
- Screenshot evidence is captured at 1440×900 desktop and 390×844
  mobile; other viewports are overflow-asserted but not pictured.
- Kitchen display refreshes on interaction; Reverb realtime updates
  arrive with Phase 2B.
- QR guest ordering is Phase 2B; Phase 1 generates and verifies table
  QR tokens only.
- Redis queue survival is proven for connectivity outages with data
  retained; dataset-loss survival requires production AOF persistence
  (ADR-0011). Cache failover keeps sessions and cache available during
  outages (ADR-0009).
- Local scaffolding PHP is a static 8.5.8 build (bulk, includes intl);
  CI verifies the real 8.5/8.6 latest patches.
