# Security

## Tenancy isolation

Tenant scoping is enforced in the model layer (`BelongsToTenant`) and at the
HTTP boundary (`tenant.resolve` + `tenant.member` middleware). Isolation is
tested with two tenants sharing slugs and settings keys, including tenant
switching and Filament panel access. Platform admins bypass membership
but still require a resolved tenant; the platform panel is separate and
platform-admin only (hidden in single-tenant mode).

## Auth

Staff sign in with email/password (Livewire login, session auth).
Authorization is the spec section 10 role matrix enforced through gates
and policies, plus branch assignment: a membership pinned to one branch
cannot act on another. PIN fast-switch re-authenticates the acting
membership on shared terminals; PINs are stored hashed (`pin_hash`),
failed attempts are logged, and every switch writes an audit event to
the domain-event outbox. Customers get tenant-scoped accounts in
Phase 2C. Passwords are hashed (Laravel defaults); demo seed passwords
and PINs exist only in local/testing seeds and must never be used in
production.

## Secrets & data

No secrets in git; `.env` is local. No real customer data in seeds or tests.
PHP runs the latest stable patch; CI runs `composer audit` on every push.

## Backups

Phase 0 baseline: nightly `pg_dump` + restore drill verified in CI
(restored counts and relationships asserted); object-storage backups and
PITR arrive with hosting (P0-10).


## QR guest sessions (Phase 2B corrective pass)

A QR scan binds the guest's browser session to one dining session
and one token generation (`QrGuestBinding`). Every guest action
and tracking request revalidates the table, the current token hash
and the bound session. Rotating a table token, closing the
session, transferring it or merging it into another revokes guest
actions and realtime channel access immediately; a previous guest
can never reach a later session at the same table. The closed
session stays visible to its own guest as a read-only summary.
Livewire identifiers for tenant/table/order are locked and
re-derived server-side; KDS and floor-plan actions enforce
role abilities (`kitchen.operate`, `floor.session`) and branch
scope on every call.


## Second corrective pass (2026-12-20)

- Guests bind to the active dining session at QR scan time,
  before their first order. A browser scanned while no session
  exists binds to the first session opened after the scan; if a
  post-scan session has already ended, the binding is revoked
  and a rescan is required — no silent inheritance of a
  subsequent session.
- QR submission uses one stable UUID per logical order: retries
  and concurrent submits reuse it (the original order is
  returned), and it rotates after a confirmed success so an
  intentional identical repeat order is a new order.
- Session merges are rejected while either session has an issued
  (non-voided) invoice, so no outstanding balance can be
  bypassed or stranded by a merge.


## Third corrective pass (2026-12-20)

- The QR submission UUID is client-bound: it travels with the
  browser's component state and is rotated only in a success
  response the browser receives. A lost response therefore
  cannot turn a retry into a duplicate order.

## Dependency advisory disposition — openspout (2026-12-23, QA round 2)

Advisory GHSA-84qc-g7hh-cwgg / PKSA-fzw3-cjhk-3239 (high, no CVE,
reported 2026-12-23): ODS/XLSX *readers* — unbounded attributes in
a crafted file (`text:c` repeated spaces → `str_repeat()`; XLSX row
`spans` → `array_fill()`) cause memory-exhaustion DoS in the reading
process. Affected `>=3.4.0,<=5.16.0`; fixed in 5.16.1+ only — the
3.x/4.x lines will not receive a fix.
Source: https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg

Exposure in Dinevara: `openspout/openspout` v4.33.0 is transitive
only — `filament/filament` v5.12.6 → `filament/actions` v5.12.6
requires `openspout/openspout ^4.23`. App code has no OpenSpout,
ExportAction/ImportAction, or ODS/XLSX usage (grep of app/, routes/,
config/ clean; reports CSV is hand-rolled `fputcsv`). Vendor
Filament uses OpenSpout only as an XLSX *writer*; its import path is
CSV via league/csv. The vulnerable reader path is therefore not
reachable as inspected. This changes only if untrusted ODS/XLSX
import is ever added.

Options: (1) preferred — wait for Filament to allow OpenSpout
^5.16.1+ (latest Filament 5.12.7 still requires ^4.23; dry-run
updates fail on the advisory block), then update; (2) exact,
time-limited `policy.advisories.ignore-id` exception — requires
explicit MH approval after this analysis, not applied; (3) forcing
OpenSpout 5.x against Filament's constraint — not recommended
(untested writer API). No blanket audit bypass. CI runs
`composer audit --locked` as a separate required "Security audit"
job that still fails on this advisory; functional Pest jobs run
independently. Disposition pending MH.

