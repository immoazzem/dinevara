# Dinevara Phase 3 — Revised Implementation Plan

Status: **DESIGN FROZEN — approved by MH on 2026-12-21 at
commit `be93273`**, with the documentation cleanup and
operating-policy decisions recorded in ADR-0012 (section
11). Overall direction, architecture, original task IDs
and implementation sequence were accepted by independent
review on 2026-12-20; the consolidated corrections and
final consistency patch (atomic serve+deduction, expiry
semantics, corrected Fixture C, overflow Fixture E2,
receipt-snapshot supplier credit, recoverable delivery
failure) are incorporated. No further scope expansion or
planning rounds are needed unless a material contradiction
is discovered. **This approves the design only.**
Implementation is not authorized: Phase 3 implementation
begins only after (a) the v1 PR stack merges on green CI
and (b) MH explicitly authorizes implementation. The
accepted v1 implementation is not changed by this plan.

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
- Money remains integer paisa (v1 rule).
- **Overflow safety**: `quantity_milli × unit_cost_micro`
  can exceed signed 64-bit range for large batches (e.g.
  1,000 kg × a high micro-paisa unit cost). All valuation
  multiplication therefore uses arbitrary-precision integer
  arithmetic (PHP `bcmath` string integers, or PostgreSQL
  `numeric` in SQL), never native 64-bit multiplication.
  Bounds are documented per column and asserted in tests
  with maximum-size fixtures (Appendix A, Fixture E).

### 1.3 Rounding rules (normative)

- Rounding happens **only** at valuation boundaries: batch
  receipt valuation, deduction cost posting, and report
  totals. Intermediate quantities and unit costs are never
  rounded.
- **Original batch value preservation**: every batch stores
  `batch_value_paisa` — the exact paisa value accepted at
  receipt — alongside its quantity. The batch's value is
  never re-derived from a rounded unit cost.
- **Cumulative proportional rounding**: the cost of the
  n-th allocation from a batch is
  `round_half_up(cumulative_allocated_milli × batch_value_paisa / batch_quantity_milli) − Σ costs of allocations 1..n−1`,
  computed with arbitrary-precision integers. Cumulative
  rounding guarantees `Σ allocation costs = batch_value_paisa`
  exactly when the batch is fully consumed, with no drift
  and no dependence on allocation order beyond the
  deterministic FEFO sequence.
- Recipe quantities are milli-units; a recipe line for
  "0.25 pcs egg" is `250` milli-pcs and costs exactly.

## 2. Recipes: immutable versions and cost distinction (P3-01)

### 2.1 Entities

- `ingredients` (tenant, canonical_unit, display units,
  pack size, active)
- `recipes` (tenant, product_id, variant_key nullable —
  named variants deferred/rejected in P3-01a until order lines
  carry variant selection; default variant only,
  current_version_id)
- `recipe_versions` (recipe_id, version_no, status
  draft/published/superseded, published_by, published_at,
  theoretical_cost_micro snapshot at publish time)
- `recipe_version_lines` (recipe_version_id, ingredient_id,
  quantity_milli, wastage_bp, optional flag)
- `modifier_recipe_effects` (**recipe_version_id**, modifier
  option → ingredient quantity delta in milli-units,
  add/remove) — effects are versioned with the recipe
  version, so a confirmed order item's snapshot
  (`recipe_version_id` + its modifier option ids) fully
  determines its deduction forever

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
- **Missing recipe**: a product with no published recipe
  version can still be sold (v1 behaviour preserved). Its
  order items snapshot `recipe_version_id = null`; serving
  creates a deduction record flagged `no_recipe` with no
  allocations, and reports list the item's revenue under
  "no recipe — cost unknown" instead of silently treating
  its cost as zero.
- **Missing cost**: an ingredient with no batch and no
  price history has no reference cost. Theoretical cost
  for affected items is reported as **incomplete** (named
  ingredients listed), never as zero; actual cost follows
  the shortage path (section 4.1) and is valued only when a
  cost exists. Reports refuse to present a food-cost %
  without flagging incomplete coverage.

### 2.3 State transitions

`draft → published → superseded`. Exactly one published
version per recipe at any time (partial unique index).
Publishing requires `inventory.recipes.manage`.

## 3. Exactly-once deductions and FEFO allocation (P3-02)

### 3.1 Entities

- `stock_batches` (tenant, branch, ingredient, received_at,
  expiry_date, quantity_milli, remaining_milli,
  unit_cost_micro, **batch_value_paisa** (original accepted
  value, preserved), allocated_value_paisa (cumulative
  posted cost), source receipt/transfer id, status
  active/expired/depleted/written_off)
- `stock_movements` (append-only ledger: type
  receipt/deduction/waste/spoilage/count_variance/
  transfer_out/transfer_in/shortage/return, quantity_milli
  signed, batch_id nullable, reference type+id, actor,
  business_date)
