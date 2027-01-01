Updated: 2027-01-01 (PR #56 residual, Nila partial-open /
backdated, no merge: a clock-in opens an open-ended
interval, so a backdated clock-in before a recorded
session — not only inside it — is rejected, since the open
session would overlap the recorded interval until some
later clock-out; any recorded session ending after the
clock-in, or a partial session with no recorded end,
blocks it, while touching a recorded end stays allowed.
Historical sessions before recorded ones belong to the
correction/adjustment flow, not self clock-in. Sibling:
clock-out of a directly recorded partial-open session
before a closed interval still cannot cross into it
(touching its start allowed), and the closing-interval
check now also covers end-less partial sessions. Red-first
on PostgreSQL: the backdated-before clock-in was accepted
before, rejected after with no session/event written.
Local evidence: PostgreSQL 558 passed / 3,422 assertions;
SQLite 479 passed / 2,962 assertions, 79 PostgreSQL-only
skipped (479 + 79 = 558); Pint/Larastan clean; security
audit passed with only the MH-approved OpenSpout
exception. Parent uploads PR #56 + Nila bounded
re-review; MH merge approval still required)

Updated: 2027-01-01 (PR #56 corrective, Nila P1/P2, no merge:
attendance sessions can no longer overlap a closed session —
a backdated clock-in inside a recorded interval is rejected,
and a session opened before a recorded interval cannot clock
out across into it (touching boundaries are allowed, session
stays open on rejection). One tenant staff idempotency key now
names ONE operation across shift create, clock-in and clock-out:
every keyed entry point takes the canonical staff identity
advisory gate before membership/shift/session locks and checks
the key against shifts, both attendance key columns and clock
events, so reusing a shift key to clock in or the clock-in key
to clock out is a clean identity conflict instead of a second
identity or a clock_events unique-key failure; same-key rivals
for different members serialise on the gate (genuine PostgreSQL
race, holder gate + pg_blocking_pids) and replay/conflict from
the committed winner, authorisation still precedes replay and
is rechecked under lock, and a direct/orphan unique-key squat
rereads after rollback and replays/conflicts after
reauthorising. Red-first: overlap and cross-operation key tests
failed before (no rejection), same-key race workers did not
block before; all pass after. Local evidence: PostgreSQL 558
passed / 3,419 assertions; SQLite 479 passed / 2,959
assertions, 79 PostgreSQL-only skipped (479 + 79 = 558);
Pint/Larastan clean; security audit passed with only the
MH-approved OpenSpout exception. Parent uploads PR #56 + Nila
bounded re-review; MH merge approval still required)

Updated: 2027-01-01 (P3-05a staff shifts + attendance core,
plan 9, after PR #55 accepted head 8d689b0: new Staff module
— planned shifts, attendance sessions (one clock-in/out
pair) and immutable clock events, migration 000041.
staff.shifts.manage (owner/manager, fresh branch-pinned
actor rechecked under lock) schedules/cancels shifts;
overlap for the same member is rejected inside a
transaction locking the membership rows in id order, and
cancelling frees the slot but is refused once attendance
exists. A shift belongs to the business date of its planned
start (branch cutoff), so overnight shifts stay on one
business date. Clock-in/out is self-service for any active
member; at most one open session per membership is enforced
by a partial unique index plus the membership lock, an
after-midnight clock-out closes the same session, and
worked minutes derive from the session. Clock events are
append-only (model guard + PostgreSQL trigger); corrections
are adjustment records in a later slice, as are staff sales
attribution and payroll CSV exports. Tenant-scoped
idempotency keys with payload hashes on shift create and
clock in/out; authorisation precedes replay. Red-first:
3 failed before (no Staff module), pass after; genuine
PostgreSQL races (holder membership lock, pg_blocking_pids)
prove concurrent clock-ins yield one open session and
concurrent overlapping shifts yield one shift; migration
rollback refuses with evidence and down/up repeat safely.
Local evidence: PostgreSQL 555 passed / 3,396 assertions
(first full run had 1 failure whose name was lost to output
truncation; identical rerun green — watch CI); SQLite 477
passed / 2,941 assertions, 78 PostgreSQL-only skipped
(477 + 78 = 555); Pint/Larastan clean; security audit
passed with only the MH-approved OpenSpout exception.
Parent branch/PR/Nila; MH merge approval still required)

Updated: 2027-01-01 (PR #55 residual, Nila pre-gate replay,
no merge: settleInvoiceMultiTender no longer replays a
committed settlement through a pre-gate shortcut. Every
same-key retry now takes the billing identity gate first
and reads the winner back only after the fresh-actor
recheck under the gate, so a retry queued behind a
same-key rival cannot return the settlement to an actor
suspended while it waited. Sibling sweep: payment, credit,
refund, follow-up and collectCashForOrder already replay
only inside the gate/locks or on the post-gate error path.
Red-first genuine PostgreSQL race (holder advisory gate,
pg_blocking_pids: retry blocked, cashier suspended while
queued, readback denied) failed before — the pre-gate
replay returned the winner unblocked — passes after.
Local evidence: PostgreSQL 550 passed / 3,344 assertions;
SQLite 473 passed / 2,898 assertions, 77 PostgreSQL-only
skipped (473 + 77 = 550); Pint/Larastan clean; security
audit passed with only the MH-approved OpenSpout
exception. Parent uploads PR #55 + Nila bounded
re-review; MH merge approval still required)

Updated: 2027-01-01 (PR #55 residual, Nila identity reread /
squatting, no merge: one tenant billing idempotency key now
names ONE operation across payment, credit, multi-tender
settlement, refund and outstanding follow-up. Every external
entry point takes a canonical identity advisory gate before
any cash-session/invoice/payment lock and holds it to
commit, so a same-key rival still in flight — including a
non-cash settlement winner that never touches this branch's
drawer, letting a register close commit ahead of it — is
waited out and then replayed/conflicted from the committed
identity; the error-path identity reread alone could not
see an uncommitted winner and lost the outcome to drawer
timing. Under the gate the exact key is checked against
every sibling table (plus payment allocations), so a direct
payment or credit grant can no longer squat a settlement
key, nor settlement/refund/follow-up reuse each other's;
reserved internal: / :tender:N keys are refused by refund,
follow-up and collectCashForOrder too, and a collect replay
validates branch/method/full allocation to this order's
invoices instead of returning a squatted payment's amount.
Red-first: sequential squat test and genuine PostgreSQL
races (holder invoice lock, pg_blocking_pids: non-cash
winner + close + cash loser conflicts on identity, direct
payment squat racing settlement waits and conflicts) failed
before, pass after. Local evidence: PostgreSQL 549 passed /
3,338 assertions; SQLite 473 passed / 2,898 assertions, 76
PostgreSQL-only skipped (473 + 76 = 549); Pint/Larastan
clean; security audit passed with only the MH-approved
OpenSpout exception. Parent uploads PR #55 + Nila bounded
re-review; MH merge approval still required)

Updated: 2027-01-01 (PR #55 residual, Nila concurrent replay
timing, no merge: a same-key cash retry queued on the
cash-session row behind the winner settlement AND a register
close reached the session check only after the winner
committed and the session closed, losing the replay to a
"no open session" error. Multi-tender settlement, direct
cash payment and collectCashForOrder now recheck the
settlement/payment identity on that cash error and
replay/conflict from the winner; no identity means the cash
error stands. Red-first genuine PostgreSQL race (holder
invoice lock, pg_blocking_pids queue proof: winner, close,
retry) failed with the cash error before, passes after;
different payload queued the same way gets the identity
conflict. Local evidence: PostgreSQL 547 passed / 3,295
assertions; SQLite 472 passed / 2,869 assertions, 75
PostgreSQL-only skipped (472 + 75 = 547); Pint/Larastan
clean; security audit passed with only the MH-approved
OpenSpout exception. Parent uploads PR #55 + Nila bounded
re-review; MH merge approval still required)

