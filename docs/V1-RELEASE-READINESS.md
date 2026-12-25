# Dinevara v1 Release-Readiness Checklist

Status: **v1 technical implementation accepted 2026-12-20**
(PR #38, commit `79e498d8`; all four corrective rounds
accepted). This checklist separates what is already proven
from what a public release still needs. Nothing here is
started without MH's explicit approval: no hosting purchase,
billing change, public deployment or paid service is
authorized by technical acceptance.

## A. Code and verification gates

- [x] Phase 0–2C implemented; consolidated audit
  `docs/PHASE-2C-AUDIT.md` §7 (incl. §7.15) accepted
- [x] Local verification green: PostgreSQL 260/1187,
  SQLite 252/1164 (8 skipped), Redis healthy, Reverb 11/11,
  Playwright Visual CI passed (56 screenshots), Pint +
  Larastan clean (`docs/evidence/phase-2c/`)
- [x] GitHub Actions CI green: repository made public
  2026-12-22 (public minutes not billing-blocked);
  league/commonmark corrected to 2.11.1
  (GHSA-3jp3-hwvj-8g9p); all nine PRs CI-green, #38 at
  260/1187 in CI matching local; main run #310
  (`51081964422`) green at `cecef2f`
- [x] Merged in dependency order on green CI:
  #31 `30afd3d` → #30 `3969a75` → #32 `f8942a5` → #33
  `6b5e805` → #34 `e03ea5d` → #35 `70d5f2e` → #36
  `be7baee` → #37 `0a770a0` → #38 `57a0d3e` (+ `cecef2f`)