- `stock_deductions` (order_item_id **unique**, recipe
  version snapshot, status
  pending/posted/shortage/**no_recipe**,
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
- **Atomic served transition**: the fulfilment transition
  to `served` and the inventory deduction execute in **one
  database transaction** — lock the order item, verify the
  transition, insert-or-lock the deduction, lock candidate
  batches `FOR UPDATE` in deterministic FEFO order,
  allocate, write movements, mark the item served and the
  deduction posted, commit once. There is no state in
  which an item is served but its deduction is missing, or
  deducted but not served. **Strict mode is enforced
  inside this transaction** (insufficient stock aborts the
  serve); after-commit listeners/outbox events are used
  only for notifications and reporting projections, never
  for the deduction itself.
- Deduction triggers on fulfilment completion (served),
  per spec 8.7. Void before serve deducts nothing (no
  deduction row is created). A void after serve does not
  reverse the deduction; the food was consumed — reversal
  is a waste/spoilage movement if stock is recovered.

### 3.3 Deterministic FEFO

Candidate batches: same tenant+branch+ingredient,
`status = active`, `remaining_milli > 0`, and not expired
under the expiry rule of section 4.2 (branch-local calendar
expiry or explicit expiry timestamp, independent of the
business-day cutoff). Order: `expiry_date ASC NULLS LAST,
received_at ASC, id ASC` — **non-expiring batches
(`expiry_date = null`) always sort last**. Same inputs
always produce the same allocation split.

### 3.4 Concurrency tests (genuine PostgreSQL)

Forked-process tests on PostgreSQL (the v1 pattern):
two workers serve items competing for the last batch
quantity; assertions: total allocated ≤ batch quantity,
exactly one deduction per order item, no negative
`remaining_milli`, allocation costs sum to the preserved
batch value under cumulative proportional rounding.

## 4. Shortages, expiry, waste, counts, transfers (P3-02)

### 4.0 Two reconciliations, kept separate

- **Physical inventory reconciliation** is exact and
  ledger-based: per batch and per ingredient,
  `received − deductions − waste − spoilage − physical
  supplier returns − transfers out + transfers in
  ± approved count adjustments = remaining`. Expiry
  write-offs are spoilage movements with reason `expiry`
  targeted at the expired batch — they are counted **once**,
  inside spoilage, never again as a separate term. The
  identity involves only real movements of real batches
  and must hold to the milli-unit and to the paisa (via
  cumulative proportional rounding).
- **Management shortage estimates** are reporting figures,
  not stock: unresolved shortages (section 4.1) are valued
  at the period reference cost for management reports and
  flagged as estimates. They never create, move or value
  physical batches, and the two reconciliations are
  presented in separate report sections so an estimate can
  never masquerade as physical stock.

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

- Expiry uses **branch-local calendar dates or explicit
  expiry timestamps**, independent of the 04:00 business-day
  cutoff: a batch with `expiry_date = D` is allocatable
  until the end of calendar date D in the branch timezone;
  a batch with `expires_at` is allocatable while the
  current instant is before `expires_at`. A daily job marks
  expired batches as `expired`, and the allocation query
  independently re-checks expiry inside the deduction
  transaction, so a missed job run can never allocate
  expired stock.
- Expired batches are excluded from FEFO and from
  available-stock figures. An expiry write-off is a
  `spoilage` movement that **targets the actual expired
  batch** (the movement references that batch and consumes
  its remaining quantity) — it never FEFO-allocates across
  other batches. Write-off requires `inventory.writeoff`
  above a configurable value threshold; below it,
  cashier-level recording is allowed with reason. Expired
  quantity is reported in the food-cost milestone
  (section 6).

### 4.3 Waste, spoilage and low-stock alerts

- `waste` (preparation loss, dropped food) and `spoilage`
  (expired/damaged stock) are distinct movement types, each
  requiring a reason code; both appear in reports
  separately from sales consumption. Waste of unserved
  stock allocates FEFO at recording time so cost is real.
  **Waste recorded against an already-served order item
  never deducts again**: the item's deduction already
  consumed the ingredients, so such waste is an
  informational record linked to the existing deduction,
  with no new allocation — duplicate deduction for served
  waste is structurally impossible (the unique deduction
  per order item, section 3.2). Waste never creates a
  shortage record; shortages arise only from deductions
  (section 4.1).
- **Low-stock alerts**: each ingredient/branch has a
  reorder point (milli-units). Alerts are stateful: one
  alert opens when available stock crosses below the
  reorder point and closes when it rises above it again —
  no repeated alerts for the same crossing. Alert state is
  evaluated inside the movement transaction that changes
  availability, and delivered via the outbox.

### 4.4 Stock counts

- Count sessions per branch/ingredient set:
  `stock_counts` (status open/submitted/approved/rejected)
  + `stock_count_lines` (expected_milli snapshot,
  counted_milli, variance value snapshot).
- **Count concurrency**: at most one open count per
  branch+ingredient (partial unique index). Opening a
  count snapshots expected quantities with a version
  guard; movements posted after the snapshot are recorded
  as post-snapshot movements and reconciled at submission
  (`expected_at_submit = snapshot + post-snapshot
  movements`), so concurrent trading never corrupts the
  count and the count never blocks trading.
- Submitting computes variance. **Movements between
  observation and approval are handled explicitly**:
  movements posted after submission (and after the
  snapshot) are reconciled at approval time —
  `expected_at_approval = snapshot + all movements up to
  approval` — and the variance is recomputed against the
  counted quantity before approval posts anything; if the
  recomputed variance crosses the review trigger, the
  count returns for re-review instead of approving stale
  figures. Approval then posts `count_variance` movements
  (positive variance creates a batch at weighted-average
  cost; negative variance allocates FEFO). Approval requires
  `inventory.counts.approve` with **separation**: the
  counter cannot approve their own count when absolute
  variance value exceeds BDT 1,000 **or** 2% of counted
  value, whichever triggers first (recommended default,
  section 11). Count adjustments are part of the physical
  reconciliation identity (section 4.0).
- Counts never edit batch quantities directly — movements
  only, so the ledger always reconciles:
  `Σ movements = batch remaining` per batch.

### 4.5 Branch transfers

- `stock_transfers` (from_branch, to_branch, status
  requested/approved/in_transit/received/cancelled) +
  `stock_transfer_lines` (ingredient, quantity_milli) +
  **`stock_transfer_allocations`** (transfer_line_id,
  source_batch_id, quantity_milli, unit_cost_micro,
  expiry_date, destination_batch_id).
- Approval locks source batches FEFO and writes one
  transfer allocation **per source batch**, preserving that
  batch's individual unit cost and expiry — costs are never
  blended across batches. Each transfer allocation stores
  its **allocated value in paisa** (cumulative proportional
  rounding against the source batch), and receipt creates
  **one destination batch per transfer allocation** whose
  `batch_value_paisa` equals that preserved paisa value,
  carrying its source batch's cost, expiry and a
  `source_batch_id` identity link, writing `transfer_in`
  movements per batch. Transferred value is preserved to
  the paisa across branches.
- **In-transit valuation**: in-transit quantity is valued
  at its source batch costs, counted in tenant stock value
  and listed separately in reports; it is available at
  neither branch until received.
- Double-deduction prevention: transfer allocations are
  unique per (transfer_line, source_batch); a retried
  receipt finds the existing destination batches (unique
  `transfer_allocation_id` on batches) and returns them.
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
- `supplier_credit_ledger` (supplier, entry type
  credit_grant/credit_applied/credit_reversed, amount_paisa,
  source return/damage id, idempotency_key **unique**)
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
- **Supplier credit accounting**: damaged goods and
  accepted returns create **supplier credit** entries in
  `supplier_credit_ledger`. Valuation: returns of received
  stock use the batch's cumulative proportional value;
  **damaged goods have no physical batch**, so their credit
  is valued from the receipt line's **immutable price
  snapshot** (snapshot unit price × damaged quantity,
  cumulative proportional rounding against the receipt
  line value) — never from a batch that does not exist.
  Credit is applied against future purchase payments as
  explicit ledger entries — never as a mutable balance
  field — and the supplier credit balance is always
  derivable from the ledger. Credit application is
  idempotent and cannot exceed the outstanding credit or
  the payable amount.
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
- **Actual (recorded consumption) cost** = Σ deduction
  allocation costs for items served in the period + waste
  + spoilage in the period. Expiry write-offs are spoilage
  movements with reason `expiry`, shown as a spoilage
  sub-line and counted once. **Approved count adjustments
  are not consumption cost**: they appear as their own
  reconciling line below actual cost (section 6.2).
- **Variance** = actual − theoretical, split into:
  - *usage variance* (quantity differences incl. waste and
    shortages), and
  - *price variance* (batch cost vs reference cost).
- **Food-cost %** = actual cost ÷ net food sales × 100.
  Theoretical food-cost % is reported alongside.
  **Zero or negative net food sales**: when net food sales
  are zero (no sales, or refunds equal sales) or negative
  (refunds exceed sales in the period), percentages are
  **not presented** — the report shows "n/a — no net food
  sales" (or "n/a — net refunds exceed sales"), while all
  cost lines, variances in paisa and the reconciliation
  identity are still reported in full. A percentage is
  never computed against a zero or negative denominator.
- **Reconciliation identity** (must hold exactly, physical
  reconciliation per section 4.0):
  opening stock value + purchases − supplier returns
  − actual cost − transfers out + transfers in
  ± approved count adjustments = closing stock value,
  per ingredient and in total. In-transit stock is valued
  at source batch cost and shown as its own line between
  transfers out and transfers in at tenant level.
- **Historical cost snapshots**: at each period close, the
  reference (weighted-average) cost per ingredient is
  snapshotted into `cost_snapshots` (ingredient, period,
  reference_cost_micro, computed_at). Reports for a closed
  period read the snapshot, so re-running a historical
  report always reproduces the same numbers even after
  later purchases change current averages.

### 6.2 Treatment rules

- Waste/spoilage (incl. expiry write-offs, counted once):
  inside actual consumption cost, itemised — never hidden
  inside usage variance.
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
- Unresolved shortages: reported in the management
  shortage section at reference cost and flagged until
  resolved; they are **not** part of physical actual cost
  (section 4.0 separation) and the report shows both
  figures distinctly.
- Count adjustments: **kept separate from recorded
  consumption cost**. Approved count variances appear as
  their own reconciling line between actual cost and
  closing stock, each applied **exactly once** (Fixture C:
  the −৳23.00 rice adjustment reconciles stock without
  entering the ৳4,998.00 consumption cost or the food-cost
  % numerator). Physical reconciliation and the report
  agree because the identity carries the adjustment as its
  own term.

## 7. Advanced billing on preserved v1 semantics (P3-04)

v1 financial semantics are preserved exactly; P3-04 adds
depth without redefining them:

- Separate, reconcilable figures everywhere: **gross
  payments** (captured), **allocations** (payment→invoice),
  **paid refunds**, **net collections** (gross − paid
  refunds), **outstanding balances** (invoice totals −
  allocations; refund reversals never add back to
  collectible balances — a settled invoice stays settled,
  Fixture D), **refundable credits** (overpayments and
  credit notes as a ledger).
- **Settled-invoice semantics preserved (v1)**: a paid
  invoice stays settled after a refund. Refunds reverse
  allocations for reporting and move the invoice to
  `partially_refunded`/`refunded`, but the balance remains
  0 — a refund never reopens a settled invoice for
  recollection, and outstanding balances arise only from
  unpaid or partially paid invoices.
- **Two refund limits, both enforced** inside the refund
  transaction with the payment and allocation rows locked:
  (a) **payment-level** — Σ (approved + paid refunds) for a
  payment never exceeds the payment amount; (b)
  **allocation-level** — Σ refund reversals against one
  invoice never exceeds that invoice's allocated amount
  from the payment. Refund permissions are separate:
  `billing.refunds.request` (cashier and above) creates a
  request; `billing.refunds.approve` approves it — manager
  up to a **BDT 2,000 cumulative ceiling across related
  refunds** (refunds on the same payment/invoice aggregate
  against the ceiling, so splitting cannot bypass it),
  owner above it. Cashiers never approve refunds.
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
  `capacity_reserved → released`, creating kitchen tickets
  **per station** exactly once. Multi-station orders keep
  their v1 ticket structure: tickets are unique per
  `(order_id, station)` — there is no unique `order_id`-only
  constraint. The status transition plus the
  `(order_id, station)` uniqueness make re-runs no-ops
  while preserving one ticket per station group.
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

### 8.2 Delivery lifecycle and zone refinements

Delivery orders (scheduled or immediate) follow the full
lifecycle: `confirmed → preparing → ready → picked_up →
delivered`. `delivered` and `cancelled` are terminal.
**`failed` (rider could not deliver, with reason) is a
recoverable state, not terminal**: a failed order returns
to `ready` for re-dispatch (new rider assignment) or moves
to `cancelled` by manager decision; each failure attempt
is recorded. Each transition is timestamped and visible on
the customer tracking page and the staff board;
`picked_up` requires a rider assignment (manual in this
slice).

Zone refinements on the P2C-02 foundation: per-zone
preparation lead time and delivery windows, minimum order
amounts per zone, fee tiers (flat or distance-banded where
distance data exists), and zone capacity counted into the
slot reservation of section 8.1. Zone changes never alter
already-confirmed orders (fee/minimum snapshotted at
confirmation, as in v1).

## 9. Staff operations (P3-05)

- `shifts` (membership, branch, planned start/end),
  `attendance_sessions` (one per clock-in/out pair) and
  `clock_events` (immutable in/out events). Attendance is
  derived from sessions/events; events are never edited.
- **Session uniqueness**: at most one **open** attendance
  session per membership, enforced by a partial unique
  index (`membership_id WHERE status = 'open'`) — enforced
  by the database, not only by application checks.
- **Corrections**: a correction is an adjustment record
  (requested_by, reason, proposed times) requiring manager
  approval (`attendance.correct.approve`); approved
  adjustments layer over events in reports, originals stay
  visible. **Approval separation**: the requester can never
  approve their own correction — a manager's own correction
  requires the owner; enforced server-side.
- **Overnight shifts**: a shift belongs to the business
  date of its start (branch cutoff applies); clock-out on
  the next calendar day closes the same shift.
- **Overlap prevention**: shift creation and clock-in check
  overlap inside a transaction that locks the membership
  row, so two concurrent requests cannot create overlapping
  shifts or two open sessions; the partial unique index is
  the final guard.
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
`recipe_version_lines`, `modifier_recipe_effects`
(versioned), `stock_batches`, `stock_movements`,
`stock_deductions`, `stock_allocations`, `stock_shortages`,
`stock_counts`, `stock_count_lines`, `stock_transfers`,
`stock_transfer_lines`, `stock_transfer_allocations`,
`stock_alerts` (low-stock state), `cost_snapshots`
(period reference costs).

Purchasing: `suppliers`, `purchase_orders`,
`purchase_order_lines`, `goods_receipts`,
`goods_receipt_lines`, `supplier_returns`,
`supplier_credit_ledger`, `purchase_price_history`.

Billing depth: `refund_requests` (approval workflow),
`credit_ledger_entries`, `outstanding_followups`.

Scheduled orders: `order_slots` (branch, slot start,
capacity, reserved count), plus columns on `orders`
(`scheduled_for`, `slot_id`, `release_at`, `released_late`,
`rescheduled_from_id`, delivery lifecycle timestamps and
`rider_membership_id`). Kitchen tickets keep the v1
per-station structure with uniqueness on
`(order_id, station)`.

Staff: `shifts`, `attendance_sessions`, `clock_events`,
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
- `stock_transfers 1—n stock_transfer_lines 1—n
  stock_transfer_allocations`; each allocation references
  one source batch and creates one destination batch
  (`source_batch_id` identity preserved)
- `suppliers 1—n supplier_credit_ledger`; credit entries
  reference returns/damaged receipt lines
- `cost_snapshots` reference ingredient + period
- `orders n—1 order_slots`; `kitchen_tickets` unique per
  `(order_id, station)`; `shifts 1—n attendance_sessions
  1—n clock_events`; `attendance_adjustments n—1 shifts`

### 10.3 Module boundaries

New module `Inventory` (ingredients, recipes, stock engine,
counts, transfers) and `Purchasing` (suppliers, POs,
receipts, returns, price history). `Billing` gains refund
requests and the credit ledger without changing v1
allocation semantics. `Ordering` gains slots and the
release job. New module `Staff` (shifts, clock events,
adjustments, exports). `Reports` gains the food-cost
report (section 6). Cross-module writes go through action
classes, as in v1. **Section 3.2 is authoritative for
deductions**: the Ordering fulfilment action calls the
Inventory deduction service inside the same database
transaction as the served transition, so serve and
deduction commit atomically; the outbox carries only
after-commit notifications and projections, never the
deduction itself.

### 10.4 Authorization matrix (new abilities)

| Ability | Owner | Manager | Cashier | Waiter | Kitchen | Accountant |
|---|---|---|---|---|---|---|
| `inventory.view` | ✓ | ✓ | ✓ (availability only, no costs) | — | ✓ | ✓ (read-only) |
| `inventory.recipes.manage` | ✓ | ✓ | — | — | — | — |
| `inventory.movements.record` (waste/spoilage) | ✓ | ✓ | ✓ (within thresholds) | — | ✓ (within thresholds) | — |
| `inventory.writeoff` (above threshold) | ✓ | ✓ | — | — | — | — |
| `inventory.counts.record` | ✓ | ✓ | ✓ | — | ✓ | — |
| `inventory.counts.approve` | ✓ | ✓ | — | — | — | — |
| `inventory.transfers.manage` | ✓ | ✓ | — | — | — | — |
| `purchasing.view` | ✓ | ✓ | — | — | — | ✓ (read-only) |
| `purchasing.orders.manage` | ✓ | ✓ | — | — | — | — |
| `purchasing.receipts.record` | ✓ | ✓ | config (default off) | — | — | — |
| `billing.refunds.request` | ✓ | ✓ | ✓ | — | — | — |
| `billing.refunds.approve` | ✓ | ✓ (limit) | — | — | — | — |
| `billing.credits.manage` | ✓ | ✓ | — | — | — | — |
| `orders.schedule.manage` | ✓ | ✓ | ✓ | — | — | — |
| `staff.shifts.manage` | ✓ | ✓ | — | — | — | — |
| `attendance.correct.approve` | ✓ | ✓ | — | — | — | — |
| `reports.foodcost.view` | ✓ | ✓ | — | — | — | ✓ (read-only) |

Branch assignment restricts every branch-scoped ability,
as in v1. Denied operations throw before any record
changes and are covered by unchanged-records assertions.

**Reconciliation with the specification (section 10).**
Spec rows: "Inventory/purchases — Owner ✓, Manager ✓,
Kitchen: waste entry"; "Reports/exports — Owner ✓,
Manager ✓, Waiter/Cashier: day summary"; "Refund — Owner
✓, Manager ✓ threshold, Waiter/Cashier: request only";
"Staff/memberships — Owner ✓, Manager ✓ (limited)";
"Reservations manage — Owner ✓, Manager ✓, Waiter/Cashier
✓". Against those rows:

- Aligned with spec: `inventory.recipes.manage`,
  `inventory.writeoff`, `inventory.counts.approve`,
  `inventory.transfers.manage`, `purchasing.orders.manage`
  (owner/manager); kitchen `inventory.movements.record`
  (spec waste entry); refunds — cashier requests via
  `billing.refunds.request`, approval via
  `billing.refunds.approve` (owner, manager to the
  cumulative ceiling); `staff.shifts.manage` and
  `attendance.correct.approve` (manager, limited);
  `orders.schedule.manage` for cashier (reservations row).
- **Expansions beyond the spec matrix — decided by MH on
  2026-12-21** (ADR-0012):
  - **Cashier**: `inventory.view` approved as
    **availability-only visibility without purchase costs**
    (quantities and stock state; unit costs and batch
    values hidden). `inventory.movements.record` (waste
    recording) is an **approved expansion**, allowed within
    the approved thresholds. `inventory.counts.record`
    approved (counting without adjustment approval).
    `purchasing.receipts.record` **disabled by default**,
    configurable by the owner. No cashier refund approval
    and no inventory adjustment approval
    (`inventory.writeoff`, `inventory.counts.approve`,
    `inventory.transfers.manage` denied).
  - **Kitchen**: `inventory.counts.record` approved
    (counting without adjustment approval);
    `inventory.movements.record` within thresholds.
  - **Accountant**: `inventory.view`, `purchasing.view`
    and `reports.foodcost.view` approved **read-only**.

### 10.5 Concurrency and idempotency rules (global)

- Every externally retriable write carries a tenant-scoped
  unique idempotency key: deductions, receipts, returns,
  refunds, credit operations, slot reservations, transfer
  receipts. Each key stores a **payload hash**: the same
  key with the same payload returns the original result;
  the same key with a **different payload is rejected as
  a conflict (409)** and changes nothing — a key can never
  silently replay a different operation.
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
  arithmetic with cumulative proportional rounding and
  overflow fixtures (Appendix A); published version
  immutability; order-item version snapshot survives later
  recipe edits; versioned modifier effects; missing-recipe
  and missing-cost reporting; theoretical cost fixture with
  hand-computed expected paisa.
- **P3-02**: FEFO order determinism incl. non-expiring
  batches sorting last; expired-batch exclusion at the
  branch-local calendar/timestamp boundary (independent of
  the 04:00 cutoff); expiry write-off targets the actual
  expired batch; served-item waste never re-deducts;
  **atomic serve+deduction** (strict-mode failure leaves
  the item unserved and undeducted; success posts both or
  neither);
  exactly-once deduction under retries; forked PostgreSQL
  concurrency (competing serves, last-batch race); shortage
  creation + resolution with physical/management
  separation; low-stock alert single-crossing semantics;
  count concurrency (post-snapshot movements reconciled,
  second open count rejected); count approval separation
  at the BDT 1,000-or-2% trigger; transfer allocations
  preserve per-batch cost/expiry/identity; in-transit
  valuation; double-receipt prevention; ledger
  reconciliation identity per batch.
- **P3-03**: partial/multiple receipts; over-receipt
  rejection at 0% tolerance; damaged-goods split with
  supplier credit valued from the immutable receipt price
  snapshot (no batch exists); return of consumed vs
  unconsumed stock; supplier credit grant/apply/reverse
  with balance derivation and over-application rejection;
  duplicate receipt (same key + same payload returns
  original; same key + different payload rejected as a
  conflict); price history append-only with as-of reads.
- **Food-cost milestone**: seeded week reconciles exactly
  (opening + purchases − returns − actual ± count
  adjustments = closing, in-transit itemised); theoretical
  vs actual variance split; food-cost % with discounts,
  refunds, waste, transfers, complimentary items,
  VAT/service/delivery excluded — each treatment asserted
  by a named test; historical snapshot reproducibility
  (re-run after later purchases returns identical figures).
- **P3-04**: settled invoice stays settled after refund
  (balance 0, status refunded); payment-level **and**
  allocation-level refund limits; forked concurrent
  refunds; idempotent credit grant/apply/reverse; net
  collections vs outstanding vs credits reconcile;
  multi-tender settlement; write-off authorization.
- **P3-05**: overnight shift business date; concurrent
  clock-in race yields one open session; overlapping-shift
  rejection under concurrency; correction approval flow
  with requester ≠ approver (manager self-correction
  requires owner); per-staff sales attribution with
  refunds on refund date; export sanitization.
- **P3-06**: capacity race (forked reservations for the
  last slot place); multi-station release creates exactly
  one ticket per `(order_id, station)` across job re-runs;
  downtime catch-up flags late releases; reschedule
  atomicity (failed reschedule keeps original);
  cancellation frees capacity; post-release cancellation
  requires manager; delivery lifecycle transitions with
  failed-delivery re-dispatch; zone fee snapshot survives
  later zone edits.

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

## 11. Operating-policy decisions (approved by MH, 2026-12-21)

MH approved and froze this design at commit `be93273` on
2026-12-21, with the operating defaults below (ADR-0012).
All values are tenant-configurable settings, not
hard-coded:

1. **Strict mode** — permissive inventory default (shortage
   records), strict opt-in per branch.
2. **Waste/write-off thresholds** — BDT 500 operational
   waste threshold; BDT 5,000 manager write-off ceiling.
3. **Independent count review** — required above BDT 1,000
   **or** 2% absolute variance, whichever triggers first;
   counter ≠ approver above the trigger.
4. **Reference cost** — weighted-average with historical
   period snapshots (section 6).
5. **Refund approval** — BDT 2,000 **cumulative** manager
   ceiling for related refunds; owner above it.
6. **Slot capacity** — 8 scheduled orders per 30-minute
   branch slot; **30-minute preparation lead time**; free
   cancellation before kitchen release; no cancellation
   fee.
7. **Over-receipt tolerance** — 0%.
8. **Food-cost denominator** — net food sales excluding
   VAT, service and delivery (section 6.1).
9. **Recipe tooling** — recipe cloning included in P3-01;
   bulk import deferred.
10. **Permissions** — per section 10.4 as decided:
    accountant read-only (inventory, purchasing, food-cost
    reports); kitchen and cashier counting allowed without
    adjustment approval; kitchen and cashier waste
    recording within thresholds; cashier stock availability
    visibility without purchase costs; cashier purchasing
    receipts disabled by default, owner-configurable; no
    cashier refund or inventory adjustment approval.

Risks:

- **Data-entry burden**: recipes for the full menu are the
  long pole; mitigated by recipe cloning in P3-01 (bulk
  import deferred by MH's decision, ADR-0012).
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

## Appendix A — Hand-calculated financial fixtures

These fixtures are normative: implementation tests must
reproduce these exact paisa figures.

### Fixture A — Cumulative proportional rounding

Batch: 10 kg rice received for ৳4,500.00.
`batch_quantity_milli = 10,000,000` (10,000 g × 1,000),
`batch_value_paisa = 450,000`.

Allocations: 333 g, then 333 g, then 9,334 g.

- After 333 g: cumulative = round(333,000 × 450,000 /
  10,000,000) = round(14,985.0) = **14,985 paisa**.
- After 666 g: cumulative = round(666,000 × 450,000 /
  10,000,000) = round(29,970.0) = **29,970**; second
  allocation = 29,970 − 14,985 = **14,985 paisa**.
- After 10,000 g: cumulative = **450,000**; third
  allocation = 450,000 − 29,970 = **420,030 paisa**.
- Σ = 450,000 exactly. A naive per-allocation rounding of
  333 g at 45 paisa/g gives the same here; the drift case
  is Fixture B.

### Fixture B — Rounding drift avoided

Batch: 3 pcs saffron vials for ৳100.00
(`batch_value_paisa = 10,000`, quantity 3,000 milli-pcs).
Allocations of 1 pc three times:

- Cumulative after 1: round(1,000 × 10,000 / 3,000) =
  round(3,333.33) = **3,333**.
- After 2: round(6,666.67) = **6,667** → second = **3,334**.
- After 3: **10,000** → third = **3,333**.
- Σ = 10,000 exactly (naive per-unit rounding gives
  3,333 × 3 = 9,999 — one paisa lost).

### Fixture C — Food-cost period

One branch, one business date. Sales: 100 biryanis at
৳300 food subtotal = ৳30,000; discounts ৳1,500; one
refunded biryani (food share ৳300, refunded same date);
VAT/service/delivery excluded. Net food sales =
30,000 − 1,500 − 300 = **৳28,200**.

Recipe (per biryani): rice 250 g, chicken 150 g, oil
20 ml, wastage 2% on rice. Reference costs: rice
৳45/kg (4.5 paisa/g), chicken ৳220/kg (22 paisa/g), oil
৳180/L (18 paisa/ml). Theoretical per biryani (exact,
unrounded) = 250×1.02×4.5 + 150×22 + 20×18 =
1,147.5 + 3,300 + 360 = **4,807.5 paisa**.

Theoretical cost is aggregated **before** final rounding:
per biryani 1,147.5 + 3,300 + 360 = 4,807.5 paisa;
× 100 served = **480,750 paisa = ৳4,807.50** (rounding
per item first would overstate it as ৳4,808.00).

Actual allocations: rice FEFO from batches at 4.6
paisa/g → 25,500 g × 4.6 = 117,300 paisa; chicken
15,000 g × 22 = 330,000; oil 2,000 ml × 18 = 36,000.
Deduction actual = **৳4,833.00**. Waste ৳120, spoilage
৳45. Actual cost = 4,833 + 120 + 45 = **৳4,998.00**.
Food-cost % = 4,998 / 28,200 = **17.72%**.
Theoretical % = 4,807.50 / 28,200 = **17.05%**.
Variance = 4,998 − 4,807.50 = **৳190.50** = price
variance **৳25.50** (rice 4.6 vs reference 4.5:
25,500 g × 0.1 paisa = 2,550 paisa) + usage/waste
variance ৳165.00 (waste 120 + spoilage 45).

Rice dataset (reference cost must agree with closing
inventory): opening batch 20 kg @ ৳46/kg = ৳920.00;
purchases batch P1 10 kg @ ৳46/kg = ৳460.00 and batch P2
40 kg @ ৳44.95/kg = ৳1,798.00 (purchases total ৳2,258.00).
FEFO consumption: deductions 25.5 kg = 20 kg opening +
5.5 kg P1 = ৳1,173.00; waste 2 kg from P1 = ৳92.00;
approved count adjustment −0.5 kg from P1 = −৳23.00,
applied **exactly once**. Closing: P1 2 kg (৳92.00) + P2
40 kg (৳1,798.00) = 42 kg, **৳1,890.00**. Weighted-average
closing cost = 1,890 / 42 kg = ৳45/kg = 4.5 paisa/g —
exactly the reference cost used above. Chicken and oil
batches are all at their reference prices, so their
weighted averages agree trivially. Identity check:
920 + 2,258 − 1,173 − 92 − 23 = **1,890** ✓. The identity
— opening + purchases − returns − actual ± count
adjustments = closing — must hold to the paisa in tests,
per ingredient and in total.

### Fixture D — Refund limits (payment + allocation)

Payment P = ৳1,000 allocated: invoice A ৳600, invoice B
৳400. Refund 1: ৳500 against A → allowed (A: 500 ≤ 600;
P: 500 ≤ 1,000). Refund 2: ৳200 against A → **rejected**
(allocation-level: 500 + 200 > 600) although payment-level
headroom exists. Refund 3: ৳400 against B → allowed
(P cumulative 900 ≤ 1,000). Refund 4: ৳150 against B →
**rejected** (B: 400 + 150 > 400; also P: 900 + 150 >
1,000). After refunds 1+3, invoices A and B remain
settled (balance 0, statuses partially_refunded/refunded);
net collections = 1,000 − 900 = **৳100**; outstanding =
**৳0**.

### Fixture E — Overflow bound

Maximum fixture: batch 10,000 kg (10,000,000,000 milli-g)
at unit cost 900,000,000 micro-paisa/g (৳9,000/kg
saffron-grade). The milli × micro product is
10^10 × 9×10^8 = 9×10^18, at the edge of signed 64-bit
(9.22×10^18); cumulative products in reports exceed it.
All valuation paths therefore use arbitrary-precision
integers (section 1.2); the test asserts exact paisa at
10,000 kg × ৳9,000/kg = ৳90,000,000.00 =
9,000,000,000 paisa. Fixture E is retained as the
near-boundary case.

### Fixture E2 — Genuine 64-bit overflow

Batch 11,000 kg (11,000,000,000 milli-g) at
900,000,000 micro-paisa/g (৳9,000/kg). Intermediate
product = 11×10^9 × 9×10^8 = **9.9 × 10^18**, which
genuinely exceeds native signed 64-bit range
(9.22 × 10^18) — a 64-bit implementation overflows or
wraps here. Expected result with arbitrary-precision
arithmetic: 11,000 × ৳9,000 = ৳99,000,000.00 =
**9,900,000,000 paisa**.

### Fixture F — Transfer preserving batch identity

Branch Main holds rice batch B1: 10 kg @ ৳44/kg (expiry
2027-01-10) and B2: 10 kg @ ৳46/kg (expiry 2027-02-01).
Transfer 12 kg to Banani. FEFO allocations: B1 10 kg
(৳440.00) + B2 2 kg (৳92.00). Destination batches: B1′
10 kg @ ৳44/kg expiry 2027-01-10 (source B1), B2′ 2 kg @
৳46/kg expiry 2027-02-01 (source B2). No blended ৳45.33
batch exists. In-transit value before receipt: ৳532.00.