Updated: 2027-01-01 (PR #55 corrective, Nila P1/P2, no merge:
multi-tender settlement identity is now a durable append-only
row (migration 000040 multi_tender_settlements, model + PG
trigger, rollback refuses with evidence) binding the tenant
key to a canonical payload hash and the exact payment/credit
rows created. Tenders canonicalise before hashing — method
aliases/case (bKash, credit_card, bank_transfer,
customer_credit), reference whitespace, explicit exact
non-cash tendered and tender order replay the original;
subset/superset or any different payload conflicts, cash/
credit references reject instead of being ignored identity.
Derived tender keys moved to the reserved internal:multi-
tender namespace external payment/credit callers cannot
squat (legacy :tender:N shape reserved too), and a derived
row without settlement identity conflicts rather than being
adopted. Direct recordPayment replay is payload-bound
(branch/method/amount/allocations/tendered/reference) with
positive checked allocations. Drawer overflow: settlement
applied/change totals are checked signed-64 bcmath, drawer
expected cash and close variance are exact bcmath with
range rejection (session stays open), and cash float/
movement/count inputs reject negative/zero. QR disposition:
QR is a payment channel, not a tender — method qr/bangla_qr
rejects with instruction to record the underlying bkash/
nagad/card/bank payment + reference, never silently mapped.
Migration 000039 down no longer drops the shared append-only
guard function while 000040's trigger depends on it.
Red-first: 3 of 4 new tests failed before (alias replay,
overflow, direct payload); QR already rejected generically
and now pins the disposition message. Local evidence:
PostgreSQL 546 passed / 3,275 assertions; SQLite 472 passed
/ 2,869 assertions, 74 PostgreSQL-only skipped (472 + 74 =
546); Pint/Larastan clean; security audit passed with only
the MH-approved OpenSpout exception. Parent uploads PR #55
+ Nila bounded re-review; MH merge approval still required)

# Current State