QA round 3 gate (2026-12-23): the "Security audit" job must be
made a *required* check in GitHub branch protection now — the
workflow comment and these docs do not enforce it. That is a
repository-settings action for the owner/parent; until it is
done the gate is advisory only and merge remains on HOLD.
Default disposition: wait for a compatible upstream fix
(Filament allowing OpenSpout ^5.16.1+). A time-limited
exception would require separate explicit MH approval and
must be exact: advisory PKSA-fzw3-cjhk-3239 /
GHSA-84qc-g7hh-cwgg only, locked version 4.33.0 only, 14-day
expiry enforced in CI, no untrusted ODS/XLSX reader path,
reasonable process memory limit, raw audit evidence retained,
all other findings still blocking. Recheck on every
dependency update; remove immediately when a compatible fix
arrives. No forced unsupported 5.x, no global audit bypass.
Exception NOT applied.

QA round 4 (2026-12-24): disposition re-confirmed by reviewer —
raw CI log + lockfile show the single OpenSpout advisory
(GHSA-84qc-g7hh-cwgg / PKSA-fzw3-cjhk-3239); symfony/yaml is
not installed (earlier log reading corrected). MH chose WAIT
FOR UPSTREAM: no ignore-ID, no bypass, no forced incompatible
upgrade. Security audit stays red as the release gate; make it
a required branch-protection check when MH completes GitHub
sudo verification.

QA round 5 gate (2026-12-24): raw audit still confirms exactly
one advisory (OpenSpout GHSA-84qc-g7hh-cwgg /
PKSA-fzw3-cjhk-3239); Symfony YAML is not installed. MH
decision remains WAIT FOR UPSTREAM, no exception, no
ignore-ID, no forced incompatible upgrade. Security audit
stays red as the release gate; make it a required
branch-protection check after MH sudo verification.

QA round 6 gate (2026-12-24): disposition unchanged — single
OpenSpout advisory, WAIT FOR UPSTREAM, no exception, no
ignore-ID, no forced incompatible upgrade. Security audit
stays red as the release gate; required branch-protection
check still pending MH sudo verification.

QA round 7 gate (2026-12-24): disposition unchanged — single
OpenSpout advisory, WAIT FOR UPSTREAM, no exception, no
ignore-ID, no forced incompatible upgrade. Security audit
stays red as the release gate; required branch-protection
check still pending MH sudo verification.

Exception applied (2026-12-25, MH chose option 1):
`composer.json` `config.audit.ignore` now lists exactly one
advisory, PKSA-fzw3-cjhk-3239 (GHSA-84qc-g7hh-cwgg). Rationale
unchanged from the analysis above: the flaw is a memory-
exhaustion DoS in the ODS/XLSX *readers*; Dinevara has no
OpenSpout/import usage and Filament uses OpenSpout only as an
XLSX writer, so the reader path is not reachable as inspected.
No other advisory is ignored and there is no blanket bypass:
the same audit run surfaced new predis (PKSA-9dc3-9gw5-3ypy,
PKSA-hqv4-17sz-1xjt) and eloquent-power-joins
(PKSA-tkkk-wfhx-zrgy) advisories, fixed by in-constraint
updates (predis v3.8.2, eloquent-power-joins 4.4.1), after
which `composer audit --locked` exits 0 reporting only the
one ignored advisory. Remove the ignore and update as soon as
Filament allows openspout 5.16.1+; recheck on every dependency
update. Adding any untrusted ODS/XLSX import voids this
exception until re-reviewed.

