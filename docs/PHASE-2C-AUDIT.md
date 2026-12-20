# Phase 2C Audit — Customer Experience + Management (v1)

Date: 2026-12-20
Status: implemented and locally verified; submitted for independent
review. Phase 2B was officially accepted on 2026-12-20; Phase 2C
was approved the same day and built on the corrected Phase 2B code.

## 1. Scope delivered

### P2C-01 Customer accounts (PR #32)
- Tenant-scoped `customers` (unique phone per tenant), saved
  `customer_addresses` with a single default, `customer_otps`
  (hashed codes, 5-minute expiry, 5 attempts, single use).
- Phone-first authentication: BD phone normalization
  (01…/8801…/+8801… → +8801[3-9]…), OTP login/registration,
  optional password login, rate-limited code requests, session
  regeneration. `customer` auth guard separate from staff.
- Account area: order history scoped to the signed-in customer,
  reorder into the online cart, address CRUD, profile/password.
- QR orders link the signed-in same-tenant customer;
  `PlaceOrder` rejects a cross-tenant customer.

### P2C-02 Online pickup/delivery ordering
- Per-branch delivery zones (fee, minimum order, active flag)
  managed in Filament. Delivery validates zone ownership,
  address presence and the zone minimum against the priced
  subtotal inside the order transaction, before any write.
- Delivery fee snapshots onto the order and invoice; it is a
  pass-through added after VAT/service charge (documented in
  `BillingActions::computeTotals`).
- Guest checkout (name + valid BD phone) or signed-in checkout
  with saved addresses; client-bound submission UUID
  (same lost-response-safe pattern as QR ordering); invoice
  issued at placement, cash collected at pickup/delivery.
- Token tracking page: unguessable per-order token, status
  timeline, invoice totals/balance, 10s polling.
- Staff online-orders board: collect cash through the normal
  billing path, mark delivered/picked up.

### P2C-03 Reservations, waitlist, table-session integration
- Smallest-fit table assignment (fewest seats that fit the
  party) with a 90-minute occupancy window; overlapping
  confirmed reservations block assignment; past times and
  party sizes outside 1–50 are rejected.
- Public booking with customer prefill/link; when no table
  fits, the flow switches to the waitlist instead of failing.
- Manage-by-token page (view/cancel) without an account.
- Staff board: seat (opens a real table session linked via
  `table_sessions.reservation_id`), no-show, cancel; waitlist
  notify → seat at a free table; walk-in add.

### P2C-04 Loyalty points + verified reviews
- Earn: 1 point per ৳100 of invoice total, credited once when
  an invoice first reaches zero balance (idempotent per
  invoice, row-locked). Redeem: 100 points = ৳50, whole blocks
  only, validated against the locked balance at billing;
  available at online checkout and POS. Voiding an invoice
  refunds its redeemed points exactly once. Rates are tenant
  settings with spec defaults.
- Loyalty discount combines with percentage/fixed discounts
  (see §3, bug 1).
- Reviews: only the customer who owns a completed order can
  review it, once per order, rating 1–5. Filament moderation
  toggles visibility; the public home page shows visible
  reviews with the average rating.

### P2C-05 Management reports
- Dashboard (today: gross, collected, outstanding, average
  ticket, invoice/order/online counts, payments by method),
  financial report by business date (subtotal, discount,
  service, VAT, delivery, loyalty discount, total, paid,
  balance), item and category sales, peak-hour analytics,
  payments report. CSV export for financial, items, peak
  hours and payments.
- All queries are branch-scoped; voided invoices are excluded;
  date ranges use an exclusive upper bound so date/datetime
  storage differences cannot drop the last day.
- Restricted to `reports.view` roles (owner/manager/
  accountant), enforced in the component and verified at the
  HTTP layer for a cashier.

### P2C-06 v1 audit + release preparation
- This audit, evidence under `docs/evidence/phase-2c/`,
  CHANGELOG/CURRENT-STATE updates, E2E extended with the 2C
  flows.

