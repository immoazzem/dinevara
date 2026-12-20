# Dinevara Phase 3 — Revised Implementation Plan

Status: **planning only — not started.** Overall direction
approved by MH on 2026-12-20, subject to this revised plan
incorporating the independent review findings. Phase 3
implementation begins only after (a) the v1 PR stack merges
on green CI and (b) MH explicitly approves implementation.
The accepted v1 implementation is not changed by this plan.

Scope follows the specification (`docs/SPECIFICATION.md`,
Phase 3 — Inventory and advanced operations; inventory rules
in spec 8.7). Original task IDs **P3-01 … P3-06** are
preserved; internal subdivisions are labelled P3-01a,
P3-02a, etc.

Exit criteria (spec): food-cost % report real; stock
reconciles; advanced billing depth live. The food-cost
report is an explicit acceptance milestone (section 6),
not a by-product.

## 1. Quantity and unit-cost precision (applies to all slices)

### 1.1 Canonical units

- Every ingredient has exactly one **canonical unit** used
  for storage and arithmetic: `g` (mass), `ml` (volume) or
  `pcs` (count). Display/entry units (`kg`, `L`, `dozen`,
  `pack`) convert to the canonical unit at input time only.
- Conversion factors are exact integers or terminating
  decimals stored per unit pair (e.g. `kg → g = 1000`,
  `L → ml = 1000`, `dozen → pcs = 12`). Non-exact
  conversions (e.g. "1 cup") are not permitted; pack sizes
  are per-ingredient configuration (`pack_size_milli`).

### 1.2 Fixed-precision arithmetic

- Quantities are stored as **integer milli-units**
  (`quantity_milli` = thousandths of the canonical unit) in
  `BIGINT` columns. No floats anywhere in inventory math.
- Unit costs are stored as **integer micro-paisa per
  canonical unit** (`unit_cost_micro`), so a batch bought
  as 10 kg for ৳4,500.00 carries an exact cost of
  45,000,000 micro-paisa per gram without rounding loss.
- Money remains integer paisa (v1 rule). A cost line is
  `round_half_up(quantity_milli × unit_cost_micro / 1e9)`
  paisa, computed in 64-bit integer arithmetic.

### 1.3 Rounding rules (normative)

- Rounding happens **only** at valuation boundaries: batch
  receipt valuation, deduction cost posting, and report
  totals. Intermediate quantities and unit costs are never
  rounded.
- Half-up rounding to the nearest paisa. When a batch is
  consumed across several allocations, the final allocation
  absorbs the residual paisa so that
  `Σ allocation costs = batch receipt value` exactly
  (residual-to-last rule, deterministic by allocation id).
- Recipe quantities are milli-units; a recipe line for
  "0.25 pcs egg" is `250` milli-pcs and costs exactly.

## 2. Recipes: immutable versions and cost distinction (P3-01)

### 2.1 Entities

- `ingredients` (tenant, canonical_unit, display units,
  pack size, active)
- `recipes` (tenant, product_id, variant_key nullable,
  current_version_id)
- `recipe_versions` (recipe_id, version_no, status
  draft/published/superseded, published_by, published_at,
  theoretical_cost_micro snapshot at publish time)
- `recipe_version_lines` (recipe_version_id, ingredient_id,
  quantity_milli, wastage_bp, optional flag)
- `modifier_recipe_effects` (modifier option → ingredient
  quantity delta in milli-units, add/remove)

### 2.2 Rules

- A **published recipe version is immutable**. Editing
  creates a new draft version; publishing supersedes the
  previous version. Drafts are editable; published rows
  are never updated or deleted.
- At order confirmation, each `order_items` row snapshots
  `recipe_version_id` (the version published at that
  moment). Later recipe changes never alter confirmed
  orders, deductions or historical costs.
- **Theoretical cost** of an order item =
  Σ recipe-version line quantities (incl. wastage_bp and
  modifier effects) × reference unit cost. The reference
  cost is the ingredient's weighted-average batch cost at
  the report period end (documented in section 6).
