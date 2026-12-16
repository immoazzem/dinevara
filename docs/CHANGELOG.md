# Changelog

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
