# Testing

Pest 5 4 on PHPUnit. Feature tests use `RefreshDatabase`.

## Suites

- `tests/Feature/Tenancy/` — isolation with overlapping slugs, membership
  access, suspended-member denial.
- `tests/Feature/OutboxTest.php` — events dispatch only via relay; rollback
  leaves no outbox row.
- `tests/Feature/RedisFailureTest.php` — core writes + health endpoint with
  Redis unreachable, scoped to Phase 0 implemented functionality (v3.1
  requirement; mirrored by the CI redis-failure job). KDS and QR
  polling-fallback behaviour is tested in Phase 2B, when those features exist.
- `tests/Feature/FoundationSeedTest.php` — two demo tenants + approved defaults.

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