- **Actual cost** of an order item = Σ FEFO batch
  allocations actually consumed (section 3), at each
  batch's own unit cost. Theoretical and actual are
  reported side by side; neither overwrites the other.

### 2.3 State transitions

`draft → published → superseded`. Exactly one published
version per recipe at any time (partial unique index).
Publishing requires `inventory.recipes.manage`.

## 3. Exactly-once deductions and FEFO allocation (P3-02)

### 3.1 Entities

- `stock_batches` (tenant, branch, ingredient, received_at,
  expiry_date, quantity_milli, remaining_milli,
  unit_cost_micro, source receipt/transfer id, status
  active/expired/depleted/written_off)
- `stock_movements` (append-only ledger: type
  receipt/deduction/waste/spoilage/count_variance/
  transfer_out/transfer_in/shortage/return, quantity_milli
  signed, batch_id nullable, reference type+id, actor,
  business_date)
- `stock_deductions` (order_item_id **unique**, recipe
  version snapshot, status pending/posted/shortage,
  idempotency_key unique)
- `stock_allocations` (deduction_id, batch_id,
  quantity_milli, cost_paisa) — the FEFO split of one
  deduction across batches

### 3.2 Exactly-once guarantee

- One `stock_deductions` row per order item, enforced by a
  database unique index on `order_item_id` and a unique
  idempotency key. A retried serve/complete action finds
  the existing deduction and returns it — never a second
  deduction.
- Deduction runs in one transaction: lock the deduction
  row (insert-or-lock), lock candidate batches
  `FOR UPDATE` in deterministic FEFO order, allocate,
  write movements, mark posted. Commit is atomic.
- Deduction triggers on fulfilment completion (served),
  per spec 8.7. Void before serve deducts nothing (no
  deduction row is created). A void after serve does not
  reverse the deduction; the food was consumed — reversal
  is a waste/spoilage movement if stock is recovered.

### 3.3 Deterministic FEFO

Candidate batches: same tenant+branch+ingredient,
`status = active`, `remaining_milli > 0`,
`expiry_date >= business_date` (expired batches are
excluded, section 4.2). Order: `expiry_date ASC,
received_at ASC, id ASC`. Same inputs always produce the
same allocation split.

### 3.4 Concurrency tests (genuine PostgreSQL)

Forked-process tests on PostgreSQL (the v1 pattern):
two workers serve items competing for the last batch
quantity; assertions: total allocated ≤ batch quantity,
exactly one deduction per order item, no negative
`remaining_milli`, allocation costs sum to batch value
under the residual-to-last rule.

## 4. Shortages, expiry, waste, counts, transfers (P3-02)

### 4.1 Shortage accounting

- If FEFO candidates cannot cover a deduction, the covered
  part allocates normally and the uncovered part is written
  as a **shortage movement** plus an **unresolved shortage
  record** (`stock_shortages`: deduction, ingredient,
  quantity_milli, status unresolved/resolved, resolved_by
  movement id). Shortages are preserved and reported —
  never silently clamped away.
- A later receipt does not auto-resolve a shortage; a
  manager resolves it explicitly (accept variance, or
  allocate from the new batch with a correcting movement),
  keeping the audit trail intact.
- **Strict mode** (per-branch setting, default off): when
  on, serving an item whose deduction cannot be fully
  covered is blocked with a clear error and no partial
  deduction posts. When off, the shortage path above
  applies. The mode is read inside the deduction
  transaction.

### 4.2 Expired batches

- A daily job (and a lazy check at allocation time) marks
  batches past `expiry_date` as `expired`; expired batches
  are excluded from FEFO and from available-stock figures.
- Expiry write-off is a `spoilage` movement requiring
  `inventory.writeoff` above a configurable value
  threshold; below it, cashier-level recording is allowed
  with reason. Expired quantity is reported in the
  food-cost milestone (section 6).

