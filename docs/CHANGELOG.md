# Changelog

## 2027-01-01 — PR #56 residual: backdated clock-in before a recorded session (no merge)

- A clock-in opens an open-ended interval, so clocking in
  backdated before a recorded session overlapped it until
  some later clock-out. It is now rejected like clocking in
  inside it: any recorded session ending after the clock-in,
  or a partial session with no recorded end, blocks it;
  touching a recorded end remains allowed. Historical
  sessions before recorded ones belong to the
  correction/adjustment flow.
- Sibling: a directly recorded partial-open session before
  a closed interval still cannot clock out across into it
  (touching its start allowed), and the closing-interval
  overlap check covers end-less partial sessions too.
- Red-first on PostgreSQL: the backdated-before clock-in
  was accepted before the fix and is rejected after, with
  no session or clock event written.
- Local evidence: PostgreSQL 558 passed / 3,422 assertions;
  SQLite 479 passed / 2,962 assertions, 79 skipped
  (479 + 79 = 558); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #56 corrective: attendance overlap + staff clock key identity (no merge)

- Attendance sessions cannot overlap a closed session: a
  backdated clock-in inside a recorded interval is rejected,
  and clocking out across into a later recorded interval is
  rejected with the session left open; touching boundaries
  remain allowed.
- One tenant staff idempotency key names one operation across
  shift create, clock-in and clock-out. The canonical staff
  identity advisory gate is taken before membership/shift/
  session locks, and the key is checked against shifts, both
  attendance key columns and clock events — reusing a shift
  key to clock in or the clock-in key to clock out conflicts
  cleanly instead of minting a second identity or failing on
  the clock-events unique index. Same-key rivals for different
  members serialise on the gate and replay/conflict from the
  committed winner; authorisation precedes replay and is
  rechecked under lock; direct/orphan unique-key squats reread
  after rollback and replay/conflict after reauthorising.
- Red-first: overlap and cross-operation key tests failed
  before, and the genuine PostgreSQL same-key race (holder
  gate, `pg_blocking_pids`) showed workers unblocked before;
  all pass after.
- Local evidence: PostgreSQL 558 passed / 3,419 assertions;
  SQLite 479 passed / 2,959 assertions, 79 skipped
  (479 + 79 = 558); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — P3-05a staff shifts + attendance core (no merge)

- New Staff module (plan section 9): planned `shifts`,
  `attendance_sessions` (one clock-in/out pair) and
  immutable `clock_events`, migration 000041 with a partial
  unique index enforcing one open session per membership in
  the database and an append-only trigger on clock events.
- `staff.shifts.manage` (owner/manager) schedules and
  cancels shifts; same-member overlap is rejected under the
  membership-row lock, cancelling frees the slot and is
  refused once attendance exists. Shifts belong to the
  business date of their planned start, so overnight shifts
  and after-midnight clock-outs stay on one business date.
- Self clock-in/out for any active member, tenant-scoped
  idempotency keys with payload hashes, authorisation
  before replay, fresh actor rechecked under lock.
- Corrections/adjustments, staff sales attribution and
  payroll exports remain later P3-05 slices.
- Red-first: 3 failed before, pass after; genuine
  PostgreSQL races prove one open session and one shift
  under concurrency; rollback refuses with evidence.
- Local evidence: PostgreSQL 555 passed / 3,396 assertions
  (first full run 1 failure, name lost to truncation;
  identical rerun green); SQLite 477 passed / 2,941
  assertions, 78 skipped (477 + 78 = 555); Pint and
  Larastan clean; security audit passed with only the
  MH-approved OpenSpout exception.

## 2027-01-01 — PR #55 residual: no pre-gate settlement replay (no merge)

- `settleInvoiceMultiTender` dropped its pre-gate replay
  shortcut: a same-key retry now takes the billing identity
  gate first and reads the committed winner back only after
  the fresh-actor recheck under the gate, so an actor
  suspended while the retry queued behind a same-key rival
  cannot receive the settlement readback.
- Sibling sweep: payment, credit, refund, follow-up and
  `collectCashForOrder` already replay only inside the
  gate/locks or on the post-gate error path; multi-tender
  was the only pre-gate replay.
- Red-first: a genuine PostgreSQL race (holder advisory
  gate, `pg_blocking_pids` queue proof, cashier suspended
  while queued) returned the winner unblocked before the
  fix and is denied after it.
- Local evidence: PostgreSQL 550 passed / 3,344 assertions;
  SQLite 473 passed / 2,898 assertions, 77 skipped
  (473 + 77 = 550); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #55 residual: billing identity gate, no key squatting (no merge)

- One tenant billing idempotency key names one operation
  across payment, credit, multi-tender settlement, refund
  and outstanding follow-up. Every external entry point
  takes a canonical identity advisory gate before any
  cash-session/invoice/payment lock and holds it to commit,
  so a same-key winner still in flight — including a
  non-cash settlement that never touches this branch's
  drawer, letting a register close commit ahead of it — is
  waited out and replayed/conflicted from the committed
  identity instead of a one-shot reread on the cash error,
  which cannot see an uncommitted winner.
- Under the gate the exact key is checked against every
  sibling billing table plus payment allocations: a direct
  payment or credit grant cannot squat a settlement key,
  and settlement/refund/follow-up cannot reuse each
  other's. Reserved `internal:` / `:tender:N` keys are
  refused by refund, follow-up and `collectCashForOrder`
  too; a collect replay validates branch, cash method and
  full allocation to this order's invoices instead of
  returning a squatted payment's amount.
- Red-first: the sequential squat test and genuine
  PostgreSQL races (`pg_blocking_pids` queue proof —
  non-cash winner + register close + cash loser, and a
  direct-payment squat racing settlement) failed before
  the fix and pass after.
- Local evidence: PostgreSQL 549 passed / 3,338 assertions;
  SQLite 473 passed / 2,898 assertions, 76 skipped
  (473 + 76 = 549); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #55 residual: concurrent replay survives register close timing (no merge)

- A same-key cash retry queued on the cash-session row
  behind the winner settlement and a register close reached
  the session check only after the winner committed and the
  session closed, and lost the replay to a "no open session"
  error. Multi-tender settlement, direct cash payment and
  `collectCashForOrder` now recheck the settlement/payment
  identity on that cash error and replay/conflict from the
  winner; with no identity the cash error stands unchanged.
- Red-first: a genuine PostgreSQL race (holder invoice
  lock, `pg_blocking_pids` queue proof — winner, close,
  retry) failed with the cash error before the fix and
  replays the winner after; a different payload queued the
  same way receives the identity conflict, and the direct
  cash payment sibling replays its winner payment.
- Local evidence: PostgreSQL 547 passed / 3,295 assertions;
  SQLite 472 passed / 2,869 assertions, 75 skipped
  (472 + 75 = 547); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #55 corrective: settlement identity, alias replay, drawer overflow, QR disposition (no merge)

- Migration 000040: append-only `multi_tender_settlements`
  identity row (canonical payload hash + exact payment/credit
  row ids, actor attribution, PG trigger, rollback refusal).
  Equivalent tender aliases/order replay the original;
  subset or different payloads conflict; derived keys are a
  reserved internal namespace direct payment/credit callers
  cannot squat, and identity-less derived rows never adopt.
- Direct payment replay is bound to its payload; allocations
  are positive checked arithmetic.
- Settlement applied/change and drawer expected/variance are
  exact signed-64 bcmath — overflow rejects, never float;
  negative cash float/movement/count inputs reject.
- QR is a channel, not a tender: `qr`/`bangla_qr` rejects
  with instruction to record the underlying provider payment
  and reference.
- Migration 000039 rollback keeps the shared append-only
  guard function while 000040's trigger depends on it.
- Red-first: alias/subset, overflow and direct-payload tests
  failed before the fix.
- Local evidence: PostgreSQL 546 passed / 3,275 assertions;
  SQLite 472 passed / 2,869 assertions, 74 skipped
  (472 + 74 = 546); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — P3-04c multi-tender settlement (no merge)

- `settleInvoiceMultiTender` settles one invoice with several
  tenders (cash + bkash/nagad/card/bank + customer credit) in
  one all-or-nothing transaction (plan 7 multi-payment polish).
- Per-tender change rules: cash change only; non-cash exact
  with a required, settlement-unique transaction reference;
  credit is a ledger application, never a minted payment.
  Partial settlement allowed; applied sum never exceeds the
  collectible balance.
- `billing.charge` authorises before replay; credit tenders
  additionally need `billing.credits.manage`. Derived
  per-tender idempotency keys: replay returns originals,
  payload conflict changes nothing.
- Red-first: 2 new tests failed (undefined method) before the
  trait; genuine PostgreSQL races prove competing settlements
  serialise and same-key retries settle once.
- Local evidence: PostgreSQL 542 passed / 3,239 assertions;
  SQLite 468 passed / 2,833 assertions, 74 skipped
  (468 + 74 = 542); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #54 residual corrective: unknown recipient, loyalty delta (no merge)

- Overpayment credit grant now refuses a mixed allocation
  where any allocated invoice's customer is unknown; nulls
  are no longer filtered out before the sole-recipient check,
  so a known customer cannot absorb an unknown guest's
  unallocated remainder.
- Loyalty earn reconciles to the cumulative collected-cash
  target by delta: an invoice settled by credit/write-off,
  reopened by reversal (or refund + reversal) and resettled
  with more cash collected tops up via `earn_adjustment` at
  the snapshotted award rate; replay is a no-op and refund
  reconciliation counts earn + adjustments.
- Red-first: 3 new tests failed before the fix (mixed
  unknown recipient granted; earn stuck at 6 instead of 10).
- Local evidence: PostgreSQL 539 passed / 3,183 assertions;
  SQLite 466 passed / 2,787 assertions, 73 skipped
  (466 + 73 = 539); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #54 CI reports corrective: canonical ReportsService path (no merge)

- Root cause: the updated `ReportsService` was uploaded to
  `app/Modules/Platform/Services/ReportsService.php`, so CI
  still autoloaded the pre-credit service from
  `app/Modules/Platform/ReportsService.php` and failed on
  undefined `credit_applied_minor`. Parent uploads the local
  file to `app/Modules/Platform/` and deletes the wrong-path
  duplicate from the PR branch.
