# Dinevara Phase 3 — Proposed Implementation Plan

Status: **proposal for MH's review — not started.** Phase 3
begins only on MH's explicit approval, after the v1 stack
merges on green CI. Scope follows the specification
(`docs/SPECIFICATION.md`, Phase 3 — Inventory and advanced
operations).

Exit criteria (spec): food-cost % report real; stock
reconciles; advanced billing depth live.

## Working method (unchanged from v1)

Spec-and-audit-first; one vertical slice per PR; small
reviewable PRs; independent review before each acceptance;
local verification (PostgreSQL + SQLite, Redis, Reverb,
Playwright) with inspected evidence while CI is unavailable,
CI green before merge once Actions returns; integer paisa;
tenant isolation never bypassed; additive migrations;
`docs/CURRENT-STATE.md` updated every task.

## Proposed slices, in dependency order

### P3-01 Ingredients & recipes (depends P1-01)

- Ingredient catalog with units (kg/g, litre/ml, pcs) and
  unit conversion; tenant-scoped, bilingual names
- Recipe editor per product/variant: ingredient quantities,
  wastage %, cost snapshot per recipe version
- Variant deductions: modifier/variant choices adjust the
  recipe (e.g. extra egg, no onion)
- Acceptance evidence: recipe cost calculation tests
  (integer paisa, rounding rules documented), editor E2E

### P3-02 Stock engine (depends P3-01, P1-03)

- Batches with FEFO (first-expiry-first-out) consumption;
  every change is a `stock_movements` row (spec 8.7)
- Deduction on fulfilment completion (served); void before
  serve deducts nothing; waste after serve is its own
  movement
- Stock never goes negative silently: clamp + variance
  movement + low-stock alert; configurable strict mode
- Counts and variance workflow; batch quantities derived
  and reconcilable
- Acceptance evidence: forked PostgreSQL concurrency tests
  for simultaneous deductions; reconciliation report test

### P3-03 Suppliers & purchases (depends P3-02)

- Supplier directory; purchase orders, goods receipt,
  stock-in creating batches with expiry dates
- Price history per ingredient/supplier; purchase cost
  feeds recipe costing
- Acceptance evidence: PO → receipt → batch → deduction
  end-to-end test; price-history report

### P3-04 Advanced billing (depends P1-05/06)

- Refund/void depth: approval thresholds by role (spec
  section 10), partial-refund polish, void reason codes
  with audit trail
- Multi-payment polish: split tenders across methods on
  one invoice, refundable credit for overpayment
- Unpaid tracking: aged receivables view per customer/
  session with follow-up states
- Acceptance evidence: financial reconciliation tests
  (allocations − reversals = invoice totals), role-matrix
  authorization tests in the round-3/4 style

### P3-05 Staff operations (depends P0-04)

- Shifts and attendance (clock-in/out tied to memberships),
  per-staff sales attribution
- Exports: staff sales, attendance, payroll-ready CSV with
  the existing CSV-sanitization rules
- Acceptance evidence: shift overlap rules, export
  reconciliation against reports

### P3-06 Delivery depth (depends P2C-02)

- Scheduled orders (future pickup/delivery slots) with
  capacity rules; delivery status lifecycle (assigned,
  picked up, delivered, failed) on the staff board
- Zone refinements: per-zone time windows and fees already
  in place from P2C-02; rider assignment kept manual in v1
  of this slice
- Acceptance evidence: scheduled-order cutoff tests,
  tracking-page status transparency tests

## Cross-cutting (each slice)

- Filament admin screens branch-scoped like P2C-02/04
  resources; authorization via `RolePermissions` + policies
- Reports extended only where a slice needs them (food-cost
  % lands with P3-02/P3-03 data)
- Bilingual EN/BN labels; responsive staff UI at 44px
  targets; Playwright visual assertions per new screen
- Audit section per slice appended to a Phase 3 audit doc;
  acceptance matrix extended, never rewritten silently

## Explicitly out of scope for Phase 3

- AI features (Phase 4: gateway/evals, insights, menu
  engineering, RAG)
- Commercial SaaS hardening (Phase 5: onboarding wizard,
  subscriptions/billing, custom domains)
- Real payment-gateway charging unless MH separately
  approves a provider (recorded methods remain)
- Public deployment and hosting purchases (separate
  release decision, see `docs/V1-RELEASE-READINESS.md`)

## Suggested sequencing for MH's approval

1. P3-01 → P3-02 → P3-03 (inventory spine; unlocks the
   food-cost exit criterion)
2. P3-04 (billing depth on the accepted v1 money core)
3. P3-05, P3-06 (operations depth, independent of each
   other)

Each slice ships as its own PR chain with a corrective
review loop like Phase 2C, and Phase 3 closes with a
consolidated audit against the exit criteria above.