### 4.3 Waste and spoilage

- `waste` (preparation loss, dropped food) and `spoilage`
  (expired/damaged stock) are distinct movement types, each
  requiring a reason code; both allocate FEFO at recording
  time so cost is real, and both appear in reports
  separately from sales consumption.

### 4.4 Stock counts

- Count sessions per branch/ingredient set:
  `stock_counts` (status open/submitted/approved) +
  `stock_count_lines` (expected_milli snapshot, counted_milli).
- Submitting computes variance; approval posts
  `count_variance` movements (positive variance creates a
  batch at weighted-average cost; negative variance
  allocates FEFO). Approval requires
  `inventory.counts.approve`; the counter cannot approve
  their own count above the value threshold.
- Counts never edit batch quantities directly — movements
  only, so the ledger always reconciles:
  `Σ movements = batch remaining` per batch.

### 4.5 Branch transfers

- `stock_transfers` (from_branch, to_branch, status
  requested/approved/in_transit/received/cancelled) +
  `stock_transfer_lines` (ingredient, quantity_milli,
  source allocations, destination batch id).
- Approval locks source batches FEFO and writes
  `transfer_out` movements; receipt creates destination
  batches preserving unit cost and expiry, writing
  `transfer_in`. In-transit quantity is visible on both
  branches and is neither available nor lost.
- Double-deduction prevention: source allocation rows are
  unique per transfer line; a retried receipt finds the
  existing destination batch (unique
  `transfer_line_id` on batches) and returns it.
- Transfers net to zero at tenant level in food-cost
  reporting; branch-level reports show transfers in/out
  explicitly (section 6).

## 5. Purchasing depth (P3-03)

### 5.1 Entities

- `suppliers` (tenant, name, contact, active)
- `purchase_orders` (tenant, branch, supplier, status
  draft/ordered/partially_received/received/cancelled,
  supplier_invoice_no nullable, **unique per supplier**)
- `purchase_order_lines` (ingredient, ordered_milli,
  unit price snapshot micro, received_milli cumulative,
  returned_milli)
- `goods_receipts` (PO, received_by, received_at,
  idempotency_key **unique**, supplier_invoice_no)
- `goods_receipt_lines` (receipt, PO line, received_milli,
  accepted_milli, damaged_milli, batch_id created)
- `supplier_returns` (receipt line, quantity_milli, reason,
  status recorded/credited, debit reference)
- `purchase_price_history` (ingredient, supplier,
  unit_cost_micro, effective_at, source receipt id,
  **append-only**)

### 5.2 Rules

- **Partial and multiple receipts**: a PO accepts any
  number of receipts until cumulative accepted quantity
  reaches the ordered quantity; over-receipt beyond a
  configurable tolerance is rejected. PO status derives
  from cumulative quantities.
- **Damaged goods**: receipt lines split received into
  accepted (creates batch) and damaged (no batch; recorded
  for supplier claim). Damaged quantity never enters stock.
- **Returns**: a return references a receipt line; if the
  batch quantity is still on hand it is reduced by a
  `return` movement; if already consumed, the return
  records a cost variance instead of touching consumed
  allocations. Returns are idempotent by key.
- **Duplicate prevention**: unique idempotency key per
  receipt submission; unique `(supplier_id,
  supplier_invoice_no)` when an invoice number is given;
  the same delivery submitted twice returns the original
  receipt.
- **Immutable price history**: every accepted receipt line
  appends a price-history row. Corrections are new rows
  with a correction reference; history rows are never
  updated or deleted. Recipe reference costs and reports
  read history as of a timestamp.

## 6. Food-cost reporting — explicit acceptance milestone

Phase 3 is not accepted until this report reconciles on
seeded demo data and passes its acceptance tests. It is a
named milestone after P3-03, before P3-04 starts.

### 6.1 Definitions

For a branch and business-date range:

