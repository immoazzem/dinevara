# Phase 2B Audit — QR Ordering, KDS, Realtime, Floor Plan, Portfolio Release

Date: 2026-12-18 · Prepared for MH's independent review (ChatGPT + Muse
workflow). Phase 2A was officially accepted by MH on 2026-12-18 following
independent ChatGPT review; Phase 2B was approved to begin immediately.
Phase 2C, hosting purchases and production deployment were not started.

## 1. What was built

### Product editor improvement (PR #26, merge 57e0b6c)
- Filament product editor: dietary-tags multi-select (vegetarian, vegan,
  halal, gluten-free, nut-free, dairy-free), allergens multi-select
  (egg, milk, gluten, nuts, peanut, soy, fish, shellfish, sesame), and
  an "Allergen information verified" toggle whose helper text explains
  the public "ask staff" state. Table shows dietary/allergen badges and
  the verification state.
- Demo menu seeds dietary tags; a feature test proves a product created
  in the editor is found by the public dietary filter.

### Secure QR table ordering (PR #27, merge d64568f)
- Guest flow at `/t/{tenant}/{table}?k={token}`: the token is verified
  against the SHA-256 hash at rest; the verified table is bound to the
  browser session. Rotating a token in Admin invalidates old links
  (tested).
- Branch menu with server-authoritative prices and honest allergen
  chips; modifier sheet validated by the same pricing service as POS;
  cart; submit through the shared PlaceOrder action (channel `qr`)
  with a session-held idempotency key (double-submit tested) and a
  per-table/IP rate limit.
- Sessions: staff-opened by default (spec §21.2); tenant setting
  `qr_auto_open_sessions` enables auto-open (demo tenant on).
- Live tracking at `/t/{tenant}/{table}/track`: status timeline
  (received → preparing → ready → served), per-item states, session
  orders, waiter-call and bill-request buttons. Service requests are
  idempotent while open; a bill request also moves the session to
  bill-requested.
- Admin QR action shows the full table URL once at generation.

### Interactive floor plan (PR #27)
- `/staff/floor-plan`: tables positioned by stored coordinates, zone
  filter, live states (free / occupied / bill requested / settling),
  waiter-call badges. Selected-table actions: open session, request
  bill, transfer to a free table (branch-constrained), close (refused
  with the domain message while fulfilment or payment is incomplete),
  open in POS. Service requests can be acknowledged/completed here.

### Full KDS (PR #28, merge 0dfee55)
- Station boards (All / Kitchen / Grill / Drinks bar) and an Expo
  board grouping by table session with readiness counts and
  serve-all-ready.
- Ticking elapsed timers with amber/red escalation from tenant
  settings (`kds_amber_minutes` 8, `kds_red_minutes` 15); new-ticket
  WebAudio beep with sound toggle; rush priority bump (sorts first,
  RUSH badge).
- 86 and restore from the KDS (ability `menu.86`): an 86'd item
  disappears from QR/POS menus immediately and shows "আজ নেই" on the
  public menu; already-placed items are unaffected (tested).

### Realtime with polling fallback (PR #29, merge 9f24491)
- Events `order.placed`, `ticket.updated`, `service.request`
  (broadcast after commit; IDs + minimal payloads; clients refetch
  authoritative state) on private channels
  `tenant.{id}.branch.{id}` (staff) and `qr-session.{id}` (guest).
- Channel authorization: staff need an active membership of that
  tenant (branch-bound memberships only their branch); guests need
  the browser session's verified QR table binding (custom
  `qr-guest` guard). Cross-tenant and unverified-guest denial tested.
- Echo client activates only when Reverb keys are configured; KDS,
  floor plan and guest tracking keep 5s polling and show a
  connection badge (realtime/polling, Bengali on guest pages).

### E2E evidence + portfolio release (PR #30, open)
- `scripts/screenshots.mjs` now runs the full flow in a real
  browser: QR menu → modifier cart → submit → tracking → KDS
  advance → expo serve → guest sees served → bill request → floor
  plan → POS invoice + payment, with assertions at every step and
  screenshots (qr-menu-mobile, qr-cart-mobile, qr-tracking-mobile,
  kds-stations, kds-expo, qr-tracking-served, floor-plan,
  pos-qr-payment, product-editor-tags).
- Portfolio README (features, screenshots, demo run guide, demo
  credentials), `docs/DEMO-SCRIPT.md` (5-minute walkthrough),
  `docs/RESTORE-DRILL.md` (procedure matching the CI drill).

## 2. Verification evidence