## 2. Verification (local — CI still billing-blocked)

GitHub Actions remains unavailable (included minutes exhausted;
reset 2027-01-01). All numbers below are local and are kept
distinct from CI verification, which is still pending for every
open PR. No billing settings were changed and no expenses
incurred.

| Check | Result |
| --- | --- |
| PostgreSQL 16 full suite | **213 passed / 942 assertions, 0 failed** |
| SQLite full suite | **207 passed / 922 assertions, 6 skipped** (PostgreSQL-only concurrency tests) |
| New 2C tests | CustomerAccount 8/35 · OnlineOrdering 7/23 · Reservation 8/28 · LoyaltyReview 6/22 · Reports 4/26 |
| Real Reverb server | **11/11** (auth, delivery, foreign-tenant refusal, disconnect, polling fallback, reconnection, state recovery) |
| Playwright E2E | **Visual CI validation passed** — 53 screenshots, all inspected; mobile perf within budget (home load 279ms / 164KB, menu 272ms / 157KB) |
| Pint / Larastan (level 5) | clean |

E2E end-outcome evidence (inspected screenshots, not clicks):
online delivery order totals reconcile (subtotal ৳560 +
service ৳28 + delivery ৳60 = ৳648, VAT-inclusive); tracking
timeline shows the placed state with the delivery address;
reservation manage card shows confirmed table T1 for
21 Dec 2026 19:00; reports dashboard reconciles
(gross ৳2,748 = collected ৳2,100 + outstanding ৳648, the
outstanding being exactly the E2E online order).

Evidence: `docs/evidence/phase-2c/` (sanitized logs:
pest-postgres, pest-sqlite, realtime, e2e; 53 screenshots).

## 3. Bugs found by verification and fixed

1. **Percentage discount shadowed by loyalty discount.**
   `issueInvoice` passed `($discountMinor ?? 0) + loyalty` into
   `computeTotals`, whose `??` fallback then ignored
   `discountBp`. Caught by the Phase 1 billing totals test.
   Fix: resolve the percentage discount before combining.
2. **SQLite table rebuild dropped a partial-index predicate.**
   Adding `table_sessions.reservation_id` (foreign key) makes
   SQLite rebuild the table; the one-active-session partial
   unique index lost its `WHERE status IN (...)` predicate and
   became a plain unique index, so a table could never be
   reopened after closing. Caught by the Phase 2B QR session
   tests. Fix: the migration recreates the index with its
   predicate on every driver. (PostgreSQL was unaffected;
   SQLite runs in CI, so this mattered.)
3. **Test-only column typo tolerated by SQLite.**
   `orderBy('base_price_minor')` (column is `price_minor`):
   SQLite treats an unknown double-quoted identifier as a
   string literal, PostgreSQL correctly errors. Fixed in the
   test; both suites green after.

## 4. Invariants re-checked

- Tenant isolation: customer identity is per-tenant (same
  phone at two restaurants = two accounts); every customer
  query is scoped to the signed-in customer of the current
  tenant; cross-tenant customer attachment is rejected in
  `PlaceOrder`; reports are branch-scoped.
- Financial integrity: delivery minimum enforced before
  writes; loyalty redemption validates the locked balance and
  rolls back the invoice on failure; void refunds points
  once; earn is once-per-invoice; report totals reconcile
  with invoice records and exclude voided invoices.
- Authorization: reports role-gated (HTTP-verified);
  tracking requires the per-order token; reservation
  management requires its token; staff boards keep the
  Phase 2B per-action checks.
- Idempotency: online checkout uses the client-bound
  submission UUID pattern accepted in Phase 2B round 3.

## 5. Release state

- Stacked PRs on the corrected Phase 2B code:
  #32 (P2C-01) → P2C-02 → P2C-03 → P2C-04 → P2C-05 → this
  audit PR. All stay open until required CI checks pass.
  Merge order when CI is available: **#31 → #30 → #32 →
  2C stack**, retargeting bases to `main` as each lands.