- **Net food sales** = Σ invoice food subtotals for
  non-voided invoices − discounts − refunded food shares
  (refund attributed to its refund business date, the v1
  rule). VAT, service charge and delivery fees are
  **excluded** from the denominator.
- **Theoretical cost** = Σ over served order items of
  recipe-version quantities (with wastage and modifier
  effects) × reference unit cost (weighted-average batch
  cost at period end).
- **Actual cost** = Σ deduction allocation costs for items
  served in the period + waste + spoilage + expiry
  write-offs in the period, each shown as its own line.
- **Variance** = actual − theoretical, split into:
  - *usage variance* (quantity differences incl. waste and
    shortages), and
  - *price variance* (batch cost vs reference cost).
- **Food-cost %** = actual cost ÷ net food sales × 100.
  Theoretical food-cost % is reported alongside.
- **Reconciliation identity** (must hold exactly):
  opening stock value + purchases − returns − actual cost
  − transfers out + transfers in = closing stock value,
  per ingredient and in total.

### 6.2 Treatment rules

- Waste/spoilage/expiry: inside actual cost, itemised —
  never hidden inside usage variance.
- Transfers: excluded from tenant-level cost; shown as
  in/out lines per branch; in-transit stock counts in
  neither branch's closing stock but is listed.
- Refunds: reduce net food sales on the refund business
  date; the refunded item's ingredient cost stays in
  actual cost (food was consumed) and is itemised as
  refunded-item cost.
- Discounts: reduce the denominator (net of discount);
  complimentary items (100% discount) contribute cost but
  no sales, itemised separately.
- Taxes/service/delivery: excluded from both numerator and
  denominator.
- Unresolved shortages: included in actual cost at
  reference cost and flagged until resolved.

## 7. Advanced billing on preserved v1 semantics (P3-04)

v1 financial semantics are preserved exactly; P3-04 adds
depth without redefining them:

- Separate, reconcilable figures everywhere: **gross
  payments** (captured), **allocations** (payment→invoice),
  **paid refunds**, **net collections** (gross − paid
  refunds), **outstanding balances** (invoice totals −
  allocations + refund reversals), **refundable credits**
  (overpayments and credit notes as a ledger).
- **Cumulative refund limit**: Σ (approved + paid refunds)
  for a payment never exceeds the payment amount, enforced
  inside the refund transaction with the payment row
  locked. Refund approval thresholds by role (spec section
  10): cashier requests, manager approves up to a
  configurable limit, owner above it.
- **Concurrent refund safety**: forked PostgreSQL tests —
  two workers refund the same payment simultaneously;
  exactly the valid subset succeeds, the limit holds, and
  allocations reverse once.
- **Idempotent credit operations**: every credit grant,
  application and reversal carries a unique idempotency
  key; credit balance is derived from ledger entries,
  never stored as a mutable number. Applying credit to an
  invoice is an allocation-like entry, reversible only by
  a reversing entry.
- Multi-payment polish: one invoice settled by several
  tenders (cash + bkash + credit) with per-tender change
  rules; unpaid tracking: aged outstanding list per
  customer/session with follow-up states
  (open/reminded/settled/written-off, write-off requires
  owner).

## 8. Scheduled orders (P3-06)

### 8.1 Lifecycle and state transitions

`scheduled → capacity_reserved → released → preparing →
ready → completed`, with `cancelled` reachable from
scheduled/capacity_reserved (and released only by manager
override), and `rescheduled` implemented as an atomic
cancel + new reservation pair linked by
`rescheduled_from_id`.

- **Preparation lead time**: per-branch setting (default
  30 minutes). Release time = slot start − lead time.
- **Atomic capacity reservation**: slots have a capacity
  (orders per slot per branch); reservation locks the slot
  row and increments reserved count in the same transaction
  as order creation. Over-capacity requests fail cleanly —
  no partial reservation.
- **Delayed kitchen release**: a scheduler job scans for
  orders whose release time has passed and transitions
  `capacity_reserved → released`, creating exactly one
  kitchen ticket per order (unique `order_id` on tickets;
  the status transition is the guard, so re-runs are
  no-ops).
