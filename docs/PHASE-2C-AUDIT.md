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