- Not done (explicitly out of scope until MH approves):
  Phase 3, hosting purchase, public deployment, online
  payment gateways (SSLCommerz/bKash remain spec'd for a
  later phase; 2C collects cash at pickup/delivery).
- Known limits: OTP delivery uses the log sender locally
  (SMS provider integration is a deployment-time binding of
  the `OtpSender` contract); delivery zones are
  branch-configured lists, not map polygons.

## 6. Learning notes

- A partial index is only as durable as the weakest migration
  path: schema changes that rebuild a table (SQLite foreign
  keys) can silently change index semantics. Recreate
  predicate indexes after such alterations and let the
  behavioral tests prove it.
- `??` fallbacks and "0 + x" combinations are a quiet way to
  shadow a whole discount path; resolve each discount source
  explicitly before combining.
- Running the same suite on two engines pays for itself:
  SQLite's identifier leniency hid a typo that PostgreSQL
  caught immediately.

## 7. Corrective pass (2026-12-20, after conditional acceptance)

ChatGPT independently reviewed PRs #32–#37, the implementation,
verification logs and screenshots. Phase 2C was conditionally
accepted pending one comprehensive corrective pass of ten
items. This section is the revised audit for that pass; it
supersedes the verification numbers in §2 where they differ.
All previously accepted features are maintained; no unrelated
architecture changes were made.

### 7.1 Atomic online checkout (item 1) — locally verified

Order creation, kitchen tickets, invoice issuance and loyalty
redemption now run inside one transaction
(`OnlineCheckout`): any failure rolls back all four, so an
orphaned order without its invoice (or points spent without an
order) is impossible. Duplicate submissions return the original
order and its single invoice. Checkout is rate-limited per
phone+IP, order notes are persisted, and line quantities are
capped (1–100 per line, ≤50 lines). Regression tests prove
rollback on loyalty failure and single-invoice duplicates
(`Phase2cCorrectiveTest`).

### 7.2 Loyalty financial integrity (item 2) — locally verified

Redemption spends only whole point-blocks the bill can absorb
after other discounts (`LoyaltyService::planRedemption`):
unabsorbed points stay in the customer's balance instead of
vanishing into a capped discount. The redeeming customer is
pinned on the invoice (`invoices.loyalty_customer_id`); on a
shared table with several customers, redemption requires an
explicitly selected customer and earns credit only that
customer. Refunds reverse loyalty proportionally to the
cumulative paid refund (earn clawed back, redeemed points
restored), idempotently; voids return redeemed points once
(partial unique indexes enforce one earn / one redeem / one
void-refund per invoice). A refund never reopens an invoice
balance for a second collection — balance stays 0 while
`paid_minor_cache` tracks net collected. Zero-total invoices
are issued settled (`paid`) and earn 0 points. POS gained
customer attachment (phone) so counter orders can redeem;
splits with loyalty points are refused explicitly rather than
silently dropping the points. Earn base remains the invoice
total actually paid (post-discount, including service/VAT/
delivery) — documented policy, unchanged.

### 7.3 Reservation concurrency (item 3) — locally verified

Table assignment locks candidate table rows and overlapping
confirmed reservations inside one transaction, so two
simultaneous bookings cannot receive the same table for
overlapping slots; tables with an active session are excluded
for bookings starting within 90 minutes. Seat, cancel,
no-show, notify, waitlist-seat and expire re-check status
under row lock. A genuine PostgreSQL forked concurrency test
proves exactly one of two racers confirms for the last table.
Public booking is rate-limited per phone+IP.

### 7.4 Authentication (item 4) — locally verified