- **Downtime recovery**: the release job is a catch-up
  scan, not a timer per order. After downtime it releases
  overdue orders once, flags them `released_late`, and
  reports the count. No order is released twice and none
  is skipped.
- **Cancellation**: free before release; after release,
  manager override with reason; capacity is freed in the
  same transaction. Prepaid scheduled orders follow the
  v1 refund rules.
- **Rescheduling**: new slot capacity is reserved first;
  only then is the old reservation released — a failed
  reschedule leaves the original order untouched.

## 9. Staff operations (P3-05)

- `shifts` (membership, branch, planned start/end) and
  `clock_events` (immutable in/out events). Attendance is
  derived from events; events are never edited.
- **Corrections**: a correction is an adjustment record
  (requested_by, reason, proposed times) requiring manager
  approval (`attendance.correct.approve`); approved
  adjustments layer over events in reports, originals stay
  visible.
- **Overnight shifts**: a shift belongs to the business
  date of its start (branch cutoff applies); clock-out on
  the next calendar day closes the same shift.
- **Overlap prevention**: one open clock-in per membership
  (partial unique index); shift creation checks overlap in
  the same transaction.
- **Staff sales attribution**: orders carry
  `taken_by_membership_id`; payments carry
  `received_by_membership_id` (already in v1). Per-staff
  sales reports use the order's business date and the
  v1 reporting rules (refunds on refund date).
- **Payroll remains export-only**: attendance + sales CSV
  exports (with v1 CSV sanitization) for external payroll;
  no wage calculation in Dinevara.

## 10. Database catalogue, ERD, modules, permissions, tests, migrations

### 10.1 New tables (catalogue)

Inventory: `ingredients`, `ingredient_units` (conversion
factors), `recipes`, `recipe_versions`,
`recipe_version_lines`, `modifier_recipe_effects`,
`stock_batches`, `stock_movements`, `stock_deductions`,
`stock_allocations`, `stock_shortages`, `stock_counts`,
`stock_count_lines`, `stock_transfers`,
`stock_transfer_lines`.

Purchasing: `suppliers`, `purchase_orders`,
`purchase_order_lines`, `goods_receipts`,
`goods_receipt_lines`, `supplier_returns`,
`purchase_price_history`.

Billing depth: `refund_requests` (approval workflow),
`credit_ledger_entries`, `outstanding_followups`.

Scheduled orders: `order_slots` (branch, slot start,
capacity, reserved count), plus columns on `orders`
(`scheduled_for`, `slot_id`, `release_at`, `released_late`,
`rescheduled_from_id`).

Staff: `shifts`, `clock_events`,
`attendance_adjustments`.

All tables tenant-scoped with `tenant_id`; branch-scoped
where operational; money in paisa, quantities in
milli-units, unit costs in micro-paisa (section 1).

### 10.2 Relationships (ERD summary)

- `products 1—n recipes 1—n recipe_versions 1—n
  recipe_version_lines n—1 ingredients`
- `order_items n—1 recipe_versions` (snapshot at confirm)
- `order_items 1—1 stock_deductions 1—n stock_allocations
  n—1 stock_batches n—1 ingredients`
- `stock_batches 1—n stock_movements`; every batch balance
  derives from its movements
- `suppliers 1—n purchase_orders 1—n purchase_order_lines`;
  `purchase_orders 1—n goods_receipts 1—n
  goods_receipt_lines → stock_batches`
- `purchase_price_history` references ingredient + supplier
  + source receipt line
- `stock_transfers 1—n stock_transfer_lines`; source
  allocations and destination batches reference the line
- `orders n—1 order_slots`; `shifts 1—n clock_events`;
  `attendance_adjustments n—1 shifts`

### 10.3 Module boundaries