| PR | Scope | CI run | Tests (PHP 8.5) | Merge |
|---|---|---|---|---|
| #26 | Product editor | 50208567633 | 141 passed / 644 | 57e0b6c |
| #27 | QR + floor plan | 50214379124 | 150 passed / 688 | d64568f |
| #28 | Full KDS | 50223740964 | 154 passed / 702 | 0dfee55 |
| #29 | Realtime | 50240548055 | 159 passed / 712 | 9f24491 |
| #30 | E2E + portfolio | 50246828826 | blocked (see §4) | open |

Main-branch CI was green after PRs #26–#28 (runs 50211401193,
50218898063, 50239231401). Local verification on 2026-12-18: Pint
clean (221 files), Larastan no errors, full Pest suite green
(Redis-dependent tests pass with Redis running; CI remains the
authority at 159/712).

New Phase 2B tests: ProductEditorTagsTest (1), QrFlowTest (6),
FloorPlanTest (4), KdsFullTest (4), RealtimeTest (5) — token
security and rotation, modifier ordering, idempotent submit,
tracking, idempotent service requests, auto-open policy, station
filtering, expo serve-all, 86 sync to QR/public menus, rush
ordering, event dispatch and channel authorization (staff + guest),
polling fallback with the broadcast driver disabled.

A flaky-test root cause was found and fixed during PR #28: test
lookups matched both seeded tenants and PostgreSQL returned rows in
arbitrary order; lookups now order deterministically, KDS 86/restore
use the display branch, and floor-plan transfers are constrained to
the session branch.

## 3. Spec compliance notes (v3.1)

- P2B-01 QR guest flow: staff-opened sessions by default with
  optional auto-open (§21.2 decision honored); idempotent service
  requests; 86 immediate across surfaces, placed items unaffected.
- P2B-02 Full KDS: station routing by product station, expo
  readiness, timers/escalation, sound, 86.
- P2B-03 Realtime: private tenant/branch channels; events carry
  IDs and minimal payloads; polling fallback with visible badge.
- P2B-04 Floor plan: interactive table management with live
  states and service-request handling.
- P2B-05 Portfolio release: README, demo script, restore drill,
  screenshots pipeline; staging demo = documented local run (no
  hosting purchased, per phase gate).

## 4. Known limitations (stated plainly)