OTP verification is atomic: the code row is locked, the
attempt counter increments under the lock, and consumption is
a conditional update — a forked PostgreSQL test proves two
concurrent verifications of one code succeed exactly once.
Issuing a replacement code consumes all previous unconsumed
codes. Password login (5/min) and OTP verification (10/min)
are rate-limited per tenant+phone+IP; password checks run a
constant-time bcrypt comparison against a dummy hash so
timing does not reveal registered numbers; new-customer names
are validated before the code is consumed; inactive accounts
are refused. In production the OTP sender fails closed
(`UnconfiguredOtpSender` throws; the log sender also throws
in production) until a real SMS provider is bound.

### 7.5 Authorization (item 5) — locally verified

Online cash collection now requires `billing.charge`.
Delivery-zone management and review moderation gained explicit
abilities (`delivery.zones.manage`, `reviews.moderate`;
owner/manager) with policies enforcing tenant match and
branch assignment; review create/delete are always refused
for staff. Filament resources branch-scope their queries for
branch-assigned memberships. The Gate now resolves the
membership for the user being authorized instead of lending
the context membership to another user. Tests cover
unauthorized roles, cross-branch and cross-tenant attempts.

### 7.6 Order lifecycle and reviews (item 6) — locally verified

An online order can complete only when every non-voided item
is served and its invoice balance is 0; completing twice is a
no-op with a clear notice, and cancelled orders cannot
complete. Verified reviews require a completed order with a
settled (balance-0) invoice belonging to that customer —
completed-but-unpaid is refused.

### 7.7 Reporting accuracy (item 7) — locally verified

Item and category revenue now derive from invoice lines of
non-voided invoices: line net minus its largest-remainder
share of the invoice's paid refunds (food share proportional
to food net over invoice total). Split invoices contribute
their own lines once; voided invoices and cancelled orders
contribute nothing. The financial report adds refunded and
net totals; the dashboard adds Refunded/Net cards. Peak
hours use branch-local time (branch timezone, default
Asia/Dhaka) and separate placed-order counts from sales
revenue (by invoice issue hour, net of refunds). A
reconciliation test recomputes expected item revenue
independently from invoice records and matches it exactly.
CSV exports sanitize spreadsheet formula injection; the
reports route carries `can:reports.view` middleware and the
date range is validated and bounded to 366 days.

### 7.8 Customer-facing financial transparency (item 8) — locally verified

The tracking page now lists every component — subtotal,
discount, loyalty discount with points, service charge, VAT
(labelled included/exclusive), delivery fee, total, paid and
balance — and the rows reconcile exactly:
subtotal − discounts + service + VAT (exclusive only) +
delivery = total. The E2E suite asserts this arithmetic in
paisa from the rendered page (`data-kind`/`data-amount`
rows), and a feature test asserts the same reconciliation
server-side.

### 7.9 Dashboard and responsive UI (item 9) — locally verified

Root cause of the screenshot defects: the reports page (and
both staff boards) used the narrow login-card layout, which
also lacked the `--accent` variable, leaving the active tab
white-on-transparent. All three screens now use the wide
staff layout with defined theme variables and full
navigation. Stat cards are full-width grid cells with
`min-w-0` + wrapping tabular numbers; tabs expose
`role=tab`/`aria-selected`; peak-hour bars are
percentage-width in a flex track; monetary columns are
tabular. Bengali typography uses the Noto Sans Bengali /
Hind Siliguri stack with `:lang(bn)` line-height. Locale and
board buttons meet 44px touch targets. The E2E suite adds
visual-regression assertions on desktop and mobile: no
clipped or overlapping stat values (including with injected
৳1,234,567.89 values), active-tab background visibly distinct
from inactive, no horizontal overflow, all buttons ≥44px.

### 7.10 Final verification (item 10)