New module `Inventory` (ingredients, recipes, stock engine,
counts, transfers) and `Purchasing` (suppliers, POs,
receipts, returns, price history). `Billing` gains refund
requests and the credit ledger without changing v1
allocation semantics. `Ordering` gains slots and the
release job. New module `Staff` (shifts, clock events,
adjustments, exports). `Reports` gains the food-cost
report (section 6). Cross-module writes go through action
classes and the outbox, as in v1; Inventory listens for
fulfilment-completion events to post deductions.

### 10.4 Authorization matrix (new abilities)

| Ability | Owner | Manager | Cashier | Waiter | Kitchen | Accountant |
|---|---|---|---|---|---|---|
| `inventory.view` | ✓ | ✓ | ✓ | — | ✓ | ✓ |
| `inventory.recipes.manage` | ✓ | ✓ | — | — | — | — |
| `inventory.movements.record` (waste/spoilage) | ✓ | ✓ | ✓ | — | ✓ | — |
| `inventory.writeoff` (above threshold) | ✓ | ✓ | — | — | — | — |
| `inventory.counts.record` | ✓ | ✓ | ✓ | — | ✓ | — |
| `inventory.counts.approve` | ✓ | ✓ | — | — | — | — |
| `inventory.transfers.manage` | ✓ | ✓ | — | — | — | — |
| `purchasing.view` | ✓ | ✓ | — | — | — | ✓ |
| `purchasing.orders.manage` | ✓ | ✓ | — | — | — | — |
| `purchasing.receipts.record` | ✓ | ✓ | ✓ | — | — | — |
| `billing.refunds.approve` | ✓ | ✓ (limit) | request | — | — | — |
| `billing.credits.manage` | ✓ | ✓ | — | — | — | — |
| `orders.schedule.manage` | ✓ | ✓ | ✓ | — | — | — |
| `staff.shifts.manage` | ✓ | ✓ | — | — | — | — |
| `attendance.correct.approve` | ✓ | ✓ | — | — | — | — |
| `reports.foodcost.view` | ✓ | ✓ | — | — | — | ✓ |

Branch assignment restricts every branch-scoped ability,
as in v1. Denied operations throw before any record
changes and are covered by unchanged-records assertions.

### 10.5 Concurrency and idempotency rules (global)

- Every externally retriable write carries a tenant-scoped
  unique idempotency key: deductions, receipts, returns,
  refunds, credit operations, slot reservations, transfer
  receipts.
- Lock ordering is fixed to prevent deadlocks: order item →
  deduction → batches (FEFO order) → movements; payment →
  refunds → allocations; slot → order.
- Optimistic `version` columns on mutable aggregates
  (batches' remaining is movement-derived, counts,
  transfers, POs) with refresh-prompt conflicts, as in v1.
- Events dispatch after commit via the outbox; the kitchen
  release and expiry jobs are idempotent catch-up scans.

### 10.6 Acceptance tests per slice

- **P3-01**: unit conversion exactness; milli/micro
  arithmetic and residual-to-last rounding; published
  version immutability; order-item version snapshot
  survives later recipe edits; theoretical cost fixture
  with hand-computed expected paisa.
- **P3-02**: FEFO order determinism; expired-batch
  exclusion; exactly-once deduction under retries; forked
  PostgreSQL concurrency (competing serves, last-batch
  race); shortage creation + resolution; strict-mode block;
  count variance approval (counter ≠ approver above
  threshold); transfer in-transit accounting and
  double-receipt prevention; ledger reconciliation
  identity per batch.
- **P3-03**: partial/multiple receipts; over-receipt
  rejection; damaged-goods split; return of consumed vs
  unconsumed stock; duplicate receipt (same key, same
  supplier invoice) returns original; price history
  append-only with as-of reads.
- **Food-cost milestone**: seeded week reconciles exactly
  (opening + purchases − returns − actual = closing);
  theoretical vs actual variance split; food-cost % with
  discounts, refunds, waste, transfers, complimentary
  items, VAT/service/delivery excluded — each treatment
  asserted by a named test.
