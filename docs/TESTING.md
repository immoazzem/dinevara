# Testing

Pest 5 on PHPUnit 13. Feature tests use `RefreshDatabase`.

## Suites

- `tests/Feature/Tenancy/` — isolation with overlapping slugs, membership
  access, suspended-member denial, single-tenant mode, tenant switching,
  Filament panel access (tenant panel, platform panel, settings policy).
- `tests/Feature/Identity/` — staff login/logout, the role click-through
  matrix (each role reaches only its allowed surfaces), branch-assignment
  enforcement, PIN fast-switch (success, wrong PIN, audit outbox event).
- `tests/Feature/OutboxTest.php` — events dispatch only via relay; rollback
  leaves no outbox row.
- `tests/Feature/RedisFailureTest.php` — runtime outage behaviour
  (ADR-0009): with the intended runtime configuration (cache failover,
  database sessions, Redis queue) and Redis pointed at a dead port, cache
  keeps working through failover, core writes succeed, and `/health`
  reports Redis down. Recovery is asserted where a real Redis exists
  (`REDIS_AVAILABLE=1` in CI's main job). KDS/QR polling fallback is
  tested in Phase 2B, when those features exist.
- `tests/Feature/FoundationSeedTest.php` — two demo tenants + approved defaults.

## CI

GitHub Actions runs: PHP 8.5 + 8.6 matrix (composer audit, frontend
production build, Pint, Larastan, migration smoke, Horizon/Reverb boot
check, full Pest suite), a no-Redis job running the outage/tenancy/
identity suites under runtime configuration, and a backup/restore drill
verifying restored counts and relationships. Exact PHP patch versions are
printed on every run.

## Commands

```bash
vendor/bin/pest                       # full suite
vendor/bin/pest --filter=Tenancy      # targeted
vendor/bin/pint --test                # style gate
vendor/bin/phpstan analyse            # Larastan level 5
```

## Rules

Money and state-machine logic (Phase 1+) gets property-style tests:
no-double-count cash, allocation sums, transition legality. A claim of
"tested" requires a green run in evidence, never an assumption.


## Phase 2B corrective verification (2026-12-18)

- `QrSessionSecurityTest` — binding revocation on rotation,
  closure, transfer and merge; locked-property tampering; stable
  submission keys; duplicate service-request collapse.
- `ConcurrencyTest` (PostgreSQL + pcntl) — forked-connection races
  for duplicate QR orders, simultaneous session opening and
  duplicate service requests; partial unique indexes are the
  database backstop.
- `FloorMergeTest` — merges move orders and kitchen tickets;
  out-of-branch tables 404; kitchen role cannot operate the floor.
- `scripts/realtime-verify.mjs` — 11 checks against a real Reverb
  server (subscriptions, delivery, refusals, disconnect, polling
  fallback, reconnection, state recovery).
- `scripts/screenshots.mjs` — full E2E including QR payment proof:
  paid invoice, zero balance, receipt, fulfilment completion,
  table closure and zero-variance reconciliation.
- Local results while CI is billing-blocked: PostgreSQL 16 full
  suite 172 tests / 765 assertions; realtime 11/11; E2E green with
  inspected screenshots. CI rerun pending.


## Second corrective pass (2026-12-20)

- QR idempotency regressions: lost-response retry with the same
  submission UUID returns the original order; an intentional
  identical repeat after success creates a second order.
- Merge financial-integrity regressions: unpaid, partially paid
  and paid invoices block merges with balances unchanged;
  voided-invoice merges proceed.
- Binding regressions: scan-time binding before any order;
  first-post-scan-session binding; ended-then-reopened sessions
  require a rescan.
- Full local re-verification (PostgreSQL, Redis, Reverb,
  Playwright) with sanitized evidence in `docs/evidence/phase-2b/`.


## Third corrective pass (2026-12-20)

- Lost-response regression: browser state retaining the original
  submission UUID retries after server commit → one order (no
  server-session reset in the test).
- Simultaneous same-UUID submissions (QR interface + forked
  PostgreSQL concurrency) → one order, one kitchen ticket set.