- [x] Session-closure financial-coverage corrective merged
  and CI-green — PR #39 merged to main at `f1f25df`
  (CI runs #311/#312 green); defect found by independent
  review of `cecef2f`: served uninvoiced items could close
  normally; restored T1 QR payment journey accepted
- [x] V1 release-hardening PR merged and CI-green —
  PR #40 merged `358ab53` (CI #314/#315 green; peak-hours
  time-dependent test fixed in PR #41, main CI #319 green);
  covers voided
  even-split recovery by exact residual reissuance,
  refunded-invoice immutability (no void with payment/
  refund history), session-first lock order in
  `issueForOrder()`, FloorMergeTest stabilization, and a QR
  order_item_id → invoice-line integration assertion.
- [x] Tag the merged v1 release — `v1.0.0` published
  2026-12-23 on main `ec1496a`; professional README merged
  in PR #42 (`78fe2cb`), main CI #321 green
- [ ] QA corrective (2026-12-23) merged and CI-green —
  PR #43, HOLD merge/deployment per QA round 7;
  complimentary zero-price reissuance crash fixed on
  even-split/item-split/single-order paths, payRefund invoice
  locking with genuine PG race test; round 2: sibling-order
  complimentary line no longer copied into single-order
  reissue (order-priority scope, red/green), voided/cancelled
  zero lines out of scope; CI audit separated into required
  "Security audit" job (still failing on openspout advisory,
  no suppression then) so Pest finishes independently;
  2026-12-25 MH chose documented exception — audit.ignore
  lists only PKSA-fzw3-cjhk-3239, predis/power-joins updated
  in-constraint, audit exits 0 (docs/SECURITY.md). Round 3: cancelled
  orders rejected by issueForOrder; cancellation requires void/
  full refund first; POS blank discount reissues historical
  share exactly (explicit 0 overrides); new complimentary line
  preserved on reissue; loyalty cache lock order fixed with PG
  races (cache = ledger). P2 policy A implemented per MH
  delegation (exact-copy reissue + separate new-items invoice,
  ৳557.86 example; explicit discount on new items only;
  table-scoped POS outstanding list). Security decision:
  required branch-protection check + wait upstream, no
  exception (settings action still pending). Round 4:
  partial-collection refund visibility (balance/history),
  item-void financial guard + lock hierarchy, historical
  lineage (superseded_by_invoice_id) + split bypass block,
  loyalty attribution pinning, aggregate order payment status
  + review eligibility, cash close races, complimentary-only
  historic copy, snapshot metadata, zero-total void direction,
  discount reset, takeaway sibling context — all red-first
  with PG race evidence. Round 5: online aggregate
  collection/handover/tracking, partial-supersession block,
  kitchen + payment/branch lock hierarchy with PG races,
  net-spend loyalty, cache refresh on issuance/void, footer
  null + complimentary retention. Round 6: online collection
  single cash-first aggregate action (board-vs-POS and
  board-vs-refund PG races 3x, no deadlock/double collect),
  loyalty net-spend reconciliation at snapshotted award rate,
  mixed VAT-mode tracking rows, mixed-order partially-covered
  even-split fixture (PG 339/1682 local). Round 7 bounded:
  collectCashForOrder same-key concurrent retry returns the
  original amount (recheck after cash lock, PG race 3x),
  requestRefund recheck under invoice lock; loyalty earn
  award rate read once (points = snapshot under settings
  change, refund at original rate), legacy null-rate
  fallback documented with zero legacy rows locally
  (PG 342/1693 local). No
  Phase 3, deployment, tag or merge until independent review
  of the new head

## B. Infrastructure decisions (MH approval required)

- [ ] Hosting target chosen (VPS vs managed platform) and
  budget approved — no purchase made yet
- [ ] Domain + TLS (custom domain, certificate automation)
- [ ] Production PostgreSQL 17 + Redis + Reverb process
  management (queue workers, scheduler, Horizon)
- [ ] Backups: scheduled dumps + restore drill re-run on the
  production-shaped environment (`docs/RESTORE-DRILL.md`)
- [ ] Object storage for media (tenant-scoped paths)

## C. Production configuration

- [ ] `.env` production values: `APP_ENV=production`,
  `APP_DEBUG=false`, fresh `APP_KEY`, real mailer
- [ ] SMS provider chosen and configured for customer OTP
  (production currently fails closed by design)
- [ ] Payment gateways decided: recorded methods only, or
  bKash/Nagad/card integration (Phase 3 scope)
- [ ] Queue + Reverb + scheduler supervision and log rotation
- [ ] Error tracking / uptime monitoring chosen (free tier
  acceptable)

## D. Data and onboarding readiness

- [ ] Demo tenants separated from production data; seeders
  reviewed so no demo credentials ship
- [ ] Tenant onboarding path exercised end-to-end (create
  tenant → menu → QR sheet → first order → Z-report)
- [ ] Physical thermal-printer check (80mm receipts/KOT
  verified as HTML only so far)
- [ ] Bangladesh defaults confirmed in production config:
  BDT, Asia/Dhaka, 04:00 business-date cutoff, EN/BN

## E. Security and compliance

- [ ] `composer audit` clean on the release commit; PHP on
  latest security patch
- [ ] Secrets only in environment/secret store; no keys in
  the repository (GitGuardian historical flag dismissed by
  MH as false positive — still open)
- [ ] Rate limits and auth hardening re-verified on the
  production build (OTP, checkout, reservations)
- [ ] Privacy/terms pages for customer accounts (phone OTP,
  order history) before public sign-up opens

## F. Release process

- [ ] Public release approval given by MH (separate from
  technical acceptance)
- [ ] Release notes from `docs/CHANGELOG.md` published
- [ ] Portfolio demo updated to the merged v1 (README,
  screenshots, demo script — P2B-05)
- [ ] Rollback plan: previous tag + database backup restore
  rehearsed once

## G. Post-release (Phase 3+ candidates, not started)

- Phase 3 inventory and advanced operations — see
  `docs/PHASE-3-PLAN.md` (proposal only)
- Real payment gateways, production SMS scale-up, AI
  features (Phase 4), commercial SaaS hardening (Phase 5)