- Dashboard/financial credit-applied and written-off
  settlement components are integer-cast with shared zero
  defaults. Regression coverage pins the dashboard keys,
  financial properties, dashboard/financial UI labels and
  financial CSV columns.
- Local evidence: PostgreSQL 536 passed / 3,167 assertions;
  SQLite 463 passed / 2,772 assertions, 73 skipped
  (463 + 73 = 536); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2027-01-01 — PR #54 corrective: lock hierarchy, cash/credit separation, grant recipient, rollback guards (no merge)

- Credit/follow-up actions take the canonical hierarchy
  (payment -> invoices -> orders -> branch -> customer ->
  ledger row); sibling-invoice credit/grant/write-off versus
  payment races no longer deadlock on PostgreSQL.
- `paid_minor_cache` is collected cash only. Credit applied
  and written off are separate settlement components in
  invoice/order/report/receipt/tracking surfaces; loyalty
  earns on collected cash when credit/write-off completes
  settlement.
- Overpayment credit grants bind to the sole customer behind
  the source payment's allocated invoices.
- `voidInvoice`/reports tolerate migration 000039 rollback;
  000039 down/up are repeat-safe with tables absent/present.

## 2026-12-31 — P3-04b customer credit ledger, outstanding follow-ups and write-off (no merge)

- Migration 000039: append-only `credit_ledger_entries`
  and `outstanding_followups` (Eloquent guards plus
  PostgreSQL update/delete triggers); rollback refuses
  while any evidence exists. Actor ids are historical
  attribution with no foreign key.
- Customer credit (plan 7): balance always derived from
  entries. Grants are credit notes or overpayments capped
  at the source payment's unallocated remainder net of
  prior grants; application settles that customer's own
  invoice balance/paid caches without minting a payment;
  grant/application reversal is a new entry, partial,
  irreversible, and a grant reversal cannot take the
  balance below zero. `billing.credits.manage`
  owner/manager, branch-pinned, fresh-actor checked before
  replay; tenant idempotency keys with payload hashes.
- Outstanding: aged per-branch list with buckets and
  derived open/reminded state; reminders cashier-and-above
  (`billing.outstanding.manage`); write-off owner-only
  (`billing.writeoff`), capped at the collectible balance,
  no longer collectible afterwards, invoice status
  `written_off` at zero balance; owner reversal reopens
  exactly the reversed part. Void refuses invoices with
  credit/write-off history.
- Genuine PostgreSQL races (`pg_blocking_pids` proof):
  competing credit applications — exactly one lands;
  owner write-off racing collection — exactly one settles.
- Local evidence: PostgreSQL 534 passed / 3,117 assertions;
  SQLite 462 passed / 2,733 assertions, 72 skipped
  (462 + 72 = 534); Pint and Larastan clean; security audit
  passed with only the MH-approved OpenSpout exception.

## 2026-12-31 — PR #53 corrective: refund payment authorisation, lock order, approver attribution (no merge)

- `payRefund()` takes an explicit actor with the new
  `billing.refunds.pay` ability (owner/manager/cashier).
  The fresh membership row is checked against the refund's
  tenant/branch before locking and again under the locks;
  waiter, other-branch, cross-tenant, suspended/stale
  actors and a mismatched ambient tenant context fail
  closed. The payer is recorded in
  `paid_by_membership_id` (migration 000038) and in the
  `refund.paid` outbox payload; refund outbox events now
  carry the refund tenant explicitly.
- Canonical refund lock order: cash session (cash only) ->
  payment -> invoice -> refund -> orders. Request locks
  payment -> invoice and approve/reject lock payment ->
  invoice -> refund, matching cash payment/close taking the
  cash session first. A genuine PostgreSQL race (payment-row
  holder, `pg_blocking_pids` contention) proves a duplicate
  approval racing payment serialises without deadlock; the
  refund is paid exactly once.
- Migration 000038 drops the v1
  `approved_by_membership_id` nullOnDelete foreign key
  (migration 000011): approver attribution is historical,
  so deleting a membership no longer nulls who approved a
  refund. Rollback refuses while new evidence exists or an
  approver id is orphaned; otherwise it restores the v1 FK.
- Local evidence: PostgreSQL 529 passed / 3,062 assertions;
  SQLite 458 passed / 2,687 assertions with 71
  PostgreSQL-only skipped; Pint clean on changed files;
  Larastan clean; security audit passed with only the
  MH-approved OpenSpout exception (expires after
  2027-01-14).

## 2026-12-31 — PR #53 corrective: shared billing/order test worlds (no merge)

- `orderWorld()` and `billingWorld()` moved from
  `tests/Feature/Ordering/OrderTest.php` /
  `tests/Feature/Billing/BillingTest.php` into
  `tests/Pest.php`. Helpers defined in another test file are
  only available when Pest loads that file first, so the
  legacy `tests/Feature/Billing/ConcurrencyTest.php` (and
  its ConcurrentPayment/ConcurrentIssuance siblings) failed
  standalone with "Call to undefined function
  billingWorld()".
- The billingWorld cashier and the legacy/POS manager
  actors use unique emails per world: committed
  genuine-concurrency worlds delete only the tenant, leaving
  the actor user row behind, so fixed actor emails could
  collide on the next world in the same run.
- No application code changed.

## 2026-12-31 — P3-04a refund approval depth (no merge)

- Refund requests now carry an explicit actor:
  `billing.refunds.request` (owner/manager/cashier) creates
  the request and `billing.refunds.approve` (owner/manager)
  approves or rejects it, tenant/branch checked on the
  fresh membership row before any idempotency replay.
  Cashiers never approve. Migration 000038 adds requester,
  approval-time and rejection evidence plus the idempotency
  payload hash to the v1 refund rows (same key + different
  payload conflicts); rollback refuses while that evidence
  exists.
- Both refund limits are enforced on locked payment ->
  invoice rows: payment-level and allocation-level
  (Fixture D exact), with requests reserving against both.
  Manager approval is capped at the cumulative BDT 2,000
  ceiling across related approved + paid refunds (same
  payment or invoice), tenant-configurable via
  `billing.refund_manager_ceiling_minor`; the owner
  approves above it. Rejection is terminal and frees the
  reservation; approval and payment revalidate both caps
  so legacy over-cap refunds cannot proceed. Settled
  invoices stay settled after refund.
- Genuine PostgreSQL races (pg_blocking_pids contention):
  competing requests exactly one reserves, same-key
  retries create one refund, concurrent manager approvals
  cannot split past the cumulative ceiling.
- Local evidence: PostgreSQL 526 passed / 3,039 assertions;
  SQLite 456 passed / 2,670 assertions with 70 PostgreSQL-only
  skipped; Pint clean on changed PHP/test files; Larastan
  clean across 195 files; security audit passed with only
  the existing MH-approved OpenSpout exception.

## 2026-12-31 — PR #52 corrective: serializable close capture, cumulative refund allocation (no merge)

- Period close captures in one serializable PostgreSQL
  transaction with bounded retry on serialization failure
  (a concurrent close that won returns its snapshot set).
  The coverage report, movement rows, ingredient set and
  reference costs read one snapshot, so a late correction
  committing mid-close cannot tear the capture across the
  period-close marker and the cost snapshots. Proven by a
  genuine PG race that pauses the close inside its marker
  insert while a price-history correction effective in the
  closing period commits.
- Refunded-item allocated cost is cumulative per item as
  exact bcmath fractions over every earlier refund; a
  period reports rounded cumulative at period end minus
  rounded cumulative before the period. Split shares
  refunded in different periods and partial refunds of one
  invoice now sum to the deduction exactly (501 paisa
  allocates 251 + 250, never 251 + 251), with no sub-paisa
  truncation. Unknown-cost items still allocate null,
  never zero, while known items on the same refund keep
  accumulating toward later periods.

## 2026-12-31 — PR #52 corrective: split refunds, close marker, actual % (no merge)

- Refunded-item allocated cost no longer double-counts
  across even-split shares: each item's deduction cost is
  allocated across every live invoice covering the item by
  ex-VAT line food revenue, then the refund takes its
  food-share proportion of that invoice's part. Refunding
  one of two shares allocates half the deduction, both
  shares exactly the whole. A refunded item with no
  deduction, no recipe or unknown cost allocates null,
  never zero.
- Period close captures an append-only
  `food_cost_period_closes` marker in the same transaction
  as the cost-snapshot set (migration 000037, model and
  database triggers). The marker is what makes a period
  closed: a period with no ingredients closes with an
  empty snapshot set and cannot be recaptured later, while
  snapshot rows without a marker are a partial capture —
  the report flags `incomplete_period_close`, does not use
  the snapshots, and close refuses. Rollback refuses while
  marker or snapshot evidence exists.
- A served item without a deduction suppresses the actual
  food-cost percentage (as no-recipe already did): ledger
  actual cost understates consumption, so presenting the
  percentage would report missing cost as a real rate.


## 2026-12-31 — PR #52 corrective: VAT denominator, refund boundary, period close (no merge)

- Net food sales now follow each invoice's VAT policy
  snapshot. Exclusive VAT was never in the food subtotal;
  inclusive VAT is allocated between discounted food and
  service charge (largest remainder) and the food share is
  excluded as `inclusive_vat_excluded_paisa`, so
  mixed-policy invoices and every split share reconcile to
  their own issued total. Refunded food share and
  no-recipe revenue use the same ex-VAT food net.
- Refund attribution uses the exact half-open period
  instants at the branch cutoff: paid 03:59:59 belongs to
  the prior business date, 04:00:00 to the next.
  Cumulative per-invoice allocation is capped at the
  invoice total; deduction, served-without-deduction,
  unresolved-shortage and price-history boundaries use the
  same instants, and `BusinessDate` honours cutoff seconds.
- Period close refuses an unended business date and
  incomplete cost coverage (no-recipe,
  served-without-deduction, missing reference, unknown-cost
  movements, incomplete closing cost, reconciliation
  mismatch) instead of freezing a null or soon-stale
  reference cost; supplying the missing as-of cost basis
  makes the period closable.

## 2026-12-31 — OpenSpout exception applied (PR #52, no merge)