Exception scope and expiry (2026-12-25, PR #44 corrective): MH
chose option 1 on 2026-12-25. The exception covers exactly one
advisory, PKSA-fzw3-cjhk-3239 (GHSA-84qc-g7hh-cwgg), and exactly
the locked openspout/openspout 4.33.0 (transitive via Filament,
writer-only exposure, no ODS/XLSX reader path in the app). It
expires after 14 days, on 2027-01-08. CI enforces this in
scripts/security-audit.sh: the job fails closed if the date has
passed, if config.audit.ignore is anything other than exactly
that one advisory, if the locked openspout version differs, or
if composer audit reports any other advisory. Before expiry:
update as soon as Filament allows openspout 5.16.1+ and remove
the ignore, or renew only with fresh explicit MH approval.

Exception retired (2026-12-27): openspout/openspout v4.33.1
backports the reader-DoS fix on the 4.x line Filament allows
(^4.23), so the lock was updated 4.33.0 -> 4.33.1 and the
config.audit.ignore entry for PKSA-fzw3-cjhk-3239 was removed
entirely — no exception, no expiry. scripts/security-audit.sh
is now an unfiltered `composer audit --locked`. The same audit
surfaced two new nesbot/carbon advisories (PKSA-b3p7-s4gx-q5h5,
PKSA-nd2j-dhbc-377c, reported 2026-12-26, affected <3.17.0),
fixed in-constraint (carbon 3.15.2 -> 3.17.0), after which
`composer audit --locked` exits 0: "No security vulnerability
advisories found", zero ignored.

Dependency advisories fixed (2026-12-29): unfiltered audit
surfaced 7 new advisories across 6 packages — egulias/email-validator
(PKSA-q5t3-8g8c-p7t9, PKSA-vkg8-98zx-4wms), league/commonmark
(PKSA-xfng-ksst-nh51), livewire/livewire (PKSA-knp3-g5f8-1pwv,
critical), nette/php-generator (PKSA-x6zg-wxpr-hcw1), nette/utils
(PKSA-n1cr-865k-z8y6), predis/predis (PKSA-b9nx-czcm-7mvn).
All fixed by targeted in-constraint updates only (email-validator
4.0.5 -> 4.0.7, commonmark 2.11.1 -> 2.12.1, livewire 4.4.13 ->
4.4.14, php-generator 4.2.5 -> 4.2.6, nette/utils 4.1.6 -> 4.1.7,
predis 3.8.2 -> 3.9.0); no other lock changes, composer.json
unchanged, nothing ignored. `composer audit --locked` exits 0:
"No security vulnerability advisories found", zero ignored.

Dependency advisories fixed (2026-12-30): two new
openspout/openspout reader-DoS advisories reported
2026-12-29 (PKSA-9jxj-4k5r-h64d, PKSA-q68c-y5mx-rvtm,
affected <=4.33.1) fixed in-constraint 4.33.1 -> 4.33.2;
`composer audit --locked` clean, zero ignored.

New openspout advisory, no fixed release yet (2026-12-31,
PR #52): PKSA-ksz1-8djv-qfc9 / GHSA-2fvc-2hc6-3v92
(medium, no CVE, reported 2026-12-31T06:58:43Z) — XLSX
reader quadratic time on number formats with unclosed
brackets, affected >=3.4.0,<=4.33.2 and >=5.0.0,<=5.20.2.
Locked 4.33.2 is the latest 4.x release; filament/actions
v5.12.6 (and 5.12.7) requires openspout ^4.23, and
`composer update openspout/openspout` cannot resolve —
every version in that constraint is advisory-blocked.
Upstream fix exists only on dev-xlsx-number-format-brackets,
which is 5.x-based (readonly Style API, PHP ~8.4+); it was
tested locally, made audit exit 0 when aliased as 4.33.3,
and deliberately reverted — aliasing a 5.x codebase as
4.33.x against Filament's ^4.23 writer constraint would
misstate the version and risk untested export breakage.
`composer audit --locked` exits 1 with exactly this one
advisory, zero ignored, composer.json/lock unchanged.
Exposure as before: no OpenSpout, ImportAction/ExportAction
or ODS/XLSX usage in app/, routes/, config/ (grep clean);
Filament uses OpenSpout only as an XLSX writer, so the
vulnerable reader path is not reachable as inspected.
Disposition: WAIT for a fixed 4.33.x backport (the pattern
of 4.33.1/4.33.2) or a Filament release allowing a fixed
5.x, then update immediately; alternatively MH may approve
an exact, time-limited ignore of PKSA-ksz1-8djv-qfc9 only
(locked 4.33.2 only, CI-enforced expiry, as 2026-12-25).
No exception applied without that approval; Security audit
stays red and blocks merge meanwhile.

Exception applied (2026-12-31, MH approved): MH approved
the exact, time-limited exception the same day.
`composer.json` `config.audit.ignore` now lists exactly one
advisory, PKSA-ksz1-8djv-qfc9 (GHSA-2fvc-2hc6-3v92), and
exactly the locked openspout/openspout 4.33.2 (transitive via
Filament, writer-only exposure, no ODS/XLSX reader path in
the app — grep of app/, routes/, config/ clean). It expires
after 14 days, on 2027-01-14. CI enforces this in
scripts/security-audit.sh: the job fails closed if the date
has passed, if config.audit.ignore is anything other than
exactly that one advisory, if the locked openspout version
differs, or if composer audit reports any other advisory
(ignored or not). `composer audit --locked` exits 0 reporting
only the one ignored advisory; composer.lock unchanged.
Before expiry: update as soon as a fixed 4.33.x backport or
a Filament release allowing a fixed 5.x lands and remove the
ignore, or renew only with fresh explicit MH approval.
Adding any untrusted ODS/XLSX import voids this exception
until re-reviewed.
