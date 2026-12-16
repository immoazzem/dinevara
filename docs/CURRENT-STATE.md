# Current State

Updated: 2026-12-16 (Phase 0 complete)

## Versions (verified)

- Laravel 13.47.0 · PHP 8.5 + 8.6 latest patches (CI matrix; local tooling PHP 8.5.8 static)
- Livewire 4.4.13 · Filament 5.12.6 · Horizon 5.52 · Reverb 1.15 · Predis 3.8.1
- Pest 5.4.0 · PHPUnit 13.4.7 · paratest 7.29 · Larastan 3.16 · Pint 1.33

## Done

- [x] P0-01 Repo + docs structure (private repo, 11 docs + specification)
- [x] P0-02 PHP gate (CI matrix 8.5/8.6 + composer audit; Pest 5 upgrade for PHP 8.6)
- [x] P0-03 Tenancy core (context, global scope, middleware, isolation tests)
- [x] P0-04 Identity & memberships (roles, platform admin, access tests)
- [x] P0-05 Queues/cache/broadcast config (Redis, Horizon, Reverb installed)
- [x] P0-06 Docs seed (this folder)
- [x] P0-07 Two-tenant foundation seeders (overlapping slugs/settings; foundation entities only)
- [x] P0-08 Backup/restore baseline (scripts + CI drill restoring 2 tenants)
- [x] P0-09 Redis failure test (local + CI job without Redis; scoped to implemented functionality)
- [x] P0-10 Hosting decision ADR-0006 (Laravel Cloud Starter for demo; Hetzner for first paying restaurant; nothing purchased)
- [x] Outbox: recorder + relay command + rollback test
- [x] Health endpoint (`/health`: database + redis status)
- [x] Push to GitHub + CI green evidence (run #48/#49) + Phase 0 audit (`docs/PHASE-0-AUDIT.md`)

## Next task

MH reviews the Phase 0 audit (with ChatGPT) and approves or requests
changes. Phase 1 (menu, tables, POS, billing) stays blocked until MH
explicitly approves the audit. No hosting purchase or deployment without
MH's explicit approval.

## Known limitations

- Local static PHP lacks ext-intl (CI installs it); local runs use
  `--ignore-platform-req=ext-intl` for Composer only.
- Filament panel is the default admin shell; tenant-aware panel tenancy is Phase 1 work.
- Files were uploaded via browser in folder batches (connector push returned
  403 for this account); commits are direct to main, no PRs yet.