- MH approved the exact, time-limited exception for
  PKSA-ksz1-8djv-qfc9 / GHSA-2fvc-2hc6-3v92.
  `composer.json` `config.audit.ignore` lists exactly that
  one advisory; locked openspout/openspout stays 4.33.2,
  composer.lock unchanged.
- `scripts/security-audit.sh` enforces the exception
  fail-closed in CI: it expires after 2027-01-14 (14 days),
  the ignore list must be exactly that advisory, the locked
  openspout version must be exactly 4.33.2, and any other
  advisory (ignored or not) fails the job. All three
  negative paths verified locally; `composer audit
  --locked` exits 0 reporting only the one ignored advisory.
- Before expiry: update as soon as a fixed 4.33.x backport
  or a Filament release allowing a fixed 5.x lands and
  remove the ignore, or renew only with fresh explicit MH
  approval. Adding any untrusted ODS/XLSX import voids the
  exception until re-reviewed.

## 2026-12-31 — OpenSpout advisory blocker (PR #52, no merge)

- New advisory PKSA-ksz1-8djv-qfc9 / GHSA-2fvc-2hc6-3v92
  (medium, no CVE, reported 2026-12-31): XLSX reader
  quadratic time on number formats with unclosed brackets;
  affected `>=3.4.0,<=4.33.2` and `>=5.0.0,<=5.20.2`.
- Locked openspout/openspout 4.33.2 is already the latest
  4.x release (transitive via filament/actions `^4.23`);
  `composer update openspout/openspout` cannot resolve —
  no fixed stable release exists yet on either line. The
  upstream fix branch `dev-xlsx-number-format-brackets`
  is 5.x-based and was not aliased as 4.33.x.
- `composer audit --locked` fails with exactly this one
  advisory, zero ignored. No exception applied: an exact
  time-limited ignore requires MH approval (precedent
  2026-12-25). Exposure: no OpenSpout/import usage in app
  code; Filament uses OpenSpout writer-only, so the
  reader path is not reachable as inspected. Update and
  re-audit as soon as a fixed compatible release lands.

## 2026-12-31 — Food-cost milestone gate (plan 6, no merge)

- `FoodCostReportService` (Reports module): branch +
  business-date-range food-cost report from issued
  invoices and the append-only stock ledger. Net food
  sales exclude VAT/service/delivery; paid refunds reduce
  sales on their refund business date by their proportional
  food share (cumulative per invoice, so a full refund
  returns exactly the food net). Theoretical cost sums
  exact recipe quantities (wastage basis points and
  versioned modifier effects) before one final rounding;
  actual cost is deduction + shortage-resolution + waste +
  spoilage (expiry write-offs itemised once) + valuation
  adjustments. Price/usage variance split reconciles to
  the paisa; unresolved shortages are a separate
  management estimate at reference cost.
- Reconciliation identity per ingredient and in total:
  opening + purchases + other receipts − supplier returns
  − actual cost − transfers out + transfers in ± approved
  count adjustments = closing, with in-transit stock
  itemised. Consumed supplier returns carry the full
  credit on the return line and a negative valuation
  expense; transfer-cancel rounding is consumption
  expense, never transfer income/loss; count adjustments
  never enter consumption cost.
- Coverage honesty: no-recipe items, missing reference
  costs and unknown-cost movements flag the report
  incomplete with null totals (never known zero), and
  percentages are not presented against zero or negative
  net food sales. Complimentary and allocated
  refunded-item costs are itemised.
- Migration 000037 `cost_snapshots`: period close
  (owner/manager; `reports.foodcost.view` also grants
  accountant read-only) snapshots every ingredient's
  weighted-average closing reference cost (price-history
  as-of fallback at zero closing stock) append-only at
  model and database level; concurrent closes produce
  exactly one set, closed periods read the snapshot, and
  populated rollback refuses.
- Fixture C acceptance test reproduces the plan figures
  exactly, including the rice identity. No UI or seeded
  demo screen in this slice.

## 2026-12-31 — PR #51 residual P1 (branch authorisation on reversals, no merge)

- `reverseSupplierCredit` now authorises against the
  entry's source branch, like every other purchasing
  action: a damaged grant belongs to its receipt's branch,
  a return grant to its return's branch, an application to
  its payable order's branch (a reversal resolves through
  the entry it reverses). A manager pinned to another
  branch can no longer reverse this branch's grants or
  applications, nor replay a reversal key to read the entry
  back — the check runs before the replay lookup. Entries
  with no resolvable source branch fail closed for
  branch-assigned actors; tenant-wide purchasing staff keep
  tenant-level authority. Sibling sweep: supplier
  create/activate are tenant-wide (suppliers have no
  branch); PO create/order/cancel, receipt, return and
  credit application already branch-check.

## 2026-12-31 — PR #51 corrective (Nila P1/P2, no merge)

- Payable is system-derived, never caller-declared:
  `applySupplierCredit` takes the purchase order itself;
  only an ordered/partially-received/received order is a
  payable and its amount is the immutable line-snapshot
  total (reference derived from the supplier invoice or PO
  id, source pinned to the order). Cumulative net
  applications cap at the derived payable and the
  outstanding credit; branch-assigned actors act only on
  their branch's orders; an order carrying net applied
  credit cannot be cancelled until the application
  reverses, and an exact replay still returns the original
  entry after such a cancellation.
- Actor attribution: every supplier credit ledger entry
  (damaged/return grant, application, reversal) records
  `actor_membership_id` as historical attribution with no
  foreign key (migration 000036; pre-000036 damaged grants
  keep null — their goods receipt carries it). Deleting
  the membership keeps the recorded ids.
- Key namespace: internal credit-grant idempotency keys
  moved under the reserved `internal:` prefix, and external
  callers cannot claim `internal:`, `damaged-credit:` or
  `supplier-return-credit:` (like `serve:`), so a squatted
  key cannot collide with a future grant insert and roll a
  receipt/return back.

## 2026-12-31 — P3-03b supplier returns & credit application/reversal (no merge)

- Supplier returns (plan 5.2): migration 000036 adds
  append-only `supplier_returns` (model + trigger guards,
  populated rollback refuses) and payable/reversal columns
  on `supplier_credit_ledger`. A return references one goods
  receipt line: on-hand stock leaves by a `return` movement,
  already-consumed quantity records a zero-quantity
  valuation-adjustment cost variance without touching
  consumed allocations, and stock that left by transfer or
  count variance rejects rather than posing as consumed.
  Credit is granted at the batch cumulative proportional
  value across partial returns; the physical movement
  carries the cumulative take cost and the variance absorbs
  any rounding paisa, so movement costs sum to the credit
  granted exactly.
- Credit application/reversal: application settles a
  purchase-order payable derived from its immutable line
  snapshots, cumulative net applications never exceed that
  payable or the outstanding credit, and reversal
  of a grant or application (partial allowed) is a new
  ledger entry — grant reversal cannot push the balance
  below zero, a reversal cannot itself be reversed, and the
  balance stays derivable from the ledger. The supplier row
  lock serialises every credit mutation.
- Genuine PostgreSQL races (pg_blocking_pids): competing and
  same-key returns, competing applications spending one
  balance, competing reversals over the remainder, and
  return-vs-waste on the last batch.

## 2026-12-31 — PR #50 residual P1s (no merge)

- PO-line trigger parent lock: the migration 000035 line
  guard read the parent PO status without locking, so a
  bulk line insert/delete could pass the draft check while
  ordering was in flight and commit into an ordered order.
  The trigger now locks the parent row first (ordering
  locks the same row), blocks, re-reads the committed
  status and rejects — proven with genuine PostgreSQL
  races (pg_blocking_pids) for both insert and delete.
  Lines of a cancelled-after-ordering PO are also no
  longer deletable (model + trigger); never-ordered
  cancelled paperwork still is.
- Immutable-evidence actor ids are historical attribution
  with no foreign key (PO created/ordered/cancelled,
  goods-receipt received-by; price-history goods_receipt_id
  likewise), like stock_movements: ON DELETE SET NULL
  would UPDATE immutable/append-only evidence and trip its
  guard trigger, making staff memberships undeletable.
  Deleting the membership now succeeds and the recorded
  ids stay as recorded.

## 2026-12-31 — PR #50 corrective (Nila P1/P2, no merge)

- Immutable PO snapshots enforced, not just documented:
  model guards plus migration 000035 database triggers
  (PostgreSQL + SQLite) refuse snapshot tampering and bulk
  writes — PO line tenant/order/ingredient/ordered
  quantity/unit price/line value never change, lines only
  join a draft order and their value must equal the
  snapshot arithmetic, PO identity is fixed and
  invoice/order/cancel evidence is write-once (the invoice
  still fills in once at first receipt), and goods
  receipts, receipt lines, the supplier credit ledger and
  purchase price history are append-only. Supplier
  name/contact/active stay editable; cumulative
  received/damaged quantities still move via receipts.
- Populated rollback of 000035 refuses while any goods
  receipt, credit-ledger or price-history row, purchase
  batch, or ever-ordered purchase order (including
  cancelled after ordering) exists: dropping the tables
  would destroy invoice/idempotency duplicate evidence and
  the credit balance while received batches/movements
  survive pointing at receipt ids a re-apply would reuse.
  Draft / never-ordered cancelled paperwork and suppliers
  alone roll back and re-apply cleanly.
- Draft creation replay returns the original draft after
  the supplier or an ingredient is deactivated — activity
  checks now run after the replay lookup, inside the
  transaction, like the manual-receipt rule. Ordering a
  draft re-checks ingredient activity as well as the
  supplier's.

## 2026-12-30 — PR #50 T3 test-isolation fix (no merge)