| Check | Result |
| --- | --- |
| PostgreSQL 16 full suite | **260 passed / 1187 assertions, 0 failed** (round-1 run: 232/1027; round-2 run: 247/1092; round-3 run: 252/1119) |
| SQLite full suite | **252 passed / 1164 assertions, 8 skipped** (PostgreSQL-only concurrency tests; round-1 run: 224/1004; round-2 run: 239/1069; round-3 run: 244/1096) |
| Corrective regression tests | `Phase2cCorrectiveTest` (19 tests incl. 2 forked PG concurrency cases) + `Phase2cFinalPassTest` (15 round-2 tests) + `PosAuthorizationTest` (5 round-3 tests) + `CashAuthorizationTest` (5 round-4 tests) + `TakeawayInvoiceReopenTest` (3 round-4 tests) |
| Redis | PING/INFO healthy; queue-survival and failover-recovery tests pass (`redis.log`) |
| Real Reverb server | **11/11** |
| Playwright E2E | **Visual CI validation passed** — 56 screenshots, all inspected; mobile perf within budget (home load 282ms / 164KB, menu 259ms / 160KB) |
| Pint / Larastan (level 5) | clean |

A consolidated v1 acceptance matrix covering Phase 0 through
Phase 2C, distinguishing CI-verified, locally verified and
unverified functionality, is in
`docs/V1-ACCEPTANCE-MATRIX.md`. Updated sanitized logs and
screenshots are under `docs/evidence/phase-2c/`.

### 7.11 Evidence summary

- `docs/evidence/phase-2c/pest-postgres.log` — 260 passed /
  1187 assertions (includes the forked reservation and OTP
  concurrency tests, which pass only on PostgreSQL, the 15
  round-2 regressions, the 5 round-3 POS authorization
  regressions and the 8 round-4 cash/takeaway regressions).
- `docs/evidence/phase-2c/pest-sqlite.log` — 252 passed /
  1164 assertions, 8 skipped (the PostgreSQL-only cases).
- `docs/evidence/phase-2c/redis.log` — Redis PING/INFO plus
  the queue-survival and failover-recovery test results and
  the E2E queue-worker summary.
- `docs/evidence/phase-2c/realtime.log` — 11/11 real-Reverb
  checks.
- `docs/evidence/phase-2c/e2e.log` — Playwright Visual CI
  passed, including the new assertions: tracking breakdown
  reconciles at 64,800 paisa (৳560 + ৳28 service + ৳60
  delivery, VAT ৳28 included); stats layout clean on desktop
  and mobile with real and ৳1,234,567.89 values; active tab
  background `rgb(20, 83, 45)` at 44px; touch targets ≥44px;
  no horizontal overflow at 390px.
- `docs/evidence/phase-2c/screenshots/` — 56 screenshots.
  Inspected end outcomes: tracking page shows subtotal ৳560,
  service charge ৳28, VAT (included) ৳28, delivery ৳60, total
  ৳648; reports dashboard reconciles (gross ৳3,220.50 =
  collected ৳2,572.50 + outstanding ৳648, the outstanding
  being exactly the E2E online order) with Refunded/Net
  cards; financial table reconciles from invoice components.
- Two test-expectation corrections were made for the new
  semantics, both documented in the tests: a refund no longer
  reopens an invoice balance (BillingTest), and the delivery
  total formula is VAT-mode-aware (OnlineOrderingTest). The
  demo seeder now configures a 5% service charge and inclusive
  VAT so evidence shows every financial component.

### 7.12 Release state (revised)

- PR #32's three stale files (OtpService, Customer model,
  CustomerAccountTest) are refreshed to the verified versions
  so the PR is Larastan-clean on its own.
