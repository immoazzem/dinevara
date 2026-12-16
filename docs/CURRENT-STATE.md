# Current State

Updated: 2026-12-16 (Phase 0 in progress)

## Versions (verified locally)

- Laravel 13.47.0 · PHP 8.5.8 static (local tooling only; CI verifies 8.5/8.6 latest patches)
- Livewire 4 · Filament 5 · Horizon 5.52 · Reverb 1.15 · Pest 4.7.8 · Larastan 3.x · Pint 1.33

## Done

- [x] P0-01 Repo + CI skeleton (GitHub Actions: test matrix + redis-failure job)
- [x] P0-02 PHP gate (CI matrix 8.5/8.6 + composer audit)
- [x] P0-03 Tenancy core (context, global scope, middleware, isolation tests)
- [x] P0-04 Identity & memberships (roles, platform admin, access tests)
- [x] P0-05 Queues/cache/broadcast config (Redis, Horizon, Reverb installed)
- [x] P0-06 Docs seed (this folder)
- [x] P0-07 Two-tenant foundation seeders (overlapping slugs/settings)
- [x] P0-08 Backup/restore baseline (`scripts/backup.sh`, `scripts/restore.sh`, CI backup-drill job restores and verifies 2 tenants)
- [x] P0-09 Redis failure test (local + CI job without Redis)
- [x] P0-10 Hosting decision ADR-0006 (Laravel Cloud Starter for demo; Hetzner for first paying restaurant)
- [x] Outbox: recorder + relay command + rollback test
- [x] Health endpoint (`/health`: database + redis status)

## Remaining in Phase 0

- [ ] Push to GitHub, CI green evidence, Phase 0 audit for MH approval

## Next task

Push, verify CI, then write the Phase 0 audit.
Phase 1 stays blocked until MH approves the audit.

## Known limitations

- Local static PHP lacks ext-intl (CI installs it); local runs use
  `--ignore-platform-req=ext-intl` for Composer only.
- Filament panel is the default admin shell; tenant-aware panel tenancy is Phase 1 work.