1. **CI billing block (account-level, not code).** After PR #29
   merged, GitHub stopped starting jobs: "recent account payments
   have failed or your spending limit needs to be increased"
   (main run 50246148206; PR #30 run 50246828826). PR #29's own CI
   was fully green (159/712), and local verification is green, but
   the E2E screenshots in PR #30 have not yet executed in CI, and
   PR #30 is intentionally unmerged until CI can run. Resolution
   is in GitHub Settings → Billing & plans (MH's decision; no
   spend was authorized or made).
2. **Realtime in CI screenshots:** the screenshots job does not run
   a Reverb server, so the E2E flow exercises the polling fallback
   path. The realtime path is covered by RealtimeTest (event
   dispatch + channel auth); a live-socket browser check should be
   added when a staging environment exists.
3. **Demo QR tokens** (`demo-t1`…`demo-t8`) are deterministic for
   the seeded demo only; production tables must rotate tokens in
   Admin (the generator already produces random tokens).
4. **Guest tracking identity** is the browser session bound at QR
   scan; a guest who switches devices must rescan the table QR.
5. Reservations remain informational (booking is Phase 2C), as
   recorded in the Phase 2A audit.

## 5. Requested decision

Phase 2B implementation is complete and verified to the extent CI
could run. Requested: (a) MH resolves the GitHub billing block so
PR #30's E2E evidence can execute and merge; (b) independent
review of this audit; (c) explicit approval before any Phase 2C
work, hosting purchase or public deployment.

---

## 6. Corrective pass (2026-12-18, after conditional acceptance)

MH conditionally accepted Phase 2B on 2026-12-18 after an
independent ChatGPT review, subject to eight corrective items. This
section records what changed and how it was verified. Because
GitHub Actions is billing-blocked (jobs do not start; no purchase
or limit change was made), corrective verification ran locally on
PostgreSQL 16, Redis, a real Reverb server and Playwright.
**Locally verified** below means executed and inspected on this
machine; **CI-verified** means a green GitHub Actions run;
**pending** means neither yet.

### 6.1 QR session security (item 1) — locally verified

Guest authorization is bound to the specific dining session and
token generation (`QrGuestBinding`): the browser session stores
{table, token hash, session}; every Livewire action and tracking
request revalidates table, current token hash and bound session.
Token rotation, session closure, transfer and merge revoke guest
actions and channel access; a previous guest can never reach a
later session at the same table. A closed session remains visible
to its own guest as a read-only summary (actions hidden, channel
denied). Evidence: `QrSessionSecurityTest` (7 tests).

### 6.2 Livewire authorization (item 2) — locally verified

Tenant/table/order identifiers are `#[Locked]` and re-derived
server-side from the guest binding. KDS actions require the new
`kitchen.operate` ability plus branch scope; floor-plan actions
require `floor.session` with branch-scoped table/request lookups
(out-of-branch ids return 404). Evidence: `FloorMergeTest`,
`RoleAccessTest`, updated `KitchenTest`, tamper test in
`QrSessionSecurityTest`.

### 6.3 Duplicate prevention (item 3) — locally verified

QR submission keys are fingerprint-stable (cart + session): a
retry of the same cart reuses the key and returns the original
order; a changed cart gets a new key. Partial unique indexes
enforce one active session per table and one open service request
per session+type at the database level. Genuine PostgreSQL
concurrency tests (forked connections, committed data) cover
duplicate QR orders, simultaneous session opening and duplicate
service requests: 3 passed on PostgreSQL 16.

### 6.4 Realtime verification (item 4) — locally verified

`scripts/realtime-verify.mjs` runs against a real Reverb server:
authenticated staff/guest subscriptions, `order.placed` and
`ticket.updated` delivery, foreign-tenant and foreign-session
refusals, no delivery while disconnected, HTTP polling fallback,
reconnection with resubscription and post-reconnect delivery —
11/11 checks passed. The realtime badge now turns live only on a
successful channel subscription (socket connect alone shows
polling), and resubscription triggers a state refresh.

### 6.5 Floor-plan merge (item 5) — locally verified

Merge interface added (target select + Merge). Merges preserve
orders, kitchen tickets, billing relationships and guest
authorization; a real bug was found by the new tests — merges
moved orders but not their kitchen tickets — and fixed. The plan
now always scopes to exactly one branch (membership branch, else
the tenant's main branch); previously an unbound owner could see
every branch's tables stacked on the same coordinates.

### 6.6 E2E script correction (item 6) — locally verified

The script now reopens the cash register before the QR payment
flow and asserts the actual paid invoice (number + total), zero
balance, receipt contents (invoice number, modifier, paid amount,
zero balance), completed fulfilment (T1 off the expo board),
successful table closure (T1 free on the plan) and correct
reconciliation (Collected grows by exactly the invoice total;
closing with expected cash gives ৳0.00 variance). Running it
locally exposed a real POS bug — billing a session the QR guest
had already marked bill-requested failed on the duplicate
transition — now fixed (`ensureBillRequested`).

### 6.7 GitHub Actions billing (item 7) — pending MH

No purchase, limit increase or billing change was made. PR #30
stays unmerged until required CI checks pass. All corrective
verification above is local; CI verification is pending the
billing resolution.

### 6.8 Evidence summary

- **Locally verified:** full suite on PostgreSQL 16 — 172 tests /
  765 assertions, 0 failed (SQLite: 166 passed, 6 skipped);
  concurrency tests 3/3; realtime 11/11 against real Reverb;
  Playwright E2E with inspected screenshots; Pint + Larastan clean.
- **CI-verified (pre-corrective):** PRs #26–#29 green (159 tests /
  712 assertions at PR #29).
- **Pending verification:** corrective code + PR #30 in CI;
  physical thermal-printer output; production Reverb operation
  (requires hosting approval).

### 6.9 Requested decision (revised)

Requested: (a) independent review of this corrective pass;
(b) MH resolves the GitHub billing block so CI can verify the
corrective PR and PR #30; (c) explicit approval before Phase 2C,
hosting or deployment. Nothing was purchased and PR #30 remains
unmerged.

---

## 7. Second corrective pass (2026-12-20) — final consolidated audit

The independent review substantially accepted the first corrective
pass and raised four remaining issues. This section is the final
consolidated Phase 2B audit: §1–§5 record the original build,
§6 the first corrective pass, §7 the remaining corrections.
Verification labels keep their §6 meaning (locally verified /
CI-verified / pending); local totals are never presented as
GitHub Actions results.

### 7.1 QR order idempotency (item 1) — locally verified

The cart-fingerprint key is replaced by a stable submission UUID:
generated before the guest submits (prepared at page load),
preserved in the browser session across retries and concurrent
submissions, and rotated only after a confirmed success. A retry
or double-submit reuses the UUID and PlaceOrder returns the
original order; an intentional repeat of the same dish uses the
rotated UUID and creates a second order. Regression tests through
the QR interface cover both: a simulated lost-response retry
(same UUID + same cart → one order) and an intentional identical
repeat (→ two orders, distinct keys, same session).

### 7.2 Merge financial integrity (item 2) — locally verified

Merges are now rejected when either session has an issued
(non-voided) invoice — unpaid, partially paid or paid — until
invoice transfer is supported. The guard runs inside the merge
transaction under row locks, before any order or ticket moves, so
no outstanding balance can be bypassed through a merge and no
invoice can be stranded on a closed session. Tests cover unpaid,
partially paid and paid invoices (merge rejected, balances and
attachments unchanged) and a voided invoice (merge proceeds;
the voided invoice remains as history on the source session).

### 7.3 QR session binding (item 3) — locally verified

Guests bind to the table's active dining session at scan time,
before their first order, so tracking and realtime authorization
work immediately. A browser scanned while no session exists binds
to the first session opened after the scan; if a post-scan
session has already ended, the binding is revoked and the guest
must rescan — a previously scanned browser can never silently
inherit a subsequent session. Tests cover scan-time binding,
first-post-scan-session binding, and the ended-then-reopened
inheritance refusal.

### 7.4 Verification evidence (item 4)

Complete local verification was re-run on 2026-12-20:
PostgreSQL 16 full suite **179 tests / 798 assertions, 0 failed**
(including the new regression tests and the forked-connection
concurrency tests), SQLite **173 passed / 780 assertions**
(6 skipped), Redis up, real-Reverb verification **11/11** and
the Playwright E2E green (**42 screenshots**, visually
inspected; Visual CI validation passed). Pint and Larastan
clean.
Sanitized logs and screenshots are published in the repository
under `docs/evidence/phase-2b/` (PR #30) so the evidence is
accessible through GitHub. **Local totals are local**: GitHub
Actions verification remains pending the billing resolution;
PR #30 and PR #31 stay unmerged until required CI checks pass.
No billing settings were changed and no expenses incurred.

### 7.5 Consolidated status and requested decision

Phase 2B (product editor, QR ordering, floor plan, KDS, realtime,
E2E/portfolio) is implemented; both corrective passes are
complete and locally verified. Remaining gates, in order:
(a) MH resolves the GitHub Actions billing block;
(b) CI verifies PR #31, then PR #30; merge #31 before #30;
(c) MH's explicit approval before any Phase 2C work, hosting
purchase or public deployment. Known limitations from §4 stand
(demo QR tokens, browser-session guest identity, reservations
informational, physical printer unverified).


---

## 8. Third corrective pass (2026-12-20) — client-bound submission UUID

The merge financial protection, QR session binding and evidence
improvements were accepted. One idempotency flaw remained: the
submission UUID lived in mutable server session storage and was
rotated during the committing request, so a browser that never
received the success response would retry with the rotated UUID
and duplicate the order; the regression test also simulated the
retry by manually restoring the server session value.

Fix: the submission UUID is now bound to the logical client
request. It is held in the QrMenu component state the browser
carries (generated at page load, sent with every submission) and
is never stored in or read from the server session. The server
rotates it only inside the success response: a browser that
receives the response starts its next intentional order with a
fresh UUID, while a browser that never receives it still holds
the original UUID and its retry is deduplicated by PlaceOrder.

Regression coverage (no server-session manipulation anywhere):
- Lost response: the browser submits with its client-held UUID;
  the server commits; the retry submits from browser state that
  still carries the original UUID → exactly one order.
- Intentional repeat: after receiving the success response
  (rotated UUID), ordering the same dish again → second order.
- Simultaneous same-UUID submissions through the QR interface →
  exactly one order and one kitchen ticket set; the forked
  PostgreSQL concurrency test asserts the same at the action
  level (one order, one ticket, one ticket item).

Local re-verification (2026-12-20, local totals — not CI):
PostgreSQL 16 **180 tests / 808 assertions, 0 failed**; SQLite
**174 passed / 788 assertions** (6 skipped); real-Reverb
**11/11**; Playwright E2E green (**42 screenshots**, inspected);
Pint and Larastan clean. Updated sanitized evidence is published
under `docs/evidence/phase-2b/` on PR #30. Everything previously
accepted remains accepted; PR #30 and PR #31 stay open until
required CI checks pass; Phase 2C remains pending MH's explicit
approval.