- Root-caused the recurring Phase2c CI flake ("Table T3
  already has an active session"): the shared-table loyalty
  test took `DiningTable::where(branch)->firstOrFail()` with
  no ORDER BY from a seeded floor where T3/T5 already have
  active sessions. PostgreSQL row order is unspecified, and
  full-suite heap churn (committed/deleted concurrency rows)
  intermittently returned occupied T3. Reproduced
  deterministically on PG by churning the free tables' row
  versions and forcing a seq scan (picked T3, active).
- The test now creates its own dedicated table. Sibling
  unordered table picks fixed the same way: Livewire-update
  T3 scoped to dhaka-darbar/main, POS T1 scoped to its
  branch and ordered, reservation waitlist pick ordered.
  Remaining table picks already use name + ORDER BY id or
  create their own table. Test-only; no app code changes.

## 2026-12-30 — P3-03a suppliers & purchases (plan 5)

- Migration 000035: `suppliers`, `purchase_orders` +
  `purchase_order_lines` (immutable unit-price snapshots,
  exact line values, cumulative accepted/damaged),
  `goods_receipts` + `goods_receipt_lines`,
  `supplier_credit_ledger`, append-only
  `purchase_price_history`.
- Draft → ordered (active supplier required) → partial
  receipts → received, status derived from cumulative
  accepted quantities; cancel only before any receipt.
  Accepted goods create batches at cumulative proportional
  value against the snapshot (partial receipts reconcile to
  the line value exactly); damaged goods never enter stock
  and grant supplier credit valued from the snapshot, and a
  replacement delivery fills the accepted quantity.
  Over-receipt beyond the tenant tolerance (default 0%)
  rejects the whole delivery unchanged.
- Duplicate prevention: tenant idempotency keys per action
  in the cross-action registry; (supplier, invoice) unique
  on purchase orders, partial receipts share the PO invoice.
  `purchasing.orders.manage` / `purchasing.view` added
  (owner/manager; accountant read-only). Returns and credit
  application follow in P3-03b; no UI yet.

## 2026-12-30 — PR #49 residual P1s (no merge)

- Transfer cancel value classification: the reversal
  `transfer_in` carries the originally allocated paisa, so
  transfers net to zero at tenant level (plan 4.5), while the
  source batch still returns to its cumulative valuation
  position. The rounding delta absorbed by intervening
  consumption is posted as a separate zero-quantity
  `valuation_adjustment` movement (consumption expense), not
  as phantom transfer income/loss; unknown-cost cancels post
  no adjustment.
- Migration 000034 rollback refuses while any transfer is
  approved or in transit: that stock is already deducted at
  the source and held only by the transfer tables, so
  dropping them would strand it. Receive or cancel first;
  requested/cancelled/received transfers roll back as before.

## 2026-12-30 — PR #49 corrective (Nila P1s, no merge)

- Transfer cancel restores the source batch's cumulative
  valuation position instead of subtracting the originally
  allocated paisa: intervening consumption can absorb the
  rounding an allocation skipped (or the reverse), and
  subtracting the original figure stranded that paisa in
  allocated value, misvaluing restored stock. The reversal
  movement carries the value actually returned; unknown-cost
  reversal stays null.
- Transfer receipt and cancel run paired
  excluding/including low-stock evaluations at one instant
  (all created destination batches excluded; restored
  quantity subtracted), so an expiry crossing at the
  destination/source during the receipt/reversal opens its
  alert instead of being masked by arriving/restored stock —
  genuine PG races, above-point close and exactly-on-point
  hold.
- Migration 000034 rollback works populated on SQLite:
  transfer tables drop first and FK enforcement defers to
  commit while the batch link columns rebuild; batches and
  ledger survive, re-apply verified. Concurrent
  receive-vs-cancel race: exactly one terminal outcome.

## 2026-12-30 — P3-02e branch transfers (plan 4.5)

- Migration 000034: `stock_transfers`, `stock_transfer_lines`,
  `stock_transfer_allocations` (unique per line+source batch),
  `stock_batches.source_batch_id` identity link and unique
  `transfer_allocation_id`.
- Request → approve (FEFO allocations per source batch,
  per-batch cost/expiry/allocated paisa preserved, never
  blended; `transfer_out` posted, in-transit valued at source
  costs, available at neither branch) → dispatch → receive
  (one destination batch per allocation at preserved value,
  `transfer_in` per batch; expired-in-transit received as
  expired). Cancel before receipt reverses exactly onto
  source batches. Fixture F exact (৳440 + ৳92 = ৳532 in
  transit, tenant net zero).
- Unknown-cost provenance survives transfers as null
  (`transfer_unknown_cost`), never known zero.
  `inventory.transfers.manage` owner/manager; per-step
  tenant idempotency; genuine PG races (approve-vs-waste,
  concurrent receives) with pg_blocking_pids proof.

## 2026-12-30 — PR #48 denied-outcome residual

- Separation-denied approval persists `outcome='denied'` on
  its idempotency registry key: a same-key retry replays the
  denial even after the trigger drops or a fresh attempt has
  approved; only a fresh attempt can approve. Sibling sweep
  confirmed count approval is the only claimed stock action
  committing a non-success outcome — all other claimed
  actions roll their claim back on failure, keys reusable.

## 2026-12-30 — PR #48 residuals

- Re-review outcome persisted on the idempotency registry
  (migration 000033): a same-key approval retry replays the
  re-review return even after the trigger drops; only a
  fresh attempt can approve the smaller figures.
- Unknown-cost consumption is null-valued everywhere:
  serve allocations/movements/deduction totals, waste,
  expiry write-off and shortage allocation no longer record
  known zero, and unknown write-off value requires the
  owner.

## 2026-12-30 — PR #48 corrective (stock counts review)

- Re-review acknowledgement: after approval returns a count
  for re-review with pinned figures, approval only proceeds
  with the exact `rereview_snapshot_hash` acknowledged;
  same-key retries and concurrent approvers who never saw
  the figures are returned again instead of approving.
- Unknown-cost provenance: positive variance with no cost
  basis creates a `count_variance_unknown_cost` batch with
  null movement/line values, excluded from the
  weighted-average basis (never known zero, never diluting
  known cost); consuming unknown-cost stock is
  unknown-valued and triggers separation.
- Count expiry crossings: low-stock evaluation runs at
  count open/submit/approve/reject, paired
  excluding/including the created batch at approval, so a
  clock-only expiry crossing during a count is recorded
  rather than masked by positive variance.
- FEFO by effective expiry instant (earlier of `expires_at`
  and end of `expiry_date`; expired first for physical
  count variance), fixing same-date expired/fresh ordering.

## 2026-12-30 — P3-02d stock counts (plan 4.4)

- Count sessions per branch + ingredient set
  (`stock_counts`/`stock_count_lines`, migration 000032):
  opening snapshots physical expected quantities (expired
  stock included) and the movement-ledger watermark under
  the ingredient gates; at most one in-flight count per
  branch+ingredient (`active_key` unique index). Trading
  never blocks: post-snapshot physical movements reconcile
  at submission (`expected_at_submit = snapshot +
  post-snapshot movements`, shortage demand excluded) and
  again at approval, where the counted quantity is carried
  forward by post-submission movements so intervening
  trading is never double-counted and the target never goes
  below zero.
- Approval posts `count_variance` movements only — batch
  quantities are never edited directly, so the ledger
  reconciles to the milli-unit. Negative variance allocates
  FEFO across physical batches (expired first; a partly
  consumed expired batch stays expired); positive variance
  creates a batch at weighted-average cost, with an unknown
  cost basis forcing the review trigger rather than valuing
  at zero.
- Separation (plan 4.4): the counter cannot approve their
  own count when absolute variance value exceeds BDT 1,000
  or 2% of counted value; if approval-time figures newly
  cross the trigger, the count returns for re-review once
  with the recomputed figures pinned. New abilities
  `inventory.counts.record` (owner/manager/cashier/kitchen)
  and `inventory.counts.approve` (owner/manager). Every step
  is tenant-idempotent through the cross-action registry.

## 2026-12-30 — PR #47 P2 residuals (Nila review)

- Expiry during a receipt: stock expiring after the
  pre-receipt evaluation (e.g. while the batch insert waits on
  an FK key-share) no longer has its low-stock crossing masked
  by the restoring quantity. Post-receipt evaluation runs
  excluding then including the new batch at one shared
  instant — open then close, or stay open exactly on the
  point. Genuine PostgreSQL race proves it with an ingredient
  row lock and pg_blocking_pids.
- Expiry sweep passes bounded per branch
  (`MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH = 10`): a continuous
  stream of expiries in one branch cannot starve later
  branches in the hourly run; the remainder waits for the next
  sweep. Sequential-branch caveat documented: at very large
  branch counts a run can exceed the hour and
  `withoutOverlapping` skips the next run — marking and
  sweep-opened alerts delay, allocation/availability remain
  correct because they re-check expiry themselves.

## 2026-12-30 — PR #47 P2 corrective (Nila review)

- Expiry crossing before a receipt is recorded: receipt
  evaluates pre-receipt availability under the ingredient
  gate (replays included), so stock expiring below the
  reorder point opens its alert before the restoring receipt
  closes it again — or leaves it open when landing exactly
  on the point.
- Expiry sweep repeats gated due-only passes until nothing
  is due, catching batches that expire after the snapshot
  while the sweep waits on locks, in the same call.
- Alert close stores the decision availability snapshot;
  recomputing after blocking on the alert row could record
  a below-point closed_available for an above-point close.
  Availability and sweep passes each use one clock instant.

## 2026-12-30 — P3-02c low-stock alerts (plan 4.3)

- Dependency security: openspout 4.33.1 -> 4.33.2 fixes two
  reader-DoS advisories reported 2026-12-29; audit clean.

- Reorder point per branch+ingredient
  (`branch_ingredient_reorder_points`, migration 000031),
  owner/manager via new `inventory.alerts.manage`; setting,
  raising, lowering or removing evaluates immediately.
- Stateful `stock_alerts`: one open alert per crossing
  (partial unique index), opened when available stock
  (active, unexpired batches) crosses below the point and
  closed when it rises above it; exactly at the point is no
  change. Evaluated inside receipt, waste/spoilage, expiry
  write-off/sweep, shortage-resolution and serve-deduction
  transactions under the ingredient gate; open/close events
  (`inventory.low_stock.opened/closed`) go through the
  outbox in the same transaction.

## 2026-12-29 — PR #46 residuals (Nila review)

- Expiry sweep restricted to gated due-only batches: the
  ingredient snapshot and the locked query both require expiry
  already passed (branch-local date / UTC instant), and only
  snapshot ingredients are locked — a due batch for an
  ingredient appearing after the snapshot waits for the next
  sweep instead of being locked ungated (deadlock against a
  concurrent sweep), and not-yet-due batches are never locked.
- Registry backfill classifies movement keys by writing action
  (`expiry_writeoff` / `shortage_resolution` / `movement`) so
  legacy replays match, and legacy external `serve:`-prefixed
  keys are not backfilled — only deductions own that prefix,
  so they cannot block a future internal serve.

## 2026-12-29 — PR #46 corrective (Nila review)

- Shortage allocate-resolution writes `stock_allocations`
  rows for the late stock, so allocation quantity/cost
  reconcile to the deduction total and batch ledger.
- Canonical lock order (registry claim -> ingredient gates ->
  shortage -> deduction -> batches -> movements) in the
  expiry sweep, serve deduction and shortage resolution;
  concurrent resolutions resolve exactly once.
- Expiry spoilage only ever targets an actually-expired
  batch: generic FEFO recording rejects reason `expiry`, and
  the write-off path requires it.
- Tenant idempotency registry (`stock_idempotency_keys`,
  migration 000030, backfilled): one key cannot cross stock
  actions; the `serve:` prefix is reserved.
- Write-off thresholds are tenant-configurable (branch
  override; BDT 500 / BDT 5,000 defaults), and the expiry
  sweep runs on the scheduler
  (`inventory:mark-expired-batches`, hourly catch-up).
- Migration 000029 rollback drops indexes before columns
  (SQLite rollback fix).

## 2026-12-29 — Phase 3 P3-02b: waste, expiry write-off, shortage resolution

- Waste/spoilage recording (plan 4.3): FEFO allocation at
  recording time, one movement per batch, reason required;
  insufficient stock rejects the whole recording and never
  creates a shortage. Authority by value (plan 11.2): up to
  BDT 500 cashier/kitchen may record, above that manager
  write-off to BDT 5,000, owner above.
- Waste against an already-served item is informational only
  (zero-quantity movement linked to its deduction) — the
  ingredients were already consumed, so it never deducts again.
- Expiry write-off targets the actual expired batch at its
  preserved remaining value; `markExpiredBatches` is the
  idempotent daily sweep that flips status without movements.
- Shortage resolution (plan 4.1): explicit manager/owner
  action — accept the variance, or allocate later stock with
  correcting movements that complete the deduction's actual
  cost. A later receipt never auto-resolves a shortage.
- Every write is tenant-idempotent (same key + same payload
  replays, different payload conflicts) and serialises against
  serves through the canonical ingredient gates.

## 2026-12-29 — PR #45 narrow P2 round (Nila review)

- KDS: a strict-inventory serve block is explained on the
  board (alert banner: item was not served + reason) instead
  of surfacing as a Livewire error. Serve-all reports partial
  completion exactly — how many served, how many still ready,
  and why — because it is per-item atomic.
- Race tests: last-batch competition and same-item retry now
  prove lock contention with `pg_blocking_pids` (a lock-holder
  stalls the first serve; the second blocks behind it) before
  release, so they cannot pass as sequential execution.
- Stock overflow: deduction total cost, available-stock sums
  and batch allocated figures use checked bcmath capped to
  int64; a total beyond int64 rolls the serve back unchanged.
  Cost helpers reject zero/negative/corrupt inputs as
  validation errors — never floats, division by zero, or
  negative allocation costs.

## 2026-12-29 — PR #45 corrective (Nila review)

- Expired stock can no longer be consumed: offset
  `expires_at`/`received_at` are normalised to UTC before
  storage in the naive timestamp columns and before payload
  hashing (equivalent offsets replay), and expiry is
  re-checked with a fresh clock after batch locks are held,
  so a batch expiring while a serve waits for its lock is
  excluded.
- Historical items served before the stock engine (served
  with no deduction row) retry as a no-op; they never deduct
  current stock.
- Receipt idempotency: exact replay returns the original
  batch even after expiry or ingredient deactivation, and
  `reason` is part of the payload hash (changed reason under
  the same key conflicts). Active/expiry are re-validated
  after any gate wait for genuinely new receipts.
- Modifier recipe effects net as a signed bcmath sum per
  ingredient, clamped at zero once — deterministic regardless
  of effect order; overflow is a checked validation error.
- Canonical per-(tenant, branch, ingredient) PostgreSQL
  advisory transaction gates, taken in ingredient-id order by
  both receipts and serves, serialise receipts against
  multi-ingredient serve decisions (one consistent snapshot).
  Genuine forked PG races cover receipt-vs-serve blocking
  (verified with `pg_blocking_pids`) and expiry while
  lock-blocked.
- `stock_movements.actor_membership_id` is a plain historical
  id without a foreign key: SET NULL on staff deletion would
  UPDATE the append-only ledger and trip its guard trigger.
  Staff are deletable; attribution stays as recorded.
- `ext-bcmath` declared in composer.json (lock refreshed);
  receipt-expiry test time frozen so it cannot rot.
- Newly reported nette/php-generator advisory
  PKSA-x6zg-wxpr-hcw1 fixed in-constraint (4.2.6 -> 4.2.7);
  `composer audit --locked` clean, zero ignored.

## 2026-12-29 — Dependency security updates

- Targeted in-constraint updates fixing 7 advisories:
  egulias/email-validator 4.0.5 -> 4.0.7, league/commonmark
  2.11.1 -> 2.12.1, livewire/livewire 4.4.13 -> 4.4.14
  (critical RCE advisory), nette/php-generator 4.2.5 -> 4.2.6,
  nette/utils 4.1.6 -> 4.1.7, predis/predis 3.8.2 -> 3.9.0.
  No other lock changes; composer.json unchanged; nothing
  ignored. `composer audit --locked` clean, zero ignored.

## 2026-12-29 — Phase 3 P3-02a: stock deduction engine

- Migration 000028: `stock_batches`, append-only
  `stock_movements` (Eloquent guard + DB trigger on
  PostgreSQL and SQLite), `stock_deductions` (unique per order
  item + tenant-scoped idempotency key), `stock_allocations`,
  `stock_shortages`; `branches.inventory_strict_mode`
  (default off) and `branches.timezone` (expiry calendar;
  falls back to tenant timezone, then Asia/Dhaka).
- Manual/opening batch receipt (`StockActions::receiveBatch`)
  requires `purchasing.receipts.record` (owner/manager).
  Deliberately not `inventory.movements.record`: that is the
  cashier/kitchen waste ability and must not mint valued
  stock. Receipts are idempotent per key; a different payload
  under the same key is rejected. Purchasing receipts proper
  arrive in P3-03.
- Serve + deduction are atomic: `KitchenActions::moveItem`
  (the only served transition; serve-all funnels through it)
  posts the FEFO deduction in the same transaction. FEFO is
  expiry ASC NULLS LAST, received_at, id; expired batches are
  excluded by branch-local expiry date / `expires_at`,
  re-checked inside the transaction. Allocation costs use
  cumulative proportional rounding in bcmath (Fixtures A, B
  and overflow E2 reproduce exactly). Wastage bp and
  versioned modifier effects shape quantities; missing recipe
  posts a `no_recipe` deduction; uncovered quantity posts a
  shortage movement + unresolved shortage; strict mode
  (per-branch, default off) blocks the serve with no partial
  deduction. Retried serves deduct exactly once.
- No UI, counts, transfers, waste recording or shortage
  resolution in this slice — later P3-02 slices.

## 2026-12-27 — OpenSpout exception retired (openspout 4.33.1)

- openspout/openspout 4.33.0 -> 4.33.1 (4.x backport of the
  reader-DoS fix); `config.audit.ignore` removed entirely.
- scripts/security-audit.sh is now an unfiltered
  `composer audit --locked` — no exception, no expiry.
- New nesbot/carbon advisories (PKSA-b3p7-s4gx-q5h5,
  PKSA-nd2j-dhbc-377c) fixed in-constraint: carbon
  3.15.2 -> 3.17.0. Audit exits 0, zero ignored.

## 2026-12-25 — PR #44 remaining P1: publish/child-mutation serialization

- Migration 000027: recipe child guard trigger locks parent
  version row(s) `SELECT ... FOR UPDATE` (both parents on
  reparent, deterministic id order) before the status check;
  publication locks the same version row. A concurrent child
  UPDATE/INSERT can no longer commit into a published version.
- Genuine PostgreSQL races (publish vs line update, line
  insert, modifier-effect update) x3 each: red before, green
  after; mutation serialized before publication or rejected.

## 2026-12-25 — PR #44 corrective: recipe guards (Nila REQUEST CHANGES)

- DB unique (tenant, product, variant); concurrent create loser
  gets the domain error. Published/superseded children immutable
  via DB triggers (insert/reparent/bulk), not only Eloquent.
- Named-variant recipes explicitly rejected this slice (order
  lines have no variant selection); default recipe only.
- Order recipe snapshots: one query per order; concurrent
  publish cannot mix versions inside one order.
- Modifier effects validated against product/category scope;
  incompatible clone rejected. UnitConverter overflow-checked.
- OpenSpout exception scoped/expiring: PKSA-fzw3-cjhk-3239,
  openspout 4.33.0, expires 2027-01-08, CI-enforced.

## 2026-12-25 — Phase 3 P3-01a: ingredients & immutable recipes

- MH authorized Phase 3 implementation. Backend slice per
  PHASE-3-PLAN sections 1-2: ingredients (canonical g/ml/pcs,
  pack size), recipes per product+variant, recipe versions
  draft->published->superseded with published immutability
  enforced in models and a one-published partial unique
  index, version lines (milli quantities, wastage bp),
  modifier recipe effects versioned with the version, exact
  integer unit conversion, recipe cloning.
- Order confirmation snapshots recipe_version_id in PlaceOrder
  (POS, QR and online all flow through it); missing recipe
  snapshots null and stays sellable. Theoretical cost
  snapshot stays null (incomplete) until reference costs
  exist in P3-02/03.
- inventory.recipes.manage: owner/manager only (plan 10.4).
  Admin recipe editor UI is the next slice.

## 2026-12-25 — Documented OpenSpout audit exception (PR #43)

- MH chose option 1: `config.audit.ignore` lists exactly
  PKSA-fzw3-cjhk-3239 (reader DoS; writer-only exposure, no
  import). Remove when Filament allows openspout 5.16.1+.
- New predis/eloquent-power-joins advisories fixed by
  in-constraint updates (predis v3.8.2, power-joins 4.4.1);
  `composer audit --locked` exits 0, one ignored advisory.

## 2026-12-24 — QA round 7 bounded: collect retry idempotency, loyalty rate read-once (PR #43)

- collectCashForOrder rechecks the idempotency key after the
  cash-session lock: concurrent same-key retries return the
  original collected amount, exactly one payment, register
  total exact. Genuine PG race red (loser collected 0) then
  green 3x. Sibling: requestRefund rechecks under the
  invoice lock; recordPayment/PlaceOrder already covered.
- Loyalty earn reads the award rate once for both points and
  award_rate_snapshot; concurrent settings change cannot
  split them, later refunds reconcile at the original rate.
  Redeem/discount settings read once too. Legacy null-rate
  earn rows (pre-000024) fall back to the current rate —
  documented limitation; zero such rows in local demo/test
  data or seeders.
- Verification: PG 342/1693, SQLite 318/24 skipped/1606,
  Pint (286 files), Larastan, Playwright 56. Security:
  OpenSpout only, wait upstream, no exception. HOLD
  merge/tag/deploy/Phase 3.

## 2026-12-24 — QA round 6: online collection lock, loyalty net-spend, mixed VAT (PR #43)

- P1: online cash collection moved into one cash-first
  aggregate action (`collectCashForOrder`): cash session ->
  invoice IDs -> order -> branch -> customers, balances
  reselected/revalidated under lock, idempotent per key.
  Board wrapper invoice/order-first locking removed. PG races
  board-vs-POS collection and board-vs-cash-refund pass 3x:
  no deadlock, no double collection, register expected exact.
- P2: loyalty earn reconciles to net-spend target on every
  later refund at the award rate snapshotted on the earn row
  (additive migration `2026_12_24_000024`); both refund
  sequences retain 5 points at net 500, net 99 keeps none.
  Redemption restoration remains proportional/independent.
- P2: online tracking sums VAT per snapshotted mode —
  separate exclusive (+ prefix) and inclusive (included)
  rows; snapshot totals unchanged.
- Fixture: mixed-order partially-covered even split — blank
  split blocks, normal billing exact-copies the voided share,
  live total reconciles to the paisa.
- Verification: PG 339/1682, SQLite 316/23 skipped/1599,
  Pint (285 files), Larastan, Playwright 56. Security:
  OpenSpout only, wait upstream, no exception. HOLD
  merge/tag/deploy/Phase 3.

## 2026-12-24 — QA round 5: online paths, partial lineage, lock inversions (PR #43)

- P1-1: online collect/handover/board/tracking aggregate every
  live invoice by outstanding balance + residual coverage —
  partially refunded 100/40/40 collectable online, paid+unpaid
  siblings block handover in both orders, void/reissue shows
  current totals only.
- P1-2: partial historical supersession blocked when the
  untouched remnant carries discount value; cashier reprices
  the whole affected partition deliberately or bills blank to
  preserve it. No silent sibling discount loss/resurrection;
  policy A 557.86 preserved.
- P1-3: kitchen locks session -> order -> item -> ticket item
  and rejects voided/cancelled work; payment inserts only
  after invoice -> order -> branch locks (implicit branch FK
  inversion removed, idempotency recheck under lock);
  issuance pre-locks session orders before items/branch.
  Genuine PG races (KDS vs void, KDS serve vs issuance,
  payment vs residual issuance) pass 3x.
- P2: item void after full refund (zero-net history immutable);
  order payment cache refresh on issuance/void/reissue/split,
  customer review UI dynamic; loyalty earn net-spend based,
  sequence-independent; unmatched historical complimentary
  retained once; footer null snapshot preserved; POS discount
  semantics copy.
- Verification: PG 332/1638, SQLite 311/21 skipped/1563, Pint,
  Larastan, Playwright 56. Security: OpenSpout only, wait
  upstream, no exception. HOLD merge/tag/deploy/Phase 3.

## 2026-12-24 — QA round 4: financial-correctness blockers (PR #43)

- P1-1: partial collection refunded in full (100/40/40) keeps
  the 60 outstanding visible and collectable — invoice status
  is partially_refunded until nothing collectible remains; POS
  outstanding lists and cancellation use balance + history.
- P1-2: item void locks session -> order -> item and rejects
  items on live invoices (void/refund first); PG race vs
  issuance never bills voided food.
- P1-3: invoice lineage (`superseded_by_invoice_id`, additive
  migration) — latest applicable snapshot wins, obsolete
  discount never resurrects after explicit repricing; splits
  block unresolved historical residuals (policy A 557.86
  preserved) with cashier instruction; POS shows residual
  quantities; unmatched discount loss requires deliberate
  explicit repricing.
- P1-4: loyalty customer pinned on split/copy/reissue and at
  earn; refund reversal falls back to journal owner.
- P1-5: order payment status + review eligibility aggregate
  all live invoices covering the order incl. uncovered
  residual.
- Cash session locked before cash payment/refund (close races
  reconcile expected cash); complimentary-only historic copy;
  VAT/service snapshot metadata preserved; zero-total paid
  cancellation directs to void; discount resets on transaction
  switch; takeaway sibling context retained.
- Security: openspout disposition unchanged — wait upstream,
  no exception. HOLD merge/tag/deploy/Phase 3.

## 2026-12-23 — P2 policy A: historical reissue + separate new-items invoice

- MH delegated the P2 decision ("you know better for
  realworld usecase"); policy A chosen and implemented:
  voided-share residual reissues as an exact historical copy
  and truly new items bill on a separate invoice under normal
  rules, atomically in one transaction (QA example
  ৳138.91 + ৳418.95 = ৳557.86; characterization test updated
  from D ৳573.30).
- Explicit POS discount/loyalty applies to the new-items
  invoice only in the mixed case; pure-residual explicit
  override (incl. "0") unchanged. New complimentary items
  appear once on the new-items invoice. Leftover residual
  touching unmatched voided history falls back to ordinary
  billing. Retry/double-submit cannot duplicate issuance.
- POS: table-scoped outstanding-invoice list (every unpaid
  invoice on the selected table, uncapped, exact totals and
  combined outstanding) next to the branch-wide capped list;
  pay either invoice in either order; closure gated on both.
- Security decision: required branch-protection check +
  wait for upstream Filament/OpenSpout fix; no exception.
  HOLD merge/deployment/tag/Phase 3 pending review.

## 2026-12-23 — QA round 3: cancelled-order billing, POS discount, loyalty cache

- BLOCKER A: `issueForOrder()` rejects cancelled orders under
  the order lock (takeaway + dining). Cancellation is not
  financial settlement — an order on a live invoice needs void
  (unpaid) or full refund (paid) before cancellation; dining
  transitions lock session → order so cancellation vs session
  issuance serializes (genuine PG race, exactly one winner).
- BLOCKER B: POS blank discount = no override (null), so
  void/reissue through POS restores the discounted share
  exactly; explicit "0" is an override billing ordinarily.
  Other callers swept (OnlineCheckout already passes null).
- New complimentary item added after a void now appears once
  on the reissued receipt; historical totals unchanged.
- Loyalty cache P2: deterministic lock order (invoices in ID
  order → customers in ID order → journal/cache) across
  payment earn, refund reversal and void refund; separate-
  invoice refund race and earn/refund/redeem overlap keep
  cache = ledger (pre-fix stale cache reproduced: 10 vs 0).
- P2 math corrected: A = ৳557.86, B = ৳557.87, C = ৳515.97,
  D (current) = ৳573.30. QA recommends A; MH approval pending,
  not implemented. Security audit required-check enforcement
  (branch protection) pending; exception terms documented in
  docs/SECURITY.md, not applied. HOLD merge/deployment.

## 2026-12-23 — QA round 2: sibling scope, CI audit separation, advisory analysis

- Reissuance scope prioritizes the order when supplied
  (`issueForOrder` passes session+order): a voided session
  invoice mixing order A's chargeable item with sibling order
  B's complimentary item is no longer copied into order A's
  invoice. Voided items and cancelled-order items are out of
  scope; cancelled orders are not billable. Red/green
  regressions added; original three paths still pass.
- CI: `composer audit --locked` moved out of the PHP test jobs
  into a separate required "Security audit" job that still
  fails on advisories (no suppression/ignore-id), so Pest jobs
  finish independently.
- openspout advisory GHSA-84qc-g7hh-cwgg verified (reader DoS,
  fixed 5.16.1+ only, 4.x unpatched, Filament ^4.23 blocks
  upgrade, reader path unreachable) — exposure analysis and
  options in docs/SECURITY.md; disposition pending MH.
- P2: QA recommends A/B (preserve voided discount snapshot,
  A ৳557.86 / B ৳557.87 example); awaiting MH policy approval, not
  implemented. HOLD merge/deployment; no tag/Phase 3.

## 2026-12-23 — QA corrective: zero-price reissuance + refund locking

- Complimentary zero-price lines on a voided invoice no longer
  crash exact residual reissuance ("Undefined array key");
  the voided snapshot is copied verbatim including zero lines
  (even-split, item-split and single-order regression tests
  through settlement and closure).
- `payRefund()` locks the invoice row (refund → invoice lock
  order) before refreshing payment cache/loyalty; concurrent
  refund payments proven consistent by a genuine PostgreSQL
  forked race test (stale `partially_refunded` reproduced
  before the fix).
- P2 mixed residual + new-item discount loss reproduced with
  exact figures (voided share discount ৳14.00 / ৳15.43 with
  service+VAT); characterization test only — discount policy
  unchanged pending MH's decision. PR/CI PENDING.

## 2026-12-23 — PR #40 merged; time-dependent test fixed

- PR #40 merged to main at `358ab53`; main CI #316 failed
  both PHP jobs on the peak-hours test (seeded demo orders
  pollute the asserted empty hour when CI runs at 07:00
  Dhaka). Fixed by isolating the test on a past business
  date with exact hour-13/hour-7 assertions (PR #41, CI run #317 green).

## 2026-12-22 — v1 stack merged to main; session-closure financial guard

- Repository made public on 2026-12-22 at MH's instruction.
  Public-repository Actions minutes are not billing-blocked, so
  CI ran the same day. First runs failed on three issues: a new
  league/commonmark advisory (GHSA-3jp3-hwvj-8g9p) tripping
  `composer audit`, a Vite-manifest gap in the Redis resilience
  job, and a Playwright screenshots timeout on PR #30.
- CI corrective pass (MH-authorized, v1 functionality frozen):
  league/commonmark updated 2.10.13 → 2.11.1 (`composer audit`
  clean), Redis job builds frontend assets, Pint/Larastan fixes
  on #32–#37, merge conflicts on #33/#35 resolved, screenshot
  script repaired. All nine PRs CI-green on 2026-12-22
  (#38: 260 tests / 1187 assertions in CI, matching local).
- All nine PRs merged into `main` on 2026-12-22 evening in
  dependency order: #31 `30afd3d` → #30 `3969a75` → #32
  `f8942a5` → #33 `6b5e805` → #34 `e03ea5d` → #35 `70d5f2e` →
  #36 `be7baee` → #37 `0a770a0` → #38 `57a0d3e`, plus
  `cecef2f` (stale screenshot assertion removed on main).
  Main CI run #310 (`51081964422`) green: PHP 8.5/8.6,
  Redis resilience, backup/restore drill, Playwright.
- Independent ChatGPT review of main `cecef2f` / CI #310
  accepted the merge, dependency correction, OTP conflict
  resolution and CI recovery, and found one financial defect:
  a served session with uninvoiced chargeable items could
  close normally, stranding revenue (`hasUnpaidInvoices()`
  checked only existing invoices). Fixed in this corrective:
  normal closure now requires complete financial coverage
  (every chargeable non-voided item covered by valid invoice
  lines), checked transactionally under the session row lock;
  manager/owner override requires a reason and records an
  audit event with the uncovered items. The QR screenshot
  journey again proves the same-session flow end to end
  (T1 QR order ৳480.00 → invoice ৳504.00 → paid → receipt
  with modifier → T1 free → reconciliation +৳504.00).
  Corrective PR: #39, CI run #311 (`51089901840`) green. v1.0.0 not tagged yet; Phase 3 design
  remains frozen, implementation not authorized.

## 2026-12-22 — v1 release hardening (PR #39 merged `f1f25df`)

- PR #39 accepted on independent review and merged to main
  at `f1f25df` (branch preserved). Release-hardening follow-up
  (PR #40, CI run #314 green, awaiting merge approval): voiding one even-split share
  no longer strands a partially covered item — issuance is
  coverage-aware and reissues the voided share exactly
  (identical discount/service/VAT/lines) when the residual
  matches voided history; invoices with any payment
  allocation or refund history cannot be voided, including
  fully refunded invoices at zero paid cache;
  `issueForOrder()` locks the table session before order/item
  rows for dining orders; FloorMergeTest Livewire assertions
  stabilized (instance-call pattern); QR order_item_id →
  invoice-line linkage asserted in an integration test.
  v1.0.0 not tagged yet; Phase 3 design remains frozen,
  implementation not authorized.

## 2026-12-20 — Dinevara v1 technical implementation accepted

- MH officially accepted Phase 2C and the v1 technical
  implementation on 2026-12-20 following independent ChatGPT
  review of PR #38 at commit `79e498d8`. All four corrective
  rounds are accepted.
- v1 functionality is frozen: no additional development or
  unrelated refactoring. Outstanding PRs (#30, #31, #32–#38)
  stay unmerged until required CI checks pass, then merge in
  dependency order #31 → #30 → #32 → #33 → #34 → #35 → #36 →
  #37 → #38. All verification evidence and documentation are
  preserved.
- Public release approval remains separate: no hosting
  purchase, billing change, public deployment or paid service
  without MH's explicit approval.
- Prepared for MH's review: `docs/V1-RELEASE-READINESS.md`
  (release-readiness checklist) and `docs/PHASE-3-PLAN.md`
  (proposed Phase 3 implementation plan, not started).
- MH approved the overall Phase 3 direction on 2026-12-20
  subject to a revised plan; `docs/PHASE-3-PLAN.md` was
  revised to incorporate the independent review findings
  (quantity/cost precision, immutable recipe versions,
  exactly-once deductions, shortage/FEFO/transfer rules,
  purchasing depth, food-cost acceptance milestone,
  preserved v1 financial semantics, scheduled-order
  lifecycle, attendance rules, catalogue/ERD/permissions/
  test plan/migration strategy). Planning only: no
  implementation started, accepted v1 unchanged.
- Independent review of plan `e50bb3d` accepted the
  direction, architecture, task IDs and sequence; the plan
  remains conditionally accepted. A consolidated
  documentation-only pass applied the ten outstanding
  corrections (overflow-safe valuation and cumulative
  proportional rounding; atomic serve+deduction; physical
  vs management reconciliation with in-transit valuation
  and cost snapshots; settled-invoice refund semantics
  with payment- and allocation-level limits; multi-station
  tickets and full delivery lifecycle; per-batch transfer
  allocations; expiry/alert/count-concurrency/supplier-
  credit rules; versioned modifier effects and
  missing-recipe/cost behaviour; attendance uniqueness
  and approval separation; spec-reconciled permissions
  with flagged expansions), recorded the recommended
  operating defaults awaiting MH confirmation, and added
  hand-calculated fixtures (Appendix A). Implementation
  remains unauthorized.
- Final documentation consistency patch after independent
  review of `b467125a` (architecture accepted; no redesign):
  section 10.3 aligned with atomic serve+deduction;
  branch-local calendar/timestamp expiry with non-expiring
  batches sorting last, batch-targeted write-offs and
  served-waste duplicate prevention; obsolete outstanding
  formula removed; Fixture C corrected (theoretical
  ৳4,807.50, price variance ৳25.50, weighted-average
  agreement, count adjustment applied once); Fixture E2
  overflow case added; damaged-goods supplier credit from
  receipt price snapshots; delivery failure recoverable;
  `no_recipe` status, transfer paisa preservation, refund
  request/approve permission split, zero/negative
  net-sales reporting, count approval-window
  reconciliation, idempotency payload-conflict rejection
  and explicit cashier expansion flags. Design ready for
  freeze subject to MH's operating-policy decisions;
  implementation remains unauthorized.
- **Phase 3 design frozen (2026-12-21)**: MH approved and
  froze the Phase 3 engineering design at `be93273` with a
  documentation cleanup (count adjustments separate from
  recorded consumption cost, applied exactly once;
  physical supplier returns in the reconciliation identity
  with expiry write-offs counted once as spoilage;
  permission wording reconciled — cashier waste recording
  is an approved expansion, cashier refund requests use
  `billing.refunds.request`). Operating defaults and
  permission decisions recorded in ADR-0012 and plan
  section 11. Design approval only: implementation remains
  unauthorized until the v1 stack merges on green CI and
  MH explicitly authorizes it.

## 2026-12-20 — Phase 2C financial-control corrective pass (review round 4)

- Cash register authorization (spec section 10): new
  abilities `cash.open`/`cash.count` (owner, manager,
  cashier), `cash.close`/`cash.movements` (owner, manager),
  `cash.zreport` (owner, manager, accountant), enforced in
  `CashActions` and `CashPanel` with branch ownership;
  unavailable controls hidden. Cashier counts are recorded
  (`counted_by`/`counted_at`, migration 000022) before a
  manager finalizes close-out. `CashAuthorizationTest`
  covers authorized/unauthorized roles with unchanged
  records on denial.
- Takeaway invoice reopening: `selectInvoice()` derives the
  transaction context from the invoice and clears stale
  table/session state for takeaway invoices; payment follows
  the invoice's own context and can never close an unrelated
  table. `TakeawayInvoiceReopenTest` covers reopening after
  a dine-in selection, fresh page load, exactly one payment,
  unchanged dine-in session, and switching back to dine-in.
- Documentation: original specification task IDs restored
  (P2B-01 QR guest flow, P2B-02 Full KDS, P2B-03 Reverb
  realtime, P2B-04 Floor plan, P2B-05 Portfolio release);
  product-editor improvements listed separately without an
  invented ID; the locally verified portfolio demo is
  distinguished from the still-pending public deployment.
- Screenshot seeder opens the demo register as the seeded
  owner membership (cash actions now require an authorized
  actor).

## 2026-12-20 — Phase 2C final corrective pass (review round 3)

- POS payment authorization: `billing.charge` enforced
  server-side on bill/split/pay, `billing.view` on invoice
  access, unauthorized controls hidden; branch ownership on
  table/invoice/payment selection and on `recordPayment`
  allocations. `PosAuthorizationTest` proves waiter denial,
  cashier success, cross-branch denial, and unchanged records
  after denied attempts.
- `selectInvoice()` clears customer loyalty state when
  reopening an invoice.
- Acceptance matrix corrections: skipped-test count (eight),
  Phase 1 CI totals (run #127, 116/458), CI-verified vs
  locally verified Phase 2B split, specification task IDs
  preserved, pending items (public deployment, production
  SMS, GitHub Actions verification) explicit.
- `billingWorld()` test helper now acts as a cashier
  membership, matching real POS usage.

## 2026-12-20 — Phase 2C final focused pass (review round 2)

- Split-bill reporting: item/category quantities count each
  order item's physical quantity exactly once across even-split
  share invoices while revenue sums the allocated amounts
  (two biryanis split three ways report as 2 sold). Tests cover
  even/item splits, discounts, partial/full refunds and voids.
- Refund business dates: dashboard and financial refunded
  figures group by branch business date (timezone + 04:00
  cutoff) instead of calendar date; sale-date vs refund-date
  attribution documented and reconciled in `ReportsService`.
- POS loyalty isolation: customer phone and loyalty points
  clear whenever the transaction changes (table switch, mode
  switch, bill issued, payment completed, table closed), so
  consecutive customers cannot inherit each other's state.
- Delivery zones: branch assignment enforced in form options,
  server-side validation and create/edit pages; Filament tests
  cover unauthorized branches, cross-tenant access and review
  moderation.

## 2026-12-20 — Phase 2C corrective pass (conditional acceptance)

- Atomic online checkout: order, kitchen tickets, invoice and
  loyalty redemption commit or roll back together; duplicate
  submissions return the original order/invoice; order notes
  persist; quantity caps enforced.
- Loyalty integrity: redemption spends only blocks the bill can
  absorb (unabsorbed points preserved); the redeeming customer
  is pinned per invoice and must be explicit on shared tables;
  refunds reverse earn and restore redeemed points
  proportionally; zero-total invoices settle as paid; POS can
  attach a customer by phone and refuses splits that would drop
  points. A refund no longer reopens an invoice balance.
- Reservations: transactional table locking prevents
  double-booking (PostgreSQL forked concurrency test); state
  transitions re-check under row lock; booking rate-limited.
- Auth: OTP verification is atomic and single-use under
  concurrency; replacement codes invalidate earlier ones;
  password login and OTP verify are rate-limited with
  constant-time password checks; production OTP sender fails
  closed until an SMS provider is bound.
- Authorization: cash collection requires `billing.charge`;
  delivery-zone and review policies enforce role, tenant and
  branch; Gate membership resolution is user-correct.
- Lifecycle: online completion requires served items and a
  settled invoice and cannot repeat; verified reviews require
  a paid, completed order.
- Reports: item/category revenue reconciles from invoice lines
  net of refunds; voided/cancelled excluded; peak hours are
  branch-local with placed-vs-sales split; refunded/net totals
  added; CSV formula injection sanitized.
- Tracking page shows the full financial breakdown
  (subtotal, discounts, loyalty, service, VAT, delivery, total,
  paid, balance) reconciling exactly.
- UI: reports and staff boards moved to the wide layout with
  working active-tab contrast; stat cards no longer clip or
  overlap (E2E visual-regression assertions incl. large
  monetary values, desktop + mobile); Bengali font stack;
  44px touch targets.
- Docs: revised Phase 2C audit (§7) and consolidated
  `docs/V1-ACCEPTANCE-MATRIX.md` (Phase 0–2C; CI-verified vs
  locally verified vs unverified).

## 2026-12-20 — Phase 2C (customer experience + management)

- P2C-01 Customer accounts: tenant-scoped customers with
  phone-first OTP authentication (hashed, expiring, single-use
  codes; BD phone normalization), optional password login, saved
  addresses with a single default, order history and reorder.
  QR and online orders link to the signed-in customer.
- P2C-02 Online ordering: pickup and delivery with per-branch
  delivery zones (fee + minimum order enforced server-side),
  guest checkout, client-bound submission UUID idempotency,
  token-based order tracking, staff online-orders board with
  cash collection. Delivery fee is a pass-through added after
  VAT/service charge.
- P2C-03 Reservations and waitlist: smallest-fit table
  assignment over a 90-minute window, token-based guest
  management, waitlist with notify/seat flow, seating opens a
  linked table session.
- P2C-04 Loyalty and reviews: 1 point per ৳100 on fully paid
  invoices (once per invoice), 100 points = ৳50 redemption in
  whole blocks at billing (online + POS), voided invoices refund
  redeemed points; verified reviews (own completed orders only,
  one per order) with Filament moderation and a public reviews
  section.
- P2C-05 Reports: management dashboard, financial report by
  business date, item/category sales, peak-hour analytics,
  payments by method, CSV exports — restricted to reports roles.
- Fixes found by full-suite verification: percentage discounts
  now combine with loyalty discounts instead of being shadowed;
  the SQLite table rebuild when adding `table_sessions.
  reservation_id` dropped the partial predicate from the
  one-active-session index — the migration now recreates it.

## 2026-12-20 — Phase 2B third corrective pass

- QR idempotency: the submission UUID is bound to the logical
  client request (browser-held component state), never to mutable
  server session storage. Rotation happens only inside the
  success response, so a retry after a lost response reuses the
  original UUID and cannot duplicate the order.
- Regression tests: lost-response retry without server-session
  manipulation; intentional identical repeat creates a second
  order; simultaneous same-UUID submissions yield exactly one
  order and one kitchen ticket set.

## 2026-12-20 — Phase 2B second corrective pass

- QR idempotency: stable submission UUID per logical order —
  preserved across retries/concurrent submits, rotated after a
  confirmed success, so intentional identical repeat orders work.
  The cart-fingerprint key is removed.
- Merge financial integrity: merges involving issued invoices
  (unpaid, partially paid or paid) are rejected until invoice
  transfer is supported; voided-invoice merges proceed. No
  outstanding balance can be bypassed through a merge.
- QR binding: guests bind to the active session at scan time
  (before the first order); a browser scanned before any session
  binds to the first post-scan session and must rescan if one has
  already ended — no silent inheritance of subsequent sessions.
- Evidence: sanitized local verification logs and screenshots
  published under `docs/evidence/phase-2b/`; local totals remain
  distinguished from GitHub Actions verification (CI pending).

## 2026-12-18 — Phase 2B corrective pass

- QR guest authorization is now bound to the specific dining session
  and token generation, revalidated on every action and tracking
  request, and revoked on token rotation, session closure, transfer
  and merge; previous guests can never reach later sessions.
- Livewire authorization hardened: locked identifiers, per-action
  tenant/branch/role/session checks on KDS (`kitchen.operate`) and
  floor-plan (`floor.session`) operations, branch-scoped lookups.
- Duplicate prevention: fingerprint-stable QR submission keys,
  partial unique indexes (one active session per table, one open
  service request per session+type), genuine PostgreSQL concurrency
  tests (forked connections).
- Floor plan: merge-session interface; merges move kitchen tickets
  with their orders (bug found by the new tests). The plan now always
  scopes to one branch.
- Realtime badge turns live only after a successful channel
  subscription; verified against a real local Reverb server
  (`scripts/realtime-verify.mjs`, 11/11 checks).
- E2E script corrected: reopens the cash register before the QR
  payment flow and asserts the paid invoice, zero balance, receipt,
  completed fulfilment, table closure and zero-variance
  reconciliation. POS billing now works on sessions the guest
  already marked bill-requested.
- Verification is local while GitHub Actions is billing-blocked:
  PostgreSQL 16 full suite 172 tests / 765 assertions; CI evidence
  pending (PR #30 stays unmerged until checks pass).

## 2026-12-18 — Phase 2B: QR ordering, KDS, floor plan

- Product editor: dietary tags, allergens and allergen
  verification fields (PR #26).
- Secure QR table ordering: signed rotatable tokens, guest cart
  with modifiers, idempotent submit, live order tracking, waiter
  calls and bill requests (service_requests) (PR #27).
- Interactive floor plan: zoned tables with live states, open /
  bill / transfer / close and service-request handling (PR #27).
- Full KDS: station boards, expo readiness, ticking timers with
  amber/red escalation, new-ticket sound, rush priority, 86 and
  restore syncing to POS/QR/public menu (PR #28).
- Test determinism fix: lookups across both seeded tenants now
  order explicitly (PostgreSQL row order is unspecified).
- Restore drill expectation updated for the new seeded setting
  (14 settings rows).

## 2026-12-17 — Phase 2A corrective pass

- Branch choice persists across the public website (session +
  links/forms/toggles); Banani pricing/availability verified
  through navigation.
- CMS authorization: `cms.edit` ability (active owner/manager)
  enforced by policies, publish/rollback actions and draft
  preview; suspended/unauthorized/cross-tenant access denied.
- Media upload fixed end to end: Filament passes a real
  UploadedFile to MediaService; extensions derive from validated
  mime types.
- Allergen honesty: `allergens_verified` flag; unconfirmed items
  say "ask staff" and are excluded from allergen filters.
- `DatabaseSeeder` seeds the complete demo; public site respects
  tenant `default_locale` with Bengali fallback.
- Browser evidence for branch switching, CMS edit/preview/
  publish/rollback and media upload; mobile performance measured
  with CI budgets.

## 2026-12-17 — Phase 2A (Public website, CMS, bilingual menu)

- Billing: even-split shares balanced within one paisa (line allocation
  against per-part targets + payable balancing), with regression tests.
- CMS backend: `site_contents` drafts, immutable publish revisions with
  rollback, Bengali-first locale fallback; tenant-isolated media pipeline
  with responsive variants and bilingual alt text (P2A-02/P2A-04).
- Public website at `/r/{tenant}`: photography-led Bengali-first home
  with English toggle, live menu sharing POS branch pricing and 86
  availability, search/dietary/allergen/spice filters, item pages with
  modifiers, SEO meta + Restaurant JSON-LD, accessible responsive layout
  with sticky mobile CTA (P2A-01/P2A-03).
- Filament Website admin: section editors with preview/publish/unpublish,
  revision history with rollback, media library (P2A-02).
- Demo content seeded for Dhaka Darbar (BN+EN, published) with photo
  assets; screenshots cover public desktop/mobile and CMS admin.

## Unreleased — Phase 0 (Foundation)

- Laravel 13 scaffold; Livewire 4, Filament 5 panel, Horizon, Reverb installed.
- Tenancy core: tenants, branches, memberships, settings; global-scope
  isolation + membership middleware; two demo tenants seeded.
- Domain-event outbox with after-commit relay (`outbox:relay`).
- Redis-failure resilience test + dedicated CI job.
- CI: PHP 8.5/8.6 matrix on PostgreSQL + Redis, composer audit, Pint, Larastan.
- Docs seed: product, architecture, database, security, roadmap, testing,
  decisions, design system, current state.

## 2026-12-16 — Phase 0 corrective pass

- Modular restructure: code moved to `app/Modules/{Platform,Identity,
  Tenancy,Floor}` + `app/Support` (ADR-0010).
- Staff login/logout, PIN fast-switch with audit, role matrix gates and
  branch-assignment enforcement (P0-04 completed).
- Single-tenant mode, tenant switcher, tenant-aware Filament admin panel
  and separate platform panel (P0-03 completed).
- Redis runtime resilience: cache failover + database sessions; outage
  test now runs the runtime configuration (ADR-0009).
- CI: frontend production build, migration smoke, Horizon/Reverb boot
  check, exact PHP version recording; backup drill verifies counts and
  relationships. Pest 5 upgrade documented (ADR-0007).