- The corrective pass ships as one stacked PR on
  `phase-2c-audit`. All PRs (#30, #31, #32–#37, corrective)
  stay unmerged until required CI checks pass. Merge order:
  **#31 → #30 → #32 → … → #37 → corrective**.
- GitHub billing, hosting and deployment are untouched;
  Phase 3 remains blocked pending MH's explicit approval.
- Requested decision: independent review of this revised
  Phase 2C audit for final acceptance.

### 7.13 Round-2 focused pass (independent review, 2026-12-20)

The independent review accepted the majority of §7.1–§7.12 and
the paid-total loyalty earning policy (including VAT, service
and delivery) as a documented configurable business decision;
explicit refusal of loyalty redemption on split bills is
accepted for v1. Four remaining issues were corrected in one
focused pass on the same corrective branch (PR #38), with
regressions in `tests/Feature/Phase2cFinalPassTest.php`
(15 tests):

1. **Split-bill quantities.** Even-split invoice lines repeat
   the order item with its full quantity on every share (for
   receipt display) while money is allocated. Item and
   category reporting now count each order item's physical
   quantity exactly once (first non-voided line wins) while
   revenue sums the allocated shares, net of discounts and
   refund food-shares. Two biryanis split three ways report
   as 2 sold. Tests cover even splits, item splits,
   discounted splits, partial refund on one share, full
   refunds of all shares (revenue nets to zero), and voiding
   one/all shares (quantity follows non-voided lines; fully
   voided items disappear).
2. **Refund business dates.** Dashboard and financial
   "refunded" figures now group paid refunds by the business
   date they were paid on — branch timezone plus the
   configured business-day cutoff (default 04:00) — instead
   of the calendar date of `paid_at`. A refund paid 02:30
   local belongs to the previous business date; 04:30 lands
   on the next. The two attributions are documented in
   `ReportsService`: sale-date reporting (item/category
   revenue, peak-hour sales) nets refunds against the
   original invoice's date/hour; refund-date reporting
   (dashboard/financial refunded column) groups by payment
   business date. Over a range covering both, they reconcile
   exactly; per-date rows differ only by timing. Tests cover
   02:30 and 04:30 refunds and the reconciliation.
3. **POS loyalty isolation.** `PosScreen` now clears
   `customerPhone` and `loyaltyPoints` whenever the
   transaction changes: selecting a table, switching mode,
   issuing a bill (the invoice pins its customer), completing
   a takeaway payment, and closing a table (normal or
   override). Tests cover table/mode switches, consecutive
   customers (the next customer cannot redeem with the
   previous phone or points), and shared-table redemption
   charging only the entered customer.
4. **Delivery-zone branch enforcement.** The branch selector
   is now restricted at every layer: form options list only
   permitted branches, a server-side validation rule rejects
   other branches, and the create/edit pages re-assert
   permission before persisting
   (`DeliveryZoneResource::permittedBranchIds()` /
   `assertBranchPermitted()`). Actual Filament tests prove a
   branch-assigned manager cannot create or move a zone to
   another branch, a cross-tenant manager gets 404 on the
   edit page, and review moderation respects branch
   assignment (own-branch edit works, other-branch record is
   404, cashier has no `reviews.moderate`).

Final verification numbers for the complete submission are
recorded in §7.10/§7.11 and `docs/V1-ACCEPTANCE-MATRIX.md`;
evidence includes PostgreSQL and SQLite logs, Redis queue
evidence, Reverb checks, Playwright logs with all 56
screenshots, and Pint/Larastan results.

### 7.14 Round-3 final corrective pass (independent review of `d772e1a`)

The final independent review accepted the round-2 corrections
(financial calculations, split quantities, refund business
dates, reservation concurrency, OTP, tracking transparency,
visual improvements) and raised two blockers plus
documentation corrections, all completed in one focused pass:

1. **POS payment authorization (blocker).** `PosScreen::pay()`
   now enforces `billing.charge` server-side (hard 403 before
   any state change), as do `bill()`, `splitEvenly()` and
   `splitByItems()`; `selectInvoice()` requires
   `billing.view`. Unauthorized controls are hidden in the POS
   UI (waiters see ordering only, with a handover notice; the
   invoice lists require `billing.view`). Branch ownership is
   enforced on table selection, invoice selection, payment,
   billing/splits and table close, and `render()` never shows
   another branch's invoice even if the component property is
   tampered with. `BillingActions::recordPayment()` rejects
   allocations involving invoices outside the supplied branch.
   `PosAuthorizationTest` (5 tests) proves with real Livewire
   calls that a waiter cannot collect payment or issue
   invoices, an authorized cashier can, a branch-assigned
   cashier cannot access or settle another branch's invoice
   (POS and billing engine), an unassigned manager switching
   branches moves the POS operating branch with the record,
   and every denied attempt leaves payments, balances and
   statuses unchanged.
2. **POS loyalty state (blocker).** `selectInvoice()` clears
   `customerPhone`/`loyaltyPoints` when reopening an invoice;
   the remaining transaction-switch paths (table, mode, bill
   issuance, payment completion, table close) already clear
   the state. Regression test: opening another customer's
   invoice retains neither the previous phone nor points.
3. **Documentation.** The acceptance matrix's stale
   six-skipped-tests reference is corrected to eight (the
   round-3 Phase 2B figure is labelled historical); Phase 1 CI
   totals corrected to run #127 (116 tests / 458 assertions);
   original CI-verified Phase 2B features are now
   distinguished from the locally verified corrective
   additions; the specification's phase task IDs are
   preserved and noted; public deployment, production SMS and
   GitHub Actions verification remain explicitly pending.
4. **Final verification** re-run in full; §7.10–§7.11 carry
   the actual results and the evidence directory was
   refreshed.

### 7.15 Round-4 financial-control corrective pass (independent review of `054baef`)

The review accepted both round-3 blockers as fixed and
ordered one focused financial-control pass:

1. **Cash register authorization.** New spec-section-10
   abilities in `RolePermissions`: `cash.open` and
   `cash.count` (owner, manager, cashier), `cash.close` and
   `cash.movements` (owner, manager), `cash.zreport`
   (owner, manager, accountant). `CashActions` enforces the
   matching ability plus branch ownership on register
   opening, movements, count recording, close-out and the
   Z-report (denial throws before any record changes);
   `CashPanel` re-checks server-side and hides unavailable
   controls (waiters/kitchen see a restricted notice;
   cashiers see open/count and their session summary, not
   movements, close-out or the Z-report). A cashier's
   close-out count is recorded with `counted_by`/`counted_at`
   (migration `2026_12_20_000022`) before a manager finalizes
   the close. `CashAuthorizationTest` (5 tests) proves waiter
   denial on every operation, cashier open/count with
   movement/close/Z-report denial, manager movement/close/
   Z-report success, accountant Z-report-only access, and
   cross-branch denial — each denied attempt leaving
   sessions, movements and counts unchanged.
2. **Takeaway invoice reopening.** `selectInvoice()` now
   derives the transaction context from the selected
   invoice: dine-in invoices restore their table/session;
   takeaway invoices clear stale table/session state and set
   takeaway mode with the invoice's order. `pay()` follows
   the invoice's own context — a takeaway payment never
   closes or modifies a table, and a dine-in payment acts
   only on the invoice's session. `TakeawayInvoiceReopenTest`
   (3 tests) covers reopening takeaway after selecting a
   dine-in table, reopening after a fresh page load, exactly
   one payment record, the previous dine-in session remaining
   unchanged, and switching back to a dine-in invoice.
3. **Documentation.** The original specification task IDs
   are restored in the acceptance matrix and CURRENT-STATE:
   P2B-01 QR guest flow, P2B-02 Full KDS, P2B-03 Reverb
   realtime, P2B-04 Floor plan, P2B-05 Portfolio release.
   Product-editor improvements are listed separately with no
   invented identifier (the former "P2B-06" is removed). The
   P2B-05 portfolio release is stated as a locally verified
   demo; public deployment remains explicitly pending.
4. **Verification** re-run in full; §7.10–§7.11 carry the
   actual results and the evidence directory was refreshed.

This document, with §7.15, is the final consolidated v1
audit for Phase 2C.