- **P3-04**: cumulative refund limit; forked concurrent
  refunds; idempotent credit grant/apply/reverse; net
  collections vs outstanding vs credits reconcile;
  multi-tender settlement; write-off authorization.
- **P3-05**: overnight shift business date; overlap
  rejection; correction approval flow (originals
  preserved); per-staff sales attribution with refunds on
  refund date; export sanitization.
- **P3-06**: capacity race (forked reservations for the
  last slot place); release exactly-once across job
  re-runs; downtime catch-up flags late releases;
  reschedule atomicity (failed reschedule keeps original);
  cancellation frees capacity; post-release cancellation
  requires manager.

### 10.7 Demo data and visual evidence

- `ScreenshotSeeder` extended deterministically: 12+
  ingredients with batches across two branches (including
  one near-expiry and one expired batch), published recipes
  for the demo menu, one PO with a partial receipt, one
  transfer in transit, one count with variance, scheduled
  orders in three states, shifts incl. one overnight.
- Playwright captures per new screen (recipe editor, stock
  board, count flow, PO/receipt, transfer, food-cost
  report, schedule board, attendance) desktop + mobile,
  with visual-regression assertions (no overflow, 44px
  targets, reconciled totals visible) in the v1 style.
- Evidence published per slice under
  `docs/evidence/phase-3/` with the same sanitized-log
  discipline as Phase 2C.

### 10.8 Migration strategy

- Additive migrations only, one per slice sub-step,
  backward-compatible with the frozen v1 code until the
  slice's PR merges (new tables/columns nullable or
  defaulted; v1 paths untouched).
- Backfills are separate, idempotent seeders/jobs (e.g.
  reference costs), never inside schema migrations.
- Each migration ships with a rollback note; destructive
  changes require an ADR in `docs/DECISIONS.md` and MH
  approval.
- Phase 3 branches stack on the merged v1 `main` only —
  no Phase 3 code lands on the v1 PR stack.

## 11. Risks and decisions requiring MH approval

Decisions needed before or during implementation:

1. **Strict mode default** — permissive (shortage records)
   vs strict (block serving) per branch; proposal:
   permissive default, strict opt-in.
2. **Write-off and count-approval thresholds** — value
   limits above which manager approval is required.
3. **Reference cost choice** for theoretical costing —
   weighted-average at period end (proposed) vs latest
   purchase price.
4. **Refund approval limits** — manager ceiling in ৳;
   owner above it.
5. **Slot capacity defaults** — orders per 15/30-minute
   slot, lead time (proposed 30 min), cancellation window
   and any cancellation fee policy.
6. **Over-receipt tolerance** for purchase orders
   (proposed 0% default).
7. **Food-cost denominator** confirmation — net food sales
   excluding VAT/service/delivery (proposed, section 6.1).

Risks:

- **Data-entry burden**: recipes for the full menu are the
  long pole; mitigated by recipe cloning and bulk import
  in P3-01 if MH approves the scope.
- **Cost accuracy depends on count discipline**: the
  milestone report makes variance visible rather than
  hiding it; unresolved shortages stay flagged.
- **Concurrency surface grows** (deductions, slots,
  refunds): mitigated by the forked PostgreSQL test
  pattern proven in v1 and fixed lock ordering.
- **Scope creep toward Phase 4/5**: AI insights and SaaS
  billing stay out; any pull-forward needs MH approval.

## 12. Sequencing (for MH approval)

1. P3-01 ingredients & recipes
2. P3-02 stock engine (incl. counts, transfers)
3. P3-03 suppliers & purchases
4. **Food-cost milestone** (section 6) — acceptance gate
5. P3-04 advanced billing
6. P3-05 staff operations
7. P3-06 delivery depth (scheduled orders)

Each slice: spec slice → implementation PR chain →
independent review → corrective pass if needed → audit
section → MH acceptance, mirroring the Phase 2C loop.
Phase 3 closes with a consolidated audit against the exit
criteria and this plan's acceptance tests.
