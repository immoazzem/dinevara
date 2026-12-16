# Current State

Updated: 2026-12-16 (Phase 0 corrective pass complete; revised audit submitted)

## Versions (verified)

- Laravel 13.47.0 · PHP runtime 8.5 latest patch, 8.6 matrix-green (ADR-0008;
  exact patches printed by CI on every run)
- Livewire 4.4.13 · Filament 5.12.6 · Horizon 5.52 · Reverb 1.15 · Predis 3.8.1
- Pest 5.4.0 · PHPUnit 13.4.7 · paratest 7.29 · Larastan 3.16 · Pint 1.33
- Frontend: Vite 8 + Tailwind CSS 4 (`npm ci && npm run build` in CI)

## Phase 0 status (original v3.1 task definitions)

- [x] P0-01 Repo + stack scaffold (Filament admin/platform panels, PostgreSQL, Redis)
- [x] P0-02 PHP compatibility gate (8.6 matrix evidence + ADR-0007/0008)
- [x] P0-03 Tenancy core (resolution, BelongsToTenant, TenantContext, settings, single-tenant mode)
- [x] P0-04 Identity (users, memberships, branch assignments, roles/policies, PIN switch, login/logout)
- [x] P0-05 CI pipeline (Pint, Larastan, Pest, audit, frontend build, migration smoke, Horizon/Reverb boot)
- [x] P0-06 Docs seed (11 docs + specification; this file live)
- [x] P0-07 Foundation seeders (two demo tenants, overlapping slugs/settings, staff per role with PINs)
- [x] P0-08 Backup/restore baseline (drill verifies counts + relationships)
- [x] P0-09 Redis failure test (runtime outage via cache failover, ADR-0009)
- [x] P0-10 Hosting decision ADR-0006 (nothing purchased)

## Next task

MH reviews the revised Phase 0 audit (`docs/PHASE-0-AUDIT.md`) and
approves or requests changes. Phase 1 (menu, tables, POS, billing) stays
blocked until MH explicitly approves. No hosting purchase or production
deployment without MH's explicit approval.

## Known limitations

- Queued jobs pause during a Redis outage and resume on recovery
  (Horizon retries); cache and sessions are unaffected (ADR-0009).
- Capability surfaces under `/staff/*` are JSON stubs demonstrating the
  role matrix; real POS/KDS/menu UI is Phase 1–2B work.
- Filament tenant panel covers branches, memberships and settings;
  menu/CMS resources arrive with their phases.
- Local scaffolding PHP is a static 8.5.8 build (bulk, includes intl);
  CI verifies the real 8.5/8.6 latest patches.
