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
- PR #6 (P1-08 audit): https://github.com/immoazzem/dinevara/pull/6 — merged `210fb9d`
- PR #7 (corrective pass 1): https://github.com/immoazzem/dinevara/pull/7 — merged `fd4109d`
- PR #8 (revised audit): https://github.com/immoazzem/dinevara/pull/8 — merged `0b34d42`
- Visual corrective pass: [PR #9](https://github.com/immoazzem/dinevara/pull/9) — merged `156c983`; [PR #10](https://github.com/immoazzem/dinevara/pull/10) (evidence fixes) — merged `9984f04`; [PR #11](https://github.com/immoazzem/dinevara/pull/11) (corrected audit) — merged `c84b665`
- Modifier display corrective: [PR #12](https://github.com/immoazzem/dinevara/pull/12) — merged `fb72761`; [PR #13](https://github.com/immoazzem/dinevara/pull/13) (audit) — merged `c0ca364`
- Billing corrective: [PR #14](https://github.com/immoazzem/dinevara/pull/14) — merged `a9c17a0`
CI evidence (main branch, all green):
- After PR #2: run #61 https://github.com/immoazzem/dinevara/actions/runs/49845315993
- After PR #3: run #81 https://github.com/immoazzem/dinevara/actions/runs/49858478604
- After PR #4: run #83 https://github.com/immoazzem/dinevara/actions/runs/49861721768
- After PR #5: run #87 https://github.com/immoazzem/dinevara/actions/runs/49871569584
- Latest successful CI run (billing corrective, main): run #127 https://github.com/immoazzem/dinevara/actions/runs/49978240812 (PHP 8.5, PHP 8.6, Redis resilience, backup drill, Playwright screenshots — all green; PHP 8.5 job reports 116 tests / 458 assertions)
Test totals at this submission: 116 tests (458 assertions) across the PHP 8.5/8.6 matrix, including the genuine concurrent PostgreSQL payment and issuance tests and the Filament menu-admin regression tests. (Run #120 reported 108 tests / 395 assertions before this corrective; earlier figures of 85 tests / 297 assertions described the original PR #2–#6 delivery and are superseded.)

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
| P1-07 POS interface | Completed | Custom Livewire POS: table grid with live status, bilingual menu grid with branch prices, touch quantity controls, fire-to-kitchen, request bill, invoice panel with discount/service/VAT breakdown, payment methods with tendered amount, printable receipt (80mm) and KOT. Apple-inspired design (generous whitespace, restrained blue accent, system typography). Tests: `PosTest` end-to-end (table → order → bill → pay → close), `RoleAccessTest` (4). Screenshots: captured by the CI Playwright job from the real seeded
application (see Screenshots section below). |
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

- Local full suite at original delivery: 85 tests passed (297 assertions) with real Redis (superseded by the totals above);
  CI is the evidence of record per PR.
- Suites: Menu, Floor sessions, Ordering (idempotency, snapshots,
  version guards, voids, merge-moves-orders), Kitchen roll-up, Billing
  money math, Concurrency (racing allocations, multi-invoice payment,
  void/reissue), POS end-to-end, role access (kitchen/cashier/waiter/
  accountant), tenancy isolation across all new modules, Redis outage
  suite, backup/restore drill.

## Known limitations (honest list)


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


## Corrective pass (2026-12-17, after conditional acceptance)

MH conditionally accepted Phase 1 after independent ChatGPT review and
ordered eight corrections. All eight are implemented in PR #7
([PR #7](https://github.com/immoazzem/dinevara/pull/7) — merged as [`fd4109d`](https://github.com/immoazzem/dinevara/commit/fd4109dc201a308fe9f406c6fa08ad682d3eff87)); evidence below.

1. **POS modifier picker.** The POS now opens a picker for products
   with modifier groups: required/optional groups, min/max selection
   limits enforced by `MenuService::priceLine`, priced extras shown on
   each option, and cart lines can be edited (change options, quantity,
   remove). Verified by `PosCorrectiveTest` (required-group rejection,
   priced extra in cart total, edit removes extra, order snapshots).
2. **Money handling.** The float conversion in `PosScreen::pay()` is
   removed. All monetary input (tendered, opening float, movements,
   counted cash, discount percent) is parsed by `Money::parseDecimal`
   directly from decimal strings into integer minor units; inputs with
   more than two decimals are rejected, never silently rounded.
   Regression tests: `MoneyParseTest` (parsing, rejection, round-trip),
   `NoFloatsTest` (source guard: no float casts anywhere in `app/`).
3. **Table session lifecycle (spec 8.2).** Payment no longer closes a
   table while fulfilment is incomplete: `TableSession::fulfilmentTerminal()`
   gates `close()`; pay-before-serving works and the POS reports
   "Kitchen is still working — table stays open". Close requires paid
   invoices and terminal fulfilment; manager/owner override is
   role-checked and records a reason in the session event. POS and
   billing tests updated accordingly.
4. **Payment reliability.** Each logical payment attempt carries a
   stable idempotency key across retries (regenerated only after a
   successful payment or a new invoice selection); a replay test proves
   no duplicate transaction. Genuine concurrency evidence:
   `ConcurrentPaymentTest` races two OS processes against PostgreSQL —
   same-key race yields exactly one payment (loser returns winner's),
   different-key race yields one success and one rejection with no
   over-allocation. The older sequential stale-balance test remains as
   a deterministic guard and is not claimed as simultaneous execution.
5. **Cash management UI.** The hardcoded ৳1,000 float is removed. The
   POS cash panel (`CashPanel`) provides cashier-entered opening float,
   cash in/out/drop/payout movements with reasons, close-out with
   counted cash and variance display, and the Z-report. Verified by
   `CashPanelTest` interface tests.
6. **POS completeness.** Dine-in and takeaway modes; issued invoices
   can be reopened from the Open invoices list after navigation/refresh
   and paid (table context restored from the invoice); paid receipts
   stay listed for reprinting; receipts show payment method, tendered
   amount and change; discount percent and split billing (evenly and
   by items) are usable in the POS. Verified by `PosCorrectiveTest`.
7. **Visual verification.** A CI Playwright job seeds a lived-in demo
   service (`ScreenshotSeeder`), serves the real application and
   captures: POS (desktop + mobile), modifier picker, invoices/cash
   panel, kitchen display (desktop + mobile), Filament menu admin,
   table sessions, receipt and KOT. No mockups. Screenshots are
   published to the `screenshots/phase-1` branch and linked below.
8. **Final verification.** Full PHP 8.5/8.6 matrix, financial,
   concurrency, tenancy and role suites green in CI (All checks green on PR #7 and on main after merge: PHP 8.5 and PHP 8.6 test suites (100 tests, 366 assertions, including the two genuine concurrent PostgreSQL payment tests), Redis failure resilience, backup/restore drill, and the Playwright screenshots job. Run history: [Actions](https://github.com/immoazzem/dinevara/actions).).
   Backend-only vs interface functionality is distinguished in the
   matrix below.

### Interface vs backend-only functionality

| Capability | Usable interface | Backend only |
|---|---|---|
| Menu + modifiers | POS picker, Filament menu admin | — |
| Tables/sessions | POS table grid, close/override, Filament sessions | QR token generation (Filament action); guest QR ordering is 2B |
| Orders/kitchen | POS ordering, kitchen display | — |
| Billing | POS invoice/discount/split/payment, receipt print | Refund request/approve/pay actions (no dedicated UI yet) |
| Cash | POS cash panel (open, movements, close, Z-report) | — |
| Tenancy/roles | Filament admin/platform panels | — |

## Visual corrective pass (2026-12-17, after ChatGPT screenshot review)

ChatGPT's independent review of the first corrective pass found real
defects behind green CI. This pass fixed them; backend corrections
from PR #7 are unchanged.

1. **Filament administration fixed.** The menu resources existed but
   were never discovered by the admin panel, and tenant-less URLs
   (`/admin/products`) bound the path segment as the tenant id,
   producing PostgreSQL 500 pages. Fixes: Menu resources are now
   discovered; tenants use slug route keys
   (`/admin/dhaka-darbar/products`), so unknown segments return 404,
   never a database 500; the Filament tenant-context bridge resolves
   tenants by slug; `BelongsToTenant` provides the `tenant()`
   relationship Filament tenancy requires. Regression tests:
   `FilamentMenuAdminTest` (products + table sessions render 200 with
   real rows; tenant-less URLs 404).
2. **Visual CI validation.** The Playwright job now fails when a page
   returns an HTTP error, a Laravel exception page appears, a
   Livewire error dialog appears, a required page component is
   missing, an unintended login screen is captured, a screenshot is
   byte-identical to another, or horizontal overflow is detected.
3. **Mobile responsiveness.** Root cause of the 604px-wide mobile
   screenshot: the staff layout capped content at `max-w-md` while
   the POS grid forced a 380px column. POS and kitchen display now
   use a wide layout; the order panel is sticky (bottom sheet on
   mobile, right rail on desktop); overflow is asserted at 360px,
   390px, 412px, 768px and 1440px in CI.
4. **POS design.** Desktop uses the full width: menu grid left,
   sticky order/billing/payment rail right; cash management sits
   behind a "Cash register" toggle instead of extending the ordering
   screen. The restrained Apple-inspired direction is preserved.
5. **Distinct screenshot evidence.** Every capture shows a different
   state (populated cart, modifier picker, payment panel with issued
   invoice, split billing, cash management, Z-report, working
   Filament screens, KDS, receipt, KOT); the job rejects duplicate
   images by hash.
6. **Diagnostic protection.** The previous debug-exception
   screenshots are replaced; the job rejects exception pages, so
   request/session details cannot be published as evidence again.
7. **Visual inspection.** Every published screenshot was opened and
   inspected before this submission (see Screenshots section).

Remaining limitations (unchanged from the corrective pass):
- Split-by-items supports two guests in the POS UI (the billing
  engine itself supports arbitrary item groups).
- Screenshot evidence is captured at 1440×900 desktop and 390×844
  mobile; other viewports are overflow-asserted but not pictured.
- Print views are verified as rendered HTML (80mm layout), not on
  physical thermal hardware.

## Modifier display corrective (2026-12-17, final pre-approval issue)

MH's review found that a paid modifier (Extra egg, ৳30, on Mutton
Kacchi Biryani) was charged on the invoice but invisible to the
kitchen — a customer could pay for an extra the kitchen never
prepares. Fixes:

1. **KDS and printed KOT** now show each selected modifier under
   its item (Bengali snapshot name, highlighted), alongside the
   preparation note.
2. **Invoices and receipts** show modifier details: invoice lines
   carry a `modifiers_snapshot` (name EN/BN + price delta) written
   at issuance; the POS invoice panel and the printed receipt list
   each modifier with its price.
3. **Snapshot preservation:** order modifiers now snapshot the
   Bengali name too (`name_snapshot_bn`); invoice modifier
   snapshots are frozen at issuance, so later menu renames or price
   changes never rewrite kitchen tickets, invoices or receipts.
   Migration `2026_12_17_000012` is additive only.
4. **Regression tests** (`ModifierDisplayTest`, 4 tests): KDS shows
   modifiers + note; KOT shows modifiers + note; invoice line
   snapshot + receipt show modifier and price; snapshots survive a
   menu rename and price change.
5. **Screenshots regenerated and visually verified:** the seeded
   paid receipt now carries Extra egg; the Playwright job asserts
   the modifier text on the KDS, KOT and receipt captures.

## Billing corrective (2026-12-17, financial correctness)

ChatGPT's review accepted the modifier correction but found that
split invoices did not reconcile: `splitEvenly()` copied the full
subtotal, discount, service charge and VAT onto every share
invoice, and `splitByItems()` applied a fixed discount once per
group. Fixes:

1. **Even splits allocate every component.** Each line total is
   allocated across the parts (largest-remainder, integer paisa);
   each part's subtotal is the sum of its line shares. Discount,
   service charge and VAT are then allocated proportionally
   (discount by subtotal share, service by discounted share, VAT
   by taxable share; inclusive VAT by share total). Every invoice
   reconciles independently — subtotal − discount + service +
   VAT = total (VAT inside the total in inclusive mode) — line
   discounts and line VATs sum to the invoice components, and all
   shares sum exactly to the original bill.
2. **Item splits apply the discount once.** The discount (fixed
   or percentage) is computed on the whole bill and allocated
   across groups by group subtotal; service and VAT follow the
   same allocation. Duplicate, missing and empty groups are
   rejected before anything is written.
3. **Z-reports reconcile after splitting.** The Z-report sums
   invoice components; with shares carrying their own components,
   split bills now count the original subtotal, discounts, service
   charges and VAT exactly once (regression-tested).
4. **Concurrent issuance is safe.** Issuance now locks the
   session/order and item rows inside the transaction and rechecks
   already-invoiced status under the lock, so two simultaneous
   requests cannot bill the same items twice. Verified by a
   genuine two-process PostgreSQL race test
   (`ConcurrentIssuanceTest`): one issuance succeeds, the other is
   rejected, exactly one invoice exists.
5. **Regression tests** (`SplitBillingTest`, 7 tests): even-split
   component allocation, inclusive VAT, deterministic odd-paisa
   rounding, fixed-discount-once item splits, group validation,
   Z-report reconciliation, split receipts showing only their
   share.
6. **Evidence:** screenshots now execute a real split-by-items
   flow — split assignment, payment of a split invoice, the split
   receipt, and the Z-report after both split invoices are paid.

### Addendum — even-split one-paisa balancing (2026-12-17)

MH's final review found that allocating each line independently
accumulated remainder paisa across lines (280.00 + 350.00 split
three ways produced 210.01 / 210.00 / 209.99). `splitEvenly()` now
allocates lines against remaining per-part subtotal targets and
balances final payable shares so they differ by at most one paisa,
while component totals, per-invoice reconciliation and historical
snapshots are preserved. Regression tests cover the reported
example plus exclusive/inclusive VAT with discount and service
charge.

## Screenshots

Captured by the CI Playwright job from the seeded application
(branch `screenshots/phase-1`, folder `docs/screenshots/`). Every
image below was visually inspected before submission; the job
rejects error pages, login screens, duplicate images and horizontal
overflow, so these show working interfaces only:

- POS desktop, populated cart: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/pos-desktop.png
- Modifier picker: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/pos-modifier-picker.png
- Payment screen with issued invoice: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/pos-payment.png
- Split invoice receipt: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/split-receipt.png
- Split billing: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/pos-split-billing.png
- Cash register management: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/cash-management.png
- Cash reconciliation / Z-report: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/cash-zreport.png
- POS mobile, populated cart: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/pos-mobile.png
- Kitchen display (desktop): https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/kitchen-display-desktop.png
- Kitchen display (mobile): https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/kitchen-display-mobile.png
- Filament product management: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/filament-menu-admin.png
- Filament table sessions: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/filament-table-sessions.png
- Paid receipt: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/receipt.png
- KOT: https://github.com/immoazzem/dinevara/blob/screenshots/phase-1/docs/screenshots/kot.png

## Phase 2A readiness

Menu, sessions, orders, kitchen, billing, cash and POS are in place with
tenant isolation and role gates proven by tests. Phase 2A (public site,
CMS, live menu) can build directly on `MenuService::menuForBranch` and
the settings service. Nothing in Phase 1 blocks 2A; Reverb KDS updates
are scoped into 2B.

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
