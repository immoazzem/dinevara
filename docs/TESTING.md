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
