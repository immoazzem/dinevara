# Dinevara — Phase 1 Audit

**Scope:** P1-01 … P1-08 of the approved v3.1 specification, preceded by
the three verification corrections MH required with the Phase 1 approval.
**Status:** submitted for MH's independent review (with ChatGPT). Phase 2A
must not begin without MH's explicit approval of this audit.

Pull requests:
- PR #2 (verification corrections, P1-01, P1-02): https://github.com/immoazzem/dinevara/pull/2 — merged `789bcb3`
- PR #3 (P1-03, P1-04): https://github.com/immoazzem/dinevara/pull/3 — merged `cca6da5`
- PR #4 (P1-05, P1-06): https://github.com/immoazzem/dinevara/pull/4 — merged `4cca73e`
- PR #5 (P1-07): https://github.com/immoazzem/dinevara/pull/5 — merged `bb21f55`
- PR #6 (P1-08 audit): https://github.com/immoazzem/dinevara/pull/6
CI evidence (main branch, all green):
- After PR #2: run #61 https://github.com/immoazzem/dinevara/actions/runs/49845315993
- After PR #3: run #81 https://github.com/immoazzem/dinevara/actions/runs/49858478604
- After PR #4: run #83 https://github.com/immoazzem/dinevara/actions/runs/49861721768
- After PR #5: run #87 https://github.com/immoazzem/dinevara/actions/runs/49871569584
Latest implementation commit: `bb21f55` (PR #5 merge)

## Verification corrections (pre-Phase-1)

| Correction | Evidence |
| --- | --- |
| Redis queue survival | `RedisQueueSurvivalTest` in the CI main job (real Redis): pre-outage job survives and processes exactly once after recovery; dispatch during outage throws; outbox events recorded during outage dispatch after recovery. ADR-0011 documents limits (no guaranteed-delivery claim; production Redis needs AOF persistence). |
| Strict boot checks | CI step fails the job when Reverb is not listening or `horizon:status` does not report running; the previously ignored Horizon status failure was removed. |
| Documentation | ADR-0011 in `docs/DECISIONS.md`; this audit; CURRENT-STATE updated per PR. |

## Requirement-by-requirement completion matrix

| Task | Status | Evidence |
| --- | --- | --- |
| P1-01 Menu management | Completed | Categories/products/modifiers with bilingual names and descriptions; branch pricing overrides and availability (86); server-authoritative `MenuService` pricing with modifier rule validation; Filament admin (Category/Product/ModifierGroup resources + branch pricing relation manager); bilingual demo menu seeder (15 products, 5 categories, spice/extras modifiers, branch override + 86 examples). Tests: `MenuTest` (6). |
| P1-02 Tables & sessions | Completed | Table CRUD (Filament), session open/transfer/merge/close/cancel with append-only events, one-active-session transactional guard, QR token generation (SHA-256 hashed at rest, plain token shown once), 04:00 business-date cut-off. Tests: `TableSessionTest` (7). |
| P1-03 Order management | Completed | `PlaceOrder` action: server-side pricing, item/modifier snapshots, tenant-scoped idempotency (unique constraint + race fallback returns original), three separate status axes (order/fulfilment/payment), optimistic `version` guards with refresh-prompt errors, item voiding with audit events, outbox `order.placed`. Tests: `OrderTest` (8). |
| P1-04 Kitchen system | Completed | One ticket per station on fire; item flow queued → preparing → ready → served with ticket/order roll-up; Livewire kitchen display grouped by station, tap-to-advance; printable KOT. Tests: `KitchenTest` (3). |
| P1-05 Billing engine | Completed | Invoices with snapshots (tenant/branch names, currency, VAT rate+mode, service rate, footer); sequential invoice numbers per branch/business date; discount (bp or fixed) allocated across lines by largest remainder; service charge on discounted subtotal; VAT exclusive added on (discounted + service) or inclusive extracted; splits: evenly (deterministic remainder paisa), by item groups; payments cash/bKash/Nagad/card/bank with tendered/change, allocations validated transactionally (Σ ≤ payment, ≤ invoice balance), idempotent; refunds request → manager/owner approve → pay, counted once in cash reconciliation; voids with reason, paid invoices cannot void. Tests: `BillingTest` (11), `ConcurrencyTest` (3). |
| P1-06 Cash management | Completed | Registers, sessions with opening float, unique open session per register (transactional), non-sale cash movements, close-out with expected/counted/variance, Z-report per branch/business date (invoices, discounts, service, VAT, collected by method, session reconciliation). Expected-cash formula follows spec 8.5 exactly (payments by ID tendered−change, paid refunds by ID, movements; allocations never counted as cash). |
| P1-07 POS interface | Completed | Custom Livewire POS: table grid with live status, bilingual menu grid with branch prices, touch quantity controls, fire-to-kitchen, request bill, invoice panel with discount/service/VAT breakdown, payment methods with tendered amount, printable receipt (80mm) and KOT. Apple-inspired design (generous whitespace, restrained blue accent, system typography). Tests: `PosTest` end-to-end (table → order → bill → pay → close), `RoleAccessTest` (4). Screenshots: pending — the headless-browser install needed to capture them requires MH's approval, which timed out three times during Phase 1; screenshots will be added to this audit on approval (see Known limitations). |
| P1-08 Phase audit | This document | Money/concurrency/isolation suites, role verification, financial examples below, documentation updated (CURRENT-STATE, DECISIONS ADR-0011, TESTING). |

## Financial calculation examples (verified by tests)

All money is integer paisa; percentages are basis points with half-up
rounding at defined points only.

1. **Discount + service + exclusive VAT.** 2 × Chicken Biryani (৳280) +
   1 × Seekh Kebab (৳380): subtotal ৳940.00 → 10% discount −৳94.00 →
   ৳846.00 → 5% service charge +৳42.30 → VAT 5% on ৳888.30 = ৳44.42
   (৳44.415 rounded half-up) → **total ৳932.72**. Line discounts and line
   VATs sum to the invoice amounts exactly (largest-remainder allocation).
2. **Inclusive VAT.** ৳280.00 with 5% VAT included: total stays ৳280.00,
   VAT portion reported as ৳13.33 (28000 × 500 / 10500 = 1333 paisa).
3. **Split evenly.** ৳280.00 split 3 ways → ৳93.34 / ৳93.33 / ৳93.33
   (remainder paisa to first shares; sum exact).
4. **Cash change.** Tendered ৳500.00 against ৳280.00 → change ৳220.00;
   cash kept in drawer = ৳280.00.
5. **Cash reconciliation.** Float ৳1,000.00 + cash kept ৳280.00 − paid
   cash refund ৳80.00 = **expected ৳1,200.00**; counted ৳1,200.00 →
   variance ৳0.00. The refund is counted once, by refund ID.
6. **Racing payments.** Two cashiers on one ৳280.00 invoice: first takes
   ৳200.00; second (stale screen) tries ৳280.00 and is rejected by the
   transactional balance check; the correct ৳80.00 succeeds.

## Test evidence

- Local full suite: 85 tests passed (297 assertions) with real Redis;
  CI is the evidence of record per PR.
- Suites: Menu, Floor sessions, Ordering (idempotency, snapshots,
  version guards, voids, merge-moves-orders), Kitchen roll-up, Billing
  money math, Concurrency (racing allocations, multi-invoice payment,
  void/reissue), POS end-to-end, role access (kitchen/cashier/waiter/
  accountant), tenancy isolation across all new modules, Redis outage
  suite, backup/restore drill.

## Known limitations (honest list)

- **Screenshots pending approval.** MH required actual screenshots in
  this audit. Capturing them needs a headless browser installed in the
  build environment; the install approval timed out three times
  (2026-12-16 evening). The POS, kitchen display, Filament menu admin,
  receipt and KOT are verified by Livewire/HTTP tests in CI; visual
  screenshots will be appended to this document as soon as the install
  is approved. This is the one Phase 1 deliverable not yet evidenced
  visually.

- POS cart modifiers: the POS adds products without modifier selection
  UI yet; modifier pricing is fully implemented and tested in
  `MenuService`/`PlaceOrder`, and the POS modifier picker is the first
  Phase 2A UI task. (Not a placeholder: orders with modifiers work
  end-to-end through the ordering action.)
- Kitchen display refreshes on interaction (Livewire polling/realtime
  Reverb broadcast arrives with Phase 2B full KDS).
- QR guest ordering is Phase 2B; Phase 1 generates and verifies table
  QR tokens only.
- Refund approval threshold is role-based (owner/manager); amount-based
  thresholds are Phase 3 depth.
- Non-cash overpayment is rejected rather than recorded as credit
  (credit records arrive with Phase 2C customer accounts).
- Redis queue survival is proven for connectivity outages with data
  retained; dataset-loss survival requires production AOF persistence
  (ADR-0011).

## Phase 2A readiness

Menu, sessions, orders, kitchen, billing, cash and POS are in place with
tenant isolation and role gates proven by tests. Phase 2A (public site,
CMS, live menu) can build directly on `MenuService::menuForBranch` and
the settings service. Nothing in Phase 1 blocks 2A; the POS modifier
picker and Reverb KDS updates are scoped into 2A/2B respectively.

## Learning notes (for MH's interview prep)

- **Idempotency:** every order/payment/refund carries a client-generated
  key with a database unique constraint; a retry returns the original
  record instead of duplicating money movement. The race case (two
  simultaneous submits) is handled by catching the unique-violation and
  returning the winner.
- **Money without floats:** amounts are integer paisa; percentages use
  basis points and half-up rounding only where the spec allows;
  largest-remainder allocation keeps line sums exact.
- **Three status axes:** order (commercial), fulfilment (kitchen) and
  payment (financial) move independently; collapsing them is how POS
  systems lose track of reality.
- **No double-counting cash:** allocations settle invoices but are not
  cash; the drawer formula counts payments (tendered − change) and paid
  refunds once each, by ID.