Updated: 2027-01-01 (P3-04c multi-tender settlement, plan 7,
after PR #54 accepted head 99467d7: settleInvoiceMultiTender
settles one invoice with several tenders — cash + bkash/nagad/
card/bank + customer credit — in one transaction, all-or-
nothing. Per-tender change rules: cash tendered may exceed the
applied amount (excess is that tender's change); non-cash is
exact only (no change) and needs a transaction reference,
unique within the settlement; credit applies the invoice
customer's derived balance as a ledger entry, never a minted
payment. Applied sum may be partial, never above the
collectible balance. billing.charge (owner/manager/cashier,
fresh branch-pinned membership) authorises before any replay;
a credit tender additionally needs billing.credits.manage.
Each tender derives its idempotency key from the settlement
key: same key + same payload replays the original payments/
credit entries, different payload conflicts unchanged. Lock
order cash session (when cash tendered) -> invoice -> orders
-> branch -> customer matches recordPayment/credit apply.
Paid cache stays collected cash only; loyalty earns on
collected cash, never credit. Genuine PG races with
pg_blocking_pids: competing settlements exactly one lands,
same-key retries both return the winner settled once. No POS
multi-tender UI yet — later slice. Local evidence: PostgreSQL
542 passed / 3,239 assertions; SQLite 468 passed / 2,833
assertions, 74 PostgreSQL-only skipped (468 + 74 = 542);
Pint/Larastan clean; security audit passed with only the
MH-approved OpenSpout exception. Parent branch/PR/Nila; MH
merge approval still required)

Updated: 2027-01-01 (PR #54 residual corrective, Nila
CHANGES on head 68c4ab4, no merge: overpayment grant
refuses mixed known/unknown recipient allocations; loyalty
earn tops up by delta to the cumulative collected-cash
target on resettlement after credit/write-off reversal or
refund + reversal, at the snapshotted rate, replay-safe.
Local evidence: PostgreSQL 539/3,183; SQLite 466/2,787 +
73 skipped; Pint/Larastan clean; audit passed with only
the MH-approved OpenSpout exception. Parent uploads +
Nila bounded re-review; MH merge approval still required)

Updated: 2027-01-01 (PR #54 CI reports corrective, no merge:
CI head 8103f62 failed only on undefined
credit_applied_minor because the updated ReportsService was
uploaded to app/Modules/Platform/Services/ReportsService.php
instead of its canonical app/Modules/Platform/ReportsService.php,
leaving the pre-credit service at the autoloaded path and a
duplicate class at the wrong path. Parent must upload the
local ReportsService to app/Modules/Platform/ and delete
app/Modules/Platform/Services/ReportsService.php from the PR
branch. Dashboard/financial settlement components are now
integer-cast with one shared zero default; ReportsTest pins
credit_applied_minor/written_off_minor dashboard keys,
credit_applied/written_off financial properties, the
dashboard/financial UI labels and the financial CSV columns.
Local evidence: PostgreSQL 536 passed / 3,167 assertions;
SQLite 463 passed / 2,772 assertions with 73 PostgreSQL-only
skipped (463 + 73 = 536); Pint clean; Larastan clean;
security audit passed with only the MH-approved OpenSpout
exception. Parent uploads PR #54 + Nila re-review; MH merge
approval still required)

Updated: 2027-01-01 (PR #54 corrective, Nila P1/P2, no merge:
canonical credit/follow-up lock hierarchy is now payment ->
invoices ID order -> orders ID order -> branch -> customer ->
ledger/follow-up row, matching recordPayment, so credit
application/grant and write-off no longer deadlock sibling-
invoice payments on the same order/customer through customer
or ledger-insert branch-FK inversion (genuine PG races,
pg_blocking_pids, sequential blocked starts; red deadlock
before). Paid cache is collected cash only (allocations -
paid refunds): credit/write-off settle balance as separate
components (Invoice netCreditAppliedMinor/netWrittenOffMinor,
order settlement, dashboard/financial reports + CSV, receipt,
tracking), loyalty earns on collected cash when credit or
write-off completes settlement, and credit/write-off-settled
invoices block item void/order cancellation like paid ones.
Source-payment grants are bound to the sole customer behind
the allocated invoices (wrong/ambiguous/no recipient refused).
voidInvoice and reports are Schema-guarded and migration
000039 down/up are table-guarded, so legacy void works with
the tables rolled back and repeated down/up is safe. Local evidence: PostgreSQL 536
passed / 3,144 assertions; SQLite 463 passed / 2,749
assertions with 73 PostgreSQL-only skipped (463 + 73 =
536); Pint clean; Larastan clean; security audit passed
with only the MH-approved OpenSpout exception. Parent
uploads PR #54 + Nila re-review; MH merge approval still
required)

Updated: 2026-12-31 (P3-04b customer credit ledger +
outstanding follow-ups/write-off, plan 7, after PR #53
merged at 0203520: migration 000039 adds append-only
credit_ledger_entries and outstanding_followups (model
guards + PostgreSQL triggers; rollback refuses while
evidence exists). Refundable credits are a derived-balance
ledger — grant (credit note, or overpayment capped at the
captured payment's unallocated remainder net of prior
grants), allocation-like application to that customer's own
invoice (settles paid/balance caches without minting a
payment, so gross payments and net collections stay
separate from credits), and partial reversals of grants/
applications by new entries; reversals are irreversible and
a grant reversal never takes the balance below zero.
billing.credits.manage is owner/manager, branch-pinned,
fresh-membership checked before any idempotency replay;
every operation is tenant-key idempotent with payload-hash
conflict. Aged outstanding list per branch (0-7/8-30/31-60/
61+ buckets, customer/session, derived open/reminded state;
settled/written-off leave the list), reminders by cashier
and above, write-off owner-only capped at the collectible
balance (written-off part is no longer collectible, invoice
status written_off at zero balance), owner write-off
reversal reopens exactly that part. Invoice cache derives
from allocations, paid refunds, net credit applications and
net write-offs; voiding an invoice with credit/write-off
history is refused. Genuine PG races with pg_blocking_pids:
competing credit applications exactly one lands, owner
write-off racing collection exactly one settles. No UI or
multi-tender polish yet — later P3-04 slices. Local
evidence: PostgreSQL 534 passed / 3,117 assertions; SQLite
462 passed / 2,733 assertions with 72 PostgreSQL-only
skipped (462 + 72 = 534); Pint clean; Larastan clean across
198 files; security audit passed with only the MH-approved
OpenSpout exception. Parent branch/PR/Nila; MH merge
approval still required)

Updated: 2026-12-31 (PR #53 corrective, Nila P1s, no merge:
payRefund now takes an explicit actor holding the new
billing.refunds.pay ability (owner/manager/cashier), checked
on the fresh membership row against the refund tenant/branch
before any lock and again under the locks; waiter, other-
branch, cross-tenant, suspended/stale and mismatched ambient
tenant context all fail closed, and the payer is recorded as
paid_by_membership_id. Canonical refund lock order is cash
session (cash only) -> payment -> invoice -> refund -> orders
(request payment -> invoice; approve/reject payment ->
invoice -> refund), so a duplicate approval racing payment
serialises on the payment row with pg_blocking_pids proof
instead of deadlocking refund-vs-payment. Migration 000038
drops the v1 approved_by_membership_id nullOnDelete FK
(migration 000011), so deleting an approver never rewrites
attribution; rollback refuses on orphaned approver evidence
and otherwise restores the FK. Local evidence: PostgreSQL
529 passed / 3,062 assertions; SQLite 458 passed / 2,687
assertions with 71 PostgreSQL-only skipped (458 + 71 = 529);
Pint clean on changed files; Larastan clean; security audit
passed with only the MH-approved OpenSpout exception.
Parent uploads PR #53 + Nila re-review; MH merge approval
still required)

Updated: 2026-12-31 (PR #53 corrective, legacy Billing
ConcurrencyTest actor/world, no merge: the shared
orderWorld()/billingWorld() test helpers moved from
OrderTest.php/BillingTest.php into tests/Pest.php, so every
suite that builds on them (Billing, Kitchen, POS, Floor)
works regardless of which test files Pest loads first —
running tests/Feature/Billing/ConcurrencyTest.php alone
previously failed all three tests with "Call to undefined
function billingWorld()". The billingWorld cashier and the
legacy/POS manager actors now get unique emails per world:
genuine-concurrency tests commit their world and delete
only the tenant afterwards, so a fixed actor email would
collide with the leaked user row on the next world in the
same run. No app code changed. Parent uploads PR #53 +
rerun; MH merge approval still required)

Updated: 2026-12-31 (P3-04a refund approval depth, plan 7,
after food-cost gate: migration 000038 adds requester /
approval-time / rejection evidence and the idempotency
payload hash to the preserved v1 refund rows; rollback
refuses while that evidence exists. requestRefund now takes
an explicit actor — billing.refunds.request is
owner/manager/cashier, billing.refunds.approve owner/manager
— with tenant/branch checks on the fresh membership row
before any replay lookup. A request reserves against BOTH
limits on locked payment -> invoice rows: payment-level
(requested + approved + paid never exceed the captured
amount) and allocation-level (Fixture D exact: 500 allowed,
+200 against the 600 allocation rejected, 400 against B
allowed, +150 rejected; net collections 100, outstanding 0,
settled balances never reopen). Manager approval is capped
at the cumulative BDT 2,000 ceiling across related refunds
(approved + paid on the same payment or invoice aggregate,
tenant setting billing.refund_manager_ceiling_minor with
branch override), so splitting cannot bypass it; the owner
approves above it. Rejection is terminal, records who/why
and frees the reservation. Approval and payment revalidate
both caps, so a legacy/direct over-cap refund cannot be
approved or paid. Genuine PG races with pg_blocking_pids:
competing requests exactly one reserves, same-key retries
create one refund, concurrent manager approvals cannot
split past the ceiling. No UI, credit ledger or outstanding
follow-ups yet — later P3-04 slices. Local evidence: PostgreSQL 526 passed / 3,039 assertions;
SQLite 456 passed / 2,670 assertions with 70 PostgreSQL-only
skipped; Pint clean on changed PHP/test files; Larastan
clean across 195 files; security audit passed with only the
existing MH-approved OpenSpout exception. Parent branch/PR/Nila;
MH merge approval still required)

Updated: 2026-12-31 (PR #52 corrective, close capture /
refund allocation, no merge: period close now captures in
one serializable PostgreSQL transaction (bounded retry on
serialization failure, concurrent-close winner returned),
so the coverage report, movement rows, ingredient set and
reference costs read one snapshot — a late price-history
correction committing mid-close is wholly inside or wholly
after the capture, never torn across the marker's
computed_at and the snapshot reference (genuine PG race:
close paused inside its marker insert on an advisory lock,
correction commits, capture stays consistent). Refunded
item cost allocation is cumulative per item as exact
bcmath fractions over every earlier refund: the period
figure is rounded cumulative at period end minus rounded
cumulative before the period, so split shares refunded in
different periods and partial refunds of one invoice sum
to the deduction exactly — a 501-paisa deduction allocates
251 + 250 across periods, never 251 + 251; unknown-cost
items still allocate null while known items on the same
refund keep accumulating. Parent uploads PR #52 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-31 (PR #52 corrective, Nila residuals, no
merge: split-share refunds no longer double-count the
refunded item's deduction cost — each item's deduction is
allocated across every live invoice covering it by ex-VAT
line food revenue before the refund's food-share proportion
applies, so refunding every even-split share allocates the
deduction exactly once (one share half, both shares whole);
a refunded item with no deduction, no recipe or unknown
cost allocates null, never zero. Period close now captures
an append-only food_cost_period_closes marker atomically
with the snapshot set (migration 000037): an empty
ingredient set closes with no snapshots and stays closed,
snapshot rows without a marker are a partial capture that
flags incomplete_period_close and blocks close instead of
posing as a closed period, and rollback refuses while
marker or snapshot evidence exists. A served item without
a deduction suppresses the actual food-cost percentage
(like no-recipe), because ledger actual cost understates
the consumption behind the sales denominator. Parent
uploads PR #52 + Nila re-review; MH merge approval still
required)

Updated: 2026-12-31 (PR #52 corrective, Nila P1s, no merge:
food-cost denominator now uses each invoice's VAT policy
snapshot — inclusive VAT is allocated between discounted
food and service charge by largest remainder and the food
share is excluded (sales.inclusive_vat_excluded_paisa), so
mixed-policy and split-share invoices each reconcile to
their issued total; refunded food share and no-recipe
revenue are ex-VAT on the same basis. Refund attribution
uses the exact period-end instant (04:00 cutoff: 03:59:59
belongs to the prior business date, 04:00:00 to the next),
with cumulative per-invoice allocation capped at the
invoice total; deduction/served/shortage/price-history
boundaries use the same half-open period instants, and
BusinessDate honours cutoff seconds. Period close refuses
an unended business date and incomplete cost coverage
(no-recipe, served-without-deduction, missing reference,
unknown-cost movements, incomplete closing cost or a
reconciliation mismatch) instead of freezing a null/stale
reference; supplying the missing as-of cost basis makes
the period closable. Parent uploads PR #52 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-31 (PR #52 OpenSpout exception applied,
no merge: MH approved the exact, time-limited exception
for advisory PKSA-ksz1-8djv-qfc9 / GHSA-2fvc-2hc6-3v92
(medium, no CVE — XLSX reader quadratic time on number
formats with unclosed brackets, affected >=3.4.0,<=4.33.2
and >=5.0.0,<=5.20.2; locked openspout 4.33.2 is the
latest 4.x release, transitive via filament/actions ^4.23,
and no fixed stable release exists yet on either line).
composer.json config.audit.ignore lists exactly that one
advisory; scripts/security-audit.sh enforces it fail-closed
in CI — expiry after 2027-01-14 (14 days), ignore list
exactly that advisory, locked openspout exactly 4.33.2,
any other advisory (ignored or not) fails the job; all
three negative paths verified locally. `composer audit
--locked` exits 0 reporting only the one ignored advisory;
composer.lock unchanged. Exposure unchanged: no
OpenSpout/import usage in app code, Filament writer-only,
reader path not reachable as inspected. Before expiry:
update as soon as a fixed 4.33.x backport or a Filament
release allowing a fixed 5.x lands and remove the ignore,
or renew only with fresh explicit MH approval. Parent:
upload to PR #52, rerun checks, Nila review; MH merge
approval still required)

Updated: 2026-12-31 (food-cost milestone gate, plan 6,
after P3-03b merged: FoodCostReportService reports one
branch/business-date range from issued invoices, paid
refunds (food share proportional, refund-date attributed,
VAT/service/delivery excluded) and the append-only stock
ledger. Theoretical cost aggregates exact recipe quantities
(wastage + modifier effects) before one final rounding at
the weighted-average closing reference cost (price-history
as-of fallback at zero closing stock); actual cost is
deduction + shortage-resolution + waste + spoilage (expiry
itemised once) + valuation adjustments, with consumed
supplier-return variance reducing expense against the full
return credit and transfer-cancel rounding classified as
consumption expense. Count adjustments reconcile separately,
transfers/in-transit itemise per branch, unresolved
shortages are a separate management estimate, and no-recipe/
missing-reference/unknown-cost coverage flags incomplete
(null, never zero; no percentage on zero/negative net food
sales). Fixture C reproduces exactly (net sales ৳28,200,
theoretical ৳4,807.50, actual ৳4,998, 17.72%/17.05%,
rice identity 920 + 2,258 − 1,265 − 23 = 1,890).
Migration 000037 adds append-only cost_snapshots;
closePeriod (owner/manager; accountant read-only via
reports.foodcost.view) snapshots every ingredient's
reference cost idempotently under the branch lock, closed
periods read the snapshot, populated rollback refuses.
No UI/seeded demo screen yet. Parent branch/PR/Nila;
MH merge approval still required)

Updated: 2026-12-31 (PR #51 residual P1, no merge: credit
reversal is branch-authorised by the entry's source branch
— damaged grant via its receipt, return grant via its
return, application via its payable order, reversal via
the entry it reverses — checked before the replay lookup,
so a manager pinned to another branch cannot reverse this
branch's grants/applications or replay a reversal key to
read it back. Unresolvable source evidence fails closed
for branch-assigned actors; tenant-wide purchasing staff
keep tenant-level authority. Sibling sweep: supplier
create/activate are tenant-wide (no branch on suppliers);
PO create/order/cancel, receipt, return and application
already branch-check. Parent uploads PR #51 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-31 (PR #51 corrective, Nila P1/P2, no
merge: credit application no longer trusts a caller-declared
payable — applySupplierCredit takes the purchase order
itself, only an ordered/partially-received/received order
is a payable, and the payable amount is derived from its
immutable line snapshots (gross purchase value, reference
derived from the supplier invoice or PO id, source pinned
to the order); cumulative net applications cap at that
derived amount and at the outstanding credit, branch-
assigned actors act only on their branch's orders, and an
order carrying net applied credit cannot be cancelled
until the application reverses (exact replay still returns
the original after such a cancellation). Every credit
ledger entry — damaged/return grant, application, reversal
— records actor_membership_id as historical attribution
with no FK (migration 000036; pre-000036 damaged grants
keep null, their receipt carries it), so deleting the
membership keeps the recorded ids. Internal credit-grant
idempotency keys moved into the reserved internal:
namespace and external callers cannot claim internal:,
damaged-credit: or supplier-return-credit: prefixes (like
serve:), so a squatted key cannot collide with a future
grant insert and roll a receipt/return back. Parent
uploads PR #51 + Nila re-review; MH merge approval still
required)

Updated: 2026-12-31 (P3-03b supplier returns & credit
application/reversal, plan 5.2, no merge: migration 000036
adds append-only supplier_returns plus payable/reversal/
actor columns on the credit ledger. A return references one goods
receipt line — on-hand quantity leaves by a `return`
movement, consumed quantity (deduction/waste/spoilage/
shortage-resolution outflows net of earlier consumed
returns) records a zero-quantity valuation-adjustment cost
variance, and transferred/count-missing stock rejects
instead of masquerading as consumed. Credit grants at the
batch cumulative proportional value; physical movement
carries the cumulative take cost and variance absorbs the
rounding paisa, so movements sum to the credit. Credit
application settles a purchase-order payable derived from
its immutable line snapshots (never caller-declared),
cumulative net applications never exceed that payable or
outstanding credit; reversal (partial allowed) of a grant/application
is a new entry, grant reversal never below zero balance,
reversals themselves irreversible. Supplier row lock
serialises all credit mutations; genuine PG races for
competing/same-key returns, applications, reversals and
return-vs-waste. Rollback 000036 refuses with return/
application/reversal evidence. No UI; food-cost gate next.
Parent branch/PR/Nila; MH merge approval still required)

Updated: 2026-12-31 (PR #50 residual P1s, no merge: the
PO-line trigger now locks the parent purchase-order row
before reading its status, so bulk line insert/delete
serializes against ordering instead of passing on a stale
draft snapshot and committing into an ordered order —
genuine PG races proven blocked via pg_blocking_pids, then
rejected. Lines of a cancelled-after-ordering PO can no
longer be deleted (model + trigger, ordered_at evidence),
matching PO deletion; never-ordered cancelled lines still
can. Actor ids on immutable purchasing evidence (PO
created/ordered/cancelled, goods-receipt received-by) are
historical attribution with no foreign key, like
stock_movements: ON DELETE SET NULL would UPDATE the
evidence and trip its guard trigger, making staff
undeletable; deleting the membership now succeeds and the
recorded ids stay. Price-history goods_receipt_id is the
same historical-reference sibling. Parent uploads PR #50 +
Nila re-review; MH merge approval still required)

Updated: 2026-12-31 (PR #50 corrective, Nila P1/P2, no
merge: PO snapshots and purchasing evidence are immutable
at model and database level — line snapshot fields never
change, lines only join a draft order with a line value
equal to the snapshot arithmetic, PO identity/invoice/
order-cancel evidence is write-once (invoice fills in once
at first receipt), and goods receipts/lines, the supplier
credit ledger and price history are append-only including
bulk writes. Migration 000035 rollback now refuses while
any receipt/credit/price-history/purchase-batch evidence
or ever-ordered PO exists, instead of destroying the
duplicate-prevention evidence while received stock
survives; draft/never-ordered-cancelled paperwork rolls
back and re-applies. Draft creation replay returns the
original after supplier/ingredient deactivation (activity
checks moved after the replay lookup); ordering re-checks
ingredient activity like the supplier's. Parent uploads
PR #50 + Nila re-review; MH merge approval still required)

Updated: 2026-12-30 (PR #50 T3 test-isolation fix, no
merge: the recurring Phase2c "Table T3 already has an
active session" CI flake was the shared-table loyalty test
picking a seeded table with an unordered firstOrFail() —
ScreenshotSeeder leaves T3/T5 occupied and PostgreSQL
guarantees no row order without ORDER BY, so full-suite
heap churn intermittently returned T3. The test now owns a
dedicated table; sibling table picks scoped/ordered
(Livewire T3 to dhaka-darbar/main, POS T1 to its branch,
waitlist pick ordered). Test-only change, no app code.
Parent uploads PR #50; MH merge approval still required)

Updated: 2026-12-30 (P3-03a suppliers & purchases, plan 5,
after transfers merged: migration 000035 adds suppliers,
purchase_orders/lines (immutable unit-price snapshots, exact
line values), goods_receipts/lines, supplier_credit_ledger
and append-only purchase_price_history. Draft PO moves
nothing; ordering requires an active supplier; partial
receipts create one batch per line at cumulative
proportional value against the snapshot with receipt
movements, price-history rows and paired low-stock
evaluation; damaged goods never enter stock and grant
supplier credit from the snapshot (balance derivable from
the ledger); a replacement delivery fills the accepted
quantity. Over-receipt beyond the tenant tolerance
(purchasing.over_receipt_tolerance_bp, default 0%) rejects
whole. (Supplier, invoice) unique on POs; partial receipts
share the PO invoice. purchasing.orders.manage /
purchasing.view added (owner/manager, accountant read-only).
Returns and credit application are P3-03b; no UI yet.
Parent branch/PR/Nila; no merge)

Updated: 2026-12-30 (PR #49 residual P1s, no merge:
transfer cancel classification is exact — the reversal
transfer_in carries the originally allocated paisa so the
transfer pair nets to zero at tenant level, the batch still
restores its cumulative valuation position, and the rounding
delta an intervening consumption absorbed is reclassified by
a separate zero-quantity valuation_adjustment movement
(consumption expense, never transfer income/loss; unknown
cost posts none). Migration 000034 rollback now refuses
while any transfer is approved/in_transit — that stock is
deducted at the source and held only by the transfer
tables, so dropping them would strand it; receive or cancel
first. Requested/cancelled/received roll back as before.
Parent uploads PR #49 + Nila re-review; MH merge approval
still required)

Updated: 2026-12-30 (PR #49 corrective, Nila P1s, no merge:
transfer cancel restores the source batch's cumulative
valuation position (allocated value recomputed for the
reduced allocated quantity, reversal movement carries the
value actually returned) instead of subtracting the
originally allocated paisa, which stranded the rounding an
intervening consumption absorbed; unknown-cost reversal
stays null. Receipt and cancel run paired
excluding/including low-stock evaluations at one instant —
all created destination batches excluded, restored quantity
subtracted — so expiry crossings during the receipt/reversal
open their alert instead of being masked (genuine PG races,
above-point close + exactly-on-point hold; concurrent
receive-vs-cancel exactly one outcome). Migration 000034
rollback is populated-safe on SQLite (transfer tables first,
FK enforcement deferred to commit during the batch-column
rebuild) and re-applies. Parent uploads PR #49 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-30 (P3-02e branch transfers, plan 4.5,
after counts merged aadf2f4: migration 000034 adds
stock_transfers/lines/allocations plus source_batch_id and
unique transfer_allocation_id on batches. Request moves
nothing; approval locks source batches FEFO, writes one
allocation per source batch preserving its individual cost,
expiry and allocated paisa value (never blended; unknown
cost stays null) and posts transfer_out — stock available at
neither branch, valued in transit at source costs. Dispatch
marks in_transit; receipt creates one destination batch per
allocation at the preserved value with source identity link
and transfer_in movements (expired-in-transit received as
expired physical stock); retried receipt finds existing
destination batches. Cancel before receipt reverses
allocations exactly onto source batches. All steps
tenant-idempotent via the cross-action registry;
inventory.transfers.manage (owner/manager, branch-assigned
actors act only on their branch's step); gates taken for both
branches in branch-id order. Low-stock alerts evaluate at
both ends. No UI yet; P3-03 suppliers next. Parent
branch/PR/Nila; no merge)

Updated: 2026-12-30 (PR #48 denied-outcome residual, no
merge: a separation-denied count approval now persists
outcome='denied' on its idempotency registry key, like the
re-review return, so a same-key retry replays the denial
even after later movements drop the trigger or a fresh
attempt has since approved — concurrent same-key retries
proven with pg_blocking_pids; only a fresh attempt can
approve the smaller figures. Sibling sweep: count approval
is the only claimed stock action that commits a non-success
outcome and throws outside its transaction; every other
claimed action (receipt, movement, expiry write-off,
shortage resolution, count open/submit/reject, serve
deduction) throws inside its transaction, rolling the claim
back with everything else, so those keys stay reusable and
carry no outcome. Parent uploads PR #48 + Nila re-review;
MH merge approval still required)

Updated: 2026-12-30 (PR #48 residuals, no merge: a count
approval returned for re-review persists that outcome on its
idempotency registry key (migration 000033 outcome), so a
same-key retry replays re-review even after later movements
drop the trigger — concurrent same-key retries proven with
pg_blocking_pids; a fresh attempt may then approve.
Unknown-cost batches stay unknown through every consumer:
serve allocation/movement/deduction total, waste, expiry
write-off and shortage allocate-resolution all record null
cost (allocations/deduction total now nullable), and unknown
write-off value needs the owner since it cannot be shown
under any threshold. Parent uploads PR #48 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-30 (PR #48 corrective, no merge: re-review
cannot be bypassed by retry — approval after a return for
re-review requires acknowledging the exact pinned
rereview_snapshot_hash, so a same-key retry or a concurrent
approver who never saw the recomputed figures is returned
again (genuine PG race, pg_blocking_pids); positive variance
with no cost basis keeps unknown-cost provenance
(source_type count_variance_unknown_cost, null movement/line
values, excluded from weighted-average basis so it never
becomes known zero or dilutes known cost; consuming it is
unknown-valued too); clock-only expiry crossings during a
count are evaluated at open/submit/approve/reject and paired
excluding/including the created batch at approval, so a
positive variance cannot mask the crossing, and a separation
denial commits the alert; FEFO orders by effective expiry
instant (earlier of expires_at and end of expiry_date,
expired first for physical count variance) instead of
expiry_date alone, so an expired batch sharing a date with
a fresh one is consumed first. Parent uploads PR #48 +
Nila re-review; MH merge approval still required)

Updated: 2026-12-30 (P3-02d stock counts, plan 4.4, after
P3-02c merged dbb5a38: migration 000032 adds stock_counts +
stock_count_lines. Opening snapshots physical expected
quantities (expired included) and the movement watermark
under the ingredient gates; at most one in-flight
(open/submitted) count per branch+ingredient via the lines'
active_key unique index. Submission reconciles post-snapshot
physical movements (shortage demand excluded) and stores
variance + weighted-average value snapshots. Approval
recomputes expected at approval, carries the counted
quantity forward by post-submission movements (target never
below zero), and posts count_variance movements only —
negative FEFO across physical batches (expired first, partly
consumed expired batches stay expired), positive as a new
batch at weighted-average cost (unknown cost basis forces
the review trigger instead of valuing at zero). Separation:
counter cannot approve own count over BDT 1,000 or 2% of
counted value; approval figures newly crossing the trigger
return the count for re-review once with pinned figures.
Reject frees the guard. inventory.counts.record
(owner/manager/cashier/kitchen), inventory.counts.approve
(owner/manager). No UI/transfers yet. Parent branch/PR/Nila;
no merge)

Updated: 2026-12-30 (PR #47 P2 residuals, no merge: expiry
during a receipt — after the pre-receipt evaluation, while the
batch insert waits — no longer masks the low-stock crossing.
Post-receipt evaluation runs excluding then including the new
batch at one shared instant, so the crossing opens then closes
(or stays open exactly on the point); genuine PG race stalls
the insert on an FK key-share against a locked ingredient row
(pg_blocking_pids) while the old batch expires. Expiry sweep
passes are bounded per branch
(MAX_EXPIRY_SWEEP_PASSES_PER_BRANCH = 10) so continuous
expiries cannot starve later branches; remainder waits for the
next hourly sweep, and the sequential-branch / withoutOverlapping
caveat is documented in code — marking/alerts may delay at very
large branch counts, allocation/availability stay correct.
Parent uploads PR #47 + Nila re-review; MH merge approval
still required)

Updated: 2026-12-30 (PR #47 P2 corrective, no merge: expiry
crossings by the clock alone are no longer missed — receipt
evaluates the pre-receipt state under the gate before its
quantity can mask a crossing (open then close, exactly-on-
point stays open; replays evaluate too), and the expiry
sweep repeats gated due-only passes until a snapshot finds
nothing due, so a batch expiring after the snapshot while
the sweep waits on locks is marked and evaluated in the
same call. Alert close records the decision availability
snapshot instead of recomputing on a later clock (a batch
expiring while closing blocks on the alert row previously
recorded closed_available below the point); availableMilli
and each sweep pass use one instant for cutoff + re-check.
Parent uploads PR #47 + Nila re-review; MH merge approval
still required)

Updated: 2026-12-30 (P3-02c low-stock alerts, plan 4.3, after
P3-02b merged 85c0d3d: migration 000031 adds
branch_ingredient_reorder_points (unique branch+ingredient)
and stateful stock_alerts (partial unique index: at most one
open per branch+ingredient). setReorderPoint is owner/manager
(new inventory.alerts.manage) and evaluates immediately;
evaluation runs inside every availability-changing
transaction — receipt, waste/spoilage, expiry write-off and
sweep, shortage allocate-resolution, serve deduction — under
the canonical ingredient gate, so concurrent crossings open
exactly one alert. Available excludes expired batches; opens
strictly below the point, closes strictly above it, exactly
at the point changes nothing; open/close delivered via the
domain-event outbox in the same transaction. No UI, counts
or transfers yet — later P3-02 slices. Parent branch/PR/Nila;
no merge)

Updated: 2026-12-29 (PR #46 residuals, no merge: expiry sweep
is restricted to gated due-only batches — snapshot and locked
query both require branch-local expiry already passed, and the
locked query only touches snapshot ingredients, so a due batch
for an ingredient appearing after the snapshot waits for the
next sweep instead of being locked ungated (concurrent sweeps
with disjoint stale snapshots could deadlock), and not-yet-due
batches are never locked; genuine PG races prove both.
Registry backfill (migration 000030) classifies movement keys
by writing action — expiry write-off spoilage is
`expiry_writeoff`, shortage_resolution movements are
`shortage_resolution` — so legacy replays still match, and
legacy external `serve:`-prefixed keys on batches/movements/
resolutions are not backfilled, so they cannot block a future
internal serve deduction. Parent uploads PR #46 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-29 (PR #46 corrective, Nila findings fixed
in scope, no merge: shortage allocate-resolution now writes
StockAllocation rows (topping up a same-batch row) so
allocations reconcile to deduction total cost and the batch
ledger; canonical lock order everywhere is registry claim ->
ingredient gates -> shortage -> deduction -> batches ->
movements — expiry sweep takes gates before batch locks and
serve takes gates before the deduction lock, concurrent
resolutions serialise exactly-once; generic FEFO spoilage
with reason expiry/expired is rejected, expiry write-off
requires reason expiry and an actually-expired batch;
migration 000030 adds the tenant idempotency registry across
receipt/movement/expiry-writeoff/resolution/serve actions
(backfilled, serve: prefix reserved), cross-action key reuse
conflicts even concurrently; write-off thresholds are
tenant-configurable settings (inventory.waste_threshold_paisa
/ inventory.manager_writeoff_ceiling_paisa, branch override,
BDT 500/5,000 defaults) and the expiry sweep is scheduled
hourly via inventory:mark-expired-batches; migration 000029
rollback drops its indexes before columns so SQLite rollback
works. Parent uploads PR #46 + Nila re-review; MH merge
approval still required)

Updated: 2026-12-29 (P3-02b waste/spoilage, expiry write-off
and shortage resolution, plan 4.1-4.3, after P3-02a merged
9750f30: migration 000029 adds movement idempotency/group and
shortage resolution fields. recordMovement FEFO-allocates
waste/spoilage at recording time, insufficient stock rejects
whole with no shortage record; value authority per plan 11.2
(BDT 500 operational threshold for movements.record roles
incl. cashier/kitchen, inventory.writeoff above it, BDT 5,000
manager ceiling, owner above); served-item waste is one
informational zero-quantity movement linked to the deduction,
never re-deducts. Expiry write-off targets the actual expired
batch at preserved remaining value; markExpiredBatches is the
idempotent daily sweep (no movement). Shortage resolution is
explicit manager/owner: accept variance (zero movement, no
stock touched) or allocate later FEFO stock via
shortage_resolution correcting movements completing the
deduction actual cost/status; later receipts never
auto-resolve. All writes tenant-idempotent with payload-hash
conflict rejection, ingredient gates + batch locks serialise
against serves. No UI/counts/transfers/low-stock alerts yet —
later P3-02 slices. Parent branch/PR/Nila; no merge)

Updated: 2026-12-29 (PR #45 narrow P2 round, Nila CHANGES
REQUIRED at ef36557 — fixed in scope, no merge: KDS strict
stock block is now visible on the board — advance/serve-all
catch the ValidationException and show an alert explaining
the item was not served, and serve-all reports partial
completion exactly (n served, m still ready + reason) since
it is per-item atomic; Livewire assertSee + rollback tests.
Last-batch and same-item serve races now prove genuine
contention with pg_blocking_pids (lock-holder stalls serve 0
on the batch lock, serve 1 blocks behind it) instead of
forking and hoping. StockActions overflow: deduction total
cost, available-stock sum and batch allocated figures are
checked bcmath capped to int64 (total beyond int64 rolls
the serve back unchanged); cost helpers reject
zero/negative/corrupt inputs as validation errors, never
floats or negative costs. Parent uploads PR #45 + Nila
re-review; MH merge approval still required)

Updated: 2026-12-29 (PR #45 corrective, Nila CHANGES REQUIRED
at c44d0d2 — all findings fixed in scope, no merge: offset
expires_at/received_at normalised to UTC before naive storage
+ hashing, expiry re-checked with a fresh clock after batch
locks; historical pre-engine served items (served, no
deduction) retry as no-op, never deduct new stock; receipt
replay precedes expiry/deactivation validation and reason is
in the payload hash; modifier effects net as a bcmath signed
sum clamped once, overflow is a checked validation error;
canonical per-(tenant,branch,ingredient) advisory xact gates
in ingredient-id order serialise receipts against
multi-ingredient serve decisions (genuine PG race proves the
receipt blocks via pg_blocking_pids, plus expiry-while-
lock-blocked race); stock_movements.actor_membership_id is a
plain historical id, no FK — SET NULL would UPDATE the
append-only ledger and make staff undeletable; ext-bcmath
declared in composer.json/lock; receipt-expiry test frozen.
Also fixed a newly reported nette/php-generator
advisory PKSA-x6zg-wxpr-hcw1 (4.2.6 -> 4.2.7 in-constraint);
audit clean zero ignored.
Parent uploads PR #45 + Nila re-review; MH merge approval
still required)

Updated: 2026-12-29 (dependency security: 7 new advisories across
egulias/email-validator, league/commonmark, livewire (critical),
nette/php-generator, nette/utils, predis fixed by targeted
in-constraint updates only; composer.json unchanged, audit clean
zero ignored. Parent uploads PR #45; no merge)

Updated: 2026-12-29 (P3-02a stock deduction engine, plan
sections 1/3/4.1/4.2: migration 000028 stock_batches
(preserved batch_value_paisa, allocated milli/value),
append-only stock_movements (model + DB trigger, PG+SQLite),
stock_deductions (order_item unique, tenant idempotency key),
stock_allocations, stock_shortages; branches gain
inventory_strict_mode default off + timezone. Manual/opening
receipt action requires purchasing.receipts.record
owner/manager — NOT inventory.movements.record (waste ability
must not mint valued stock) and not recipes.manage (wrong
meaning); cashier receipt config stays default-off per plan
10.4. Deduction posts inside KitchenActions moveItem — the
only served transition, serveTicket funnels through it — in
the same tx after session->order->item->ticket locks, batches
locked ingredient-id order + FEFO (expiry nulls last,
received_at, id), expired excluded by branch-local date /
expires_at re-checked in tx, cumulative proportional rounding
bcmath (Fixtures A/B/E2 exact), wastage_bp ceil to milli +
versioned modifier add/remove (remove clamps 0) x item qty,
missing recipe = no_recipe deduction, uncovered = shortage
movement (batch null, negative demand, excluded from physical
reconciliation) + unresolved stock_shortages, strict mode
read fresh in tx and aborts serve atomically, retried serve
exactly-once (legacy served-without-deduction posts on
retry). No UI/counts/transfers/waste/shortage-resolution —
later P3-02 slices. Local: PG 384 passed/1 skipped/1,902
assertions, SQLite 353 passed/32 skipped/1,766, Pint pass,
Larastan clean. Parent uploads; no merge/deploy)

Updated: 2026-12-27 (OpenSpout exception RETIRED: openspout
4.33.0 -> 4.33.1 backport fix, config.audit.ignore removed,
scripts/security-audit.sh now unfiltered composer audit
--locked; new carbon advisories fixed in-constraint 3.15.2 ->
3.17.0; audit exits 0, zero advisories, zero ignored. Parent
uploads PR #44; no merge)

Updated: 2026-12-25 (PR #44 remaining P1: recipe child mutation
now serializes against publication — migration 000027 trigger
locks parent version row(s) SELECT FOR UPDATE in deterministic
id order on reparent; publish already locks the version row, so
a child UPDATE/INSERT either commits before publication or is
rejected after it. Genuine PG publish-vs-line-update,
line-insert and effect-update races x3, red before, green after.
Parent uploads; no merge/deploy/Phase 4)

Updated: 2026-12-25 (PR #44 corrective, Nila REQUEST CHANGES:
unique (tenant, product, variant) DB index + concurrent-create
domain error; published/superseded recipe children immutable at
DB trigger level incl. inserts, reparent original+target and bulk
writes, pinned order composition tested; named-variant recipes
explicitly REJECTED this slice — no variant selection on order
lines yet; order recipe snapshots resolve in ONE query, publish
race pins one composition; modifier effects must apply to the
recipe product or its category (MenuService scope), incompatible
clone rejected not remapped; UnitConverter checked exact
arithmetic, overflow rejected. Security: MH option 1
2026-12-25, exception exactly PKSA-fzw3-cjhk-3239 / openspout
4.33.0, expires 2027-01-08, enforced fail-closed by
scripts/security-audit.sh in CI. Parent uploads; no
merge/deploy/Phase 4)

Updated: 2026-12-25 (Phase 3 implementation authorized by MH;
P3-01a ingredients & recipes backend slice: ingredients,
recipes, immutable recipe_versions with draft->published->
superseded, recipe_version_lines, versioned
modifier_recipe_effects, exact milli-unit conversion,
inventory.recipes.manage owner/manager, one published version
partial unique index PG+SQLite, order_items.recipe_version_id
snapshot in PlaceOrder covering POS/QR/online, missing recipe
null. Theoretical cost snapshot null until reference costs
exist (P3-02/03) — incomplete, never zero. Recipe cloning
included. No admin UI in this slice — recipe editor is the
next slice. No merge/deploy/Phase 4)

Updated: 2026-12-25 (MH chose documented exception: composer.json config.audit.ignore lists only PKSA-fzw3-cjhk-3239 — OpenSpout reader DoS, app/Filament writer-only, no import; remove when Filament allows openspout 5.16.1+. Same audit found new predis + eloquent-power-joins advisories, fixed in-constraint: predis v3.8.2, eloquent-power-joins 4.4.1. composer audit --locked exits 0, only the one ignored advisory. Parent uploads/merges PR #43)

Updated: 2026-12-24 (QA round 7 bounded on PR #43, HOLD
merge/deploy: collectCashForOrder rechecks the idempotency
key after the cash-session lock — concurrent same-key
retries return the winner's collected amount, exactly one
payment, register expected exact (genuine PG race red
loser=0, green 3x). Sibling sweep: requestRefund rechecks
under the invoice lock; recordPayment/PlaceOrder already
recheck/catch unique. Loyalty earn reads the award rate
ONCE — points and award_rate_snapshot always agree under a
concurrent settings change; later refund reconciles at the
original rate (settings-stub regression red snapshot=5 vs
points rate 2). Redeem/discount settings also read once.
Legacy limitation documented: pre-000024 earn rows have null
snapshot, original rate unknowable, refund falls back to
current rate; local demo+test DBs and seeders hold ZERO
legacy earn rows (checked 2026-12-24). Local: PG 342
passed/1693 assertions (first run 23 Vite-manifest failures,
build + rerun green), SQLite 318 passed/24 skipped/1606,
Pint pass (286 files), Larastan clean, Playwright 56 Visual
CI passed. Security unchanged: OpenSpout only, wait
upstream, no exception, required-check pending MH sudo. No
merge/tag/deploy/Phase 3)

Updated: 2026-12-24 (QA round 6 bounded on PR #43, HOLD
merge/deploy: P1 online cash collection is now ONE cash-first
aggregate action (BillingActions::collectCashForOrder: cash
session -> invoice IDs -> order -> branch -> customers,
balances reselected/revalidated under lock, idempotent per
key, bill-changed instruction instead of under-collecting);
board wrapper no longer locks invoice/order before the cash
lock. Genuine PG races board-vs-POS collection and
board-vs-cash-refund 3x each: exactly one collector, no
deadlock/double collection, register expected exact. P2
loyalty earn reconciles to net-spend target on every later
refund (whole 100s of net collected at award rate snapshotted
on earn row, additive migration 000024; pay400/refund400/
collect600/refund100 and pay1000/refund500 both retain 5;
net 99 keeps no point; redemption restore stays proportional
and independent). P2 mixed VAT tracking: inclusive/exclusive
VAT summed and rendered as separate rows, snapshot totals
unchanged. Mixed-order partially-covered even-split fixture:
blank split blocks, normal billing exact-copies, live total
reconciles. Local: PG 339 passed/1682 assertions, SQLite 316
passed/23 skipped/1599, Pint pass (285 files), Larastan
clean, Playwright 56 Visual CI passed. Security unchanged:
OpenSpout only, wait upstream, no exception, required-check
pending MH sudo. No merge/tag/deploy/Phase 3)

Updated: 2026-12-24 (QA round 5 on PR #43, HOLD merge/deploy:
P1-1 online collection/handover/tracking aggregate every live
invoice by balance + residual coverage (100/40/40 collectable
online, paid+unpaid siblings both orders, void/reissue totals
current). P1-2 partial historical supersession BLOCKED when an
untouched remnant carries discount value — deliberate
whole-partition repricing or blank preservation only, no silent
sibling discount loss (complimentary-only remnants do not
block); policy A 557.86 intact. P1-3 lock hierarchy unified:
kitchen session -> order -> item -> ticket item with
voided/cancelled guards; payment cash session -> invoices ->
orders -> branch -> customers (payment insert after branch
lock, implicit FK KEY SHARE inversion removed; idempotency
recheck under invoice locks); issuance session -> orders ->
items -> branch. PG races KDS-vs-void, KDS-serve-vs-issuance,
payment-vs-residual-issuance 3x each, no deadlock. P2: item
void allowed after full refund (zero-net settled history,
immutable rows); order payment cache refreshes on
issuance/void/reissue/split and customer review UI reads
dynamic settlement; loyalty earn is net-spend based
(allocations minus refunds at settlement, both refund
sequences earn equally); unmatched historical complimentary
line retained exactly once; receipt footer null snapshot
preserved; explicit-discount semantics documented in POS copy.
Local: PG 332 passed/1638 assertions, SQLite 311 passed/21
skipped/1563, Pint pass (283 files), Larastan clean,
Playwright 56 Visual CI passed. Security unchanged: OpenSpout
only, wait upstream, no exception, required-check pending MH
sudo. No merge/tag/deploy/Phase 3)

Updated: 2026-12-24 (QA round 4 on PR #43, HOLD merge/deploy:
P1-1 partial collection refunded in full keeps its collectible
balance visible — status partially_refunded (refunded only when
nothing collectible remains), POS outstanding lists and order
cancellation decide by balance + payment/refund history, never
status alone; 100/40/40 collect-remaining + closure tested.
P1-2 item void takes the session -> order -> item hierarchy and
the same financial guard as cancellation: invoiced items cannot
be voided under a live bill (PG void-vs-issuance race). P1-3
historical lineage via invoices.superseded_by_invoice_id
(additive migration): reissue consumes, explicit repricing
supersedes, obsolete discounts never resurrect; splits block
unresolved historical residuals with a cashier instruction
(policy A 557.86 preserved); POS item selection shows residual
quantities; unmatched historical discount loss stops blank
billing until deliberate explicit repricing. P1-4 loyalty
attribution pinned on split/copy/reissue invoices, pinned at
earn, refund reversal falls back to journal owner. P1-5 order
payment status aggregates every live invoice covering the
order incl. residual coverage; review eligibility aggregate.
Additional: cash session row locked before cash payment/refund
(close-vs-payment and close-vs-refund PG races, expected cash
reconciles); complimentary-only historic invoice copied beside
positive invoice; snapshot copy preserves VAT mode/rate +
service-rate metadata; zero-total paid cancellation directs to
void; discount input resets on transaction switch, deliberate
zero preserved within transaction; takeaway policy A checkout
keeps sibling context under crowded branch list. Locking
hierarchy: cash session -> refund -> invoices ID order ->
orders ID order -> customers ID order; disjoint multi-invoice
payments spanning same orders race-tested 3x, no deadlock.
Security unchanged: openspout advisory only, wait upstream, no
exception, required-check settings action pending MH sudo.
No merge/tag/deploy/Phase 3)

Updated: 2026-12-23 (P2 policy A implemented on PR #43 per MH
delegation "you know better for realworld usecase": mixed
residual + new items now issue the exact-copy historical
reissue PLUS a separate new-items invoice atomically in one
transaction (QA example ৳138.91 + ৳418.95 = ৳557.86; old
behaviour D ৳573.30 retired). Explicit discount/loyalty input
applies to the new-items invoice only when new items exist;
with no new items it still overrides the historical snapshot
(QA round 3 BLOCKER B preserved). Leftover residual touching
unmatched voided history falls back to ordinary billing.
Retry/double-submit cannot duplicate (session/item locks;
second attempt sees no billable residual). POS shows a
table-scoped outstanding-invoice list (every unpaid invoice
on the selected table, uncapped, exact totals) alongside the
branch-wide capped list; both invoices payable in either
order, closure only when financially + fulfilment complete.
Security decision: "Security audit" to be a required
branch-protection check and wait for the upstream
Filament/OpenSpout fix — no advisory exception. HOLD
merge/deploy/tag/Phase 3 pending independent review)

Updated: 2026-12-23 (QA round 3 on PR #43, HOLD merge/deploy:
BLOCKER A — issueForOrder rejects cancelled orders under the
order lock (takeaway + dining, chargeable + complimentary);
cancellation is not financial settlement: cancelling an order
on a live invoice requires void (unpaid) or full refund (paid)
first; dining order transitions lock the session before the
order so cancellation vs session issuance serializes (genuine
PG race, exactly one winner). BLOCKER B — POS blank discount
is no-override (null) so cashier void/reissue restores the
voided discounted share exactly; explicit "0" overrides and
bills ordinarily (Livewire POS regression). New complimentary
items added after a void are appended once to the reissued
receipt without changing historical totals. Loyalty P2 fixed:
deterministic lock order (invoice rows ID order, then customer
rows ID order, then journal/cache) in recordPayment/earn/
reverse/void-refund; simultaneous refunds on separate invoices
and earn/refund/redeem overlap keep loyalty_points_cache equal
to the ledger (genuine PG races; pre-fix cache was stale at 10
vs ledger 0). P2 math corrected by QA: A exact-copy + separate
new invoice = ৳557.86, B recomputed single bill = ৳557.87;
QA recommends A, MH approval pending, not implemented.
Security: "Security audit" must be made a required check in
branch protection (workflow comment does not enforce it) —
pending parent/MH GitHub-settings action; default wait for
upstream Filament/OpenSpout fix; any exception needs separate
explicit MH approval on the exact terms in docs/SECURITY.md,
not applied. No merge/tag/deploy/Phase 3)

Updated: 2026-12-23 (QA round 2 on PR #43, HOLD merge/deploy:
reissuance scope now prioritizes the order when supplied — a
sibling order's complimentary line is no longer copied into a
single-order invoice (red/green regression); voided items and
cancelled-order items are out of reissuance scope and cancelled
orders are not billable; CI `composer audit` moved to a separate
required "Security audit" job that still fails on the openspout
advisory so Pest jobs finish independently — no suppression;
advisory verified: reader DoS fixed only in openspout 5.16.1+,
4.x unpatched, filament/actions ^4.23 blocks upgrade, reader
path unreachable in app/vendor — disposition pending MH, see
docs/SECURITY.md; P2 recommendation A (৳557.86; B ৳557.87) awaiting MH
policy approval, not implemented; no merge/tag/deploy/Phase 3)

Updated: 2026-12-23 (QA corrective, PR/CI PENDING: complimentary
zero-price lines no longer crash exact residual reissuance on
even-split/item-split/single-order paths; payRefund locks the
invoice row so concurrent refund payments keep cache/status/
version/loyalty consistent — genuine PG race test; mixed
residual+new-item discount loss reproduced with exact figures,
policy decision pending MH; production release hold until
independent review; no Phase 3/tag/merge; note: new
openspout advisory PKSA-fzw3-cjhk-3239 (2026-12-23, transitive
via filament/actions, no fixed 4.x yet, app has no ODS/XLSX
reader usage) will fail CI `composer audit` until upstream
fix or an MH-approved advisory ignore)

Updated: 2026-12-23 (v1.0.0 released on main `ec1496a`; README
rewritten for the public repository — v1 features, demo accounts,
testing/CI, Phase 3 roadmap)

Updated: 2026-12-23 (PR #40 merged `358ab53`; main CI #316
failed both PHP jobs on a time-dependent peak-hours test —
seeded demo orders land in the asserted empty hour when CI
runs at 07:00 Dhaka — fixed in this change by isolating the
test on a past business date, PR #41, CI run #317 green)

Updated: 2026-12-22 (**Dinevara v1 merged to `main` and
CI-green**; repository public; main CI run #310
(`51081964422`) green at `cecef2f`; v1 technical
implementation officially accepted by MH on 2026-12-20,
Phase 3 design frozen 2026-12-21 — design only,
implementation not authorized; v1.0.0 not tagged yet)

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
  Corrective PR: #39 (https://github.com/immoazzem/dinevara/pull/39),
  CI run #311 (`51089901840`) green — PHP 8.5/8.6 PostgreSQL,
  Redis resilience, backup/restore, Playwright screenshots. v1.0.0 not tagged yet; Phase 3 design
  remains frozen, implementation not authorized.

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

## Phase 2B status

- [x] P2B-01 QR guest flow (signed table links, cart, modifiers,
  idempotent submit, tracking, waiter/bill calls) — PR #27
- [x] P2B-02 Full KDS (station boards, expo, timers/escalation,
  sound, 86 action) — PR #28
- [x] P2B-03 Reverb realtime (tenant/branch channels, auth,
  polling fallback, connection badge) — PR #29
- [x] P2B-04 Floor plan (visual tables/zones/states, session
  actions from plan) — PR #27
- [x] P2B-05 Portfolio release (staging demo, README, screenshots,
  demo script, restore drill) — PR #30 (merged 2026-12-22,
  `3969a75`; public deployment pending MH approval)
- [x] Additional (no specification task ID): product-editor
  improvements (dietary tags, allergens, verification) — PR #26
- [x] Phase 2B audit (`docs/PHASE-2B-AUDIT.md`) — conditionally accepted
  2026-12-18; corrective pass: QR guest session binding with revocation
  on rotation/closure/transfer/merge, per-action Livewire authorization,
  fingerprint-stable QR submission keys + partial unique indexes +
  PostgreSQL concurrency tests, floor-plan merge interface, real-Reverb
  local verification (11/11), corrected E2E payment assertions.
  Locally verified on PostgreSQL 16 (172 tests / 765 assertions);
  CI verification pending until the GitHub Actions billing block clears.

## Phase 2C status

- [x] P2C-01 Customer accounts (OTP phone-first auth, addresses,
  history/reorder) — PR #32
- [x] P2C-02 Online pickup/delivery ordering (zones/fees/minimums,
  token tracking) — PR #33
- [x] P2C-03 Reservations + waitlist (seat→linked session) — PR #34
- [x] P2C-04 Loyalty (earn once per paid invoice, 100pts=৳50, void
  refunds) + verified reviews — PR #35
- [x] P2C-05 Management reports + CSV — PR #36
- [x] P2C-06 v1 audit + evidence — PR #37
- [x] Phase 2C corrective pass (MH conditional acceptance
  2026-12-20, ten items): atomic online checkout; loyalty
  redemption capped to absorbable blocks with explicit
  shared-table redeemer and refund/void reversal; reservation
  table locking with PostgreSQL forked concurrency tests;
  atomic single-use OTP with rate limits and production
  fail-closed sender; `billing.charge` on cash collection plus
  delivery-zone/review policies; completion guards and
  paid+completed review eligibility; invoice-line reporting
  reconciliation with branch-local peak hours; full tracking
  financial breakdown; wide-layout dashboard/boards with E2E
  visual-regression assertions. Revised audit:
  `docs/PHASE-2C-AUDIT.md` §7; consolidated matrix:
  `docs/V1-ACCEPTANCE-MATRIX.md`. Locally verified (PostgreSQL +
  SQLite suites, Reverb 11/11, Playwright E2E); CI pending.
- [x] Phase 2C final focused pass (independent review round 2,
  2026-12-20): split-bill quantities count once in item/category
  reporting; refunds group by branch business date (timezone +
  04:00 cutoff) with sale-date vs refund-date reconciliation;
  POS clears customer phone/loyalty points on every transaction
  change; delivery-zone branch assignment enforced in form,
  validation and pages with Filament create/edit tests. Audit
  §7.13; regressions in `tests/Feature/Phase2cFinalPassTest.php`.
  Ships on PR #38 (`phase-2c-corrective`).
- [x] Phase 2C final corrective pass (independent review
  round 3, 2026-12-20): POS `billing.charge` enforced
  server-side on bill/split/pay with unauthorized controls
  hidden; branch ownership on table/invoice/payment selection
  and `recordPayment` allocations; `selectInvoice()` clears
  customer loyalty state; acceptance-matrix documentation
  corrections. Audit §7.14; regressions in
  `tests/Feature/Pos/PosAuthorizationTest.php`. Ships on
  PR #38.
- [x] Phase 2C financial-control corrective pass
  (independent review round 4, 2026-12-20): cash register
  authorization per spec section 10 (`cash.open`/`cash.count`
  for cashiers, `cash.close`/`cash.movements` manager-only,
  `cash.zreport` restricted, branch ownership, recorded
  counts before manager close-out); takeaway invoice
  reopening derives context from the invoice and never
  touches an unrelated table; original P2B specification
  task IDs restored. Audit §7.15; regressions in
  `tests/Feature/Pos/CashAuthorizationTest.php` and
  `tests/Feature/Pos/TakeawayInvoiceReopenTest.php`. Ships
  on PR #38.

## Next task

v1 technical acceptance is recorded; v1 functionality is
frozen. **Phase 3 design frozen**: MH approved and froze
the Phase 3 engineering design at commit `be93273` on
2026-12-21 (ADR-0012), including the operating-policy
defaults and permission decisions in plan section 11. No
further planning rounds unless a material contradiction
appears. Implementation is **not authorized**: it begins
only after the v1 stack merges on green CI and MH
explicitly authorizes it. MH reviews
`docs/V1-RELEASE-READINESS.md` (v1 release-readiness
checklist). When GitHub Actions
minutes reset (2027-01-01) or MH raises the budget / provides
a runner, CI runs on the open stack and PRs merge only on
green checks, in order #31 → #30 → #32 → #33 → #34 → #35 →
#36 → #37 → #38. Phase 3, hosting purchases, billing changes
and public deployment stay blocked until MH explicitly
approves; public release approval is separate from technical
acceptance.

## Known limitations

- Split-by-items supports two guests in the POS UI; the billing engine
  itself supports arbitrary item groups.
- Print views are verified as rendered HTML (80mm layout), not on
  physical thermal hardware.
- Screenshot evidence is captured at 1440×900 desktop and 390×844
  mobile; other viewports are overflow-asserted but not pictured.
- Realtime requires Reverb + a queue worker; without them the UI
  degrades to polling with a visible badge (verified locally).
- QR guest identity is the browser session bound to one dining
  session and token generation; a new device must rescan the table QR.
- Redis queue survival is proven for connectivity outages with data
  retained; dataset-loss survival requires production AOF persistence
  (ADR-0011). Cache failover keeps sessions and cache available during
  outages (ADR-0009).
- Local scaffolding PHP is a static 8.5.8 build (bulk, includes intl);
  CI verifies the real 8.5/8.6 latest patches.
