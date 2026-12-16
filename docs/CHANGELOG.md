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
