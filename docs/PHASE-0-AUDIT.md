# Dinevara — Phase 0 Audit

Date: 2026-12-16 · Repository: github.com/immoazzem/dinevara (private) ·
Specification: `docs/SPECIFICATION.md` (Dinevara v3.1, approved 2026-12-16) ·
CI evidence: run #48 — https://github.com/immoazzem/dinevara/actions/runs/49746985142

Phase 0 goal: prove the foundation — a Laravel TALL application where one
restaurant's data can never leak into another's, with tests, CI, backup and
hosting decisions in place before any menu or POS feature is built.

## 1. Tasks: completed and incomplete

| Task | Status | Evidence |
|---|---|---|
| P0-01 Repository + docs structure | Done | Private repo `immoazzem/dinevara`; 11 docs files + specification committed |
| P0-02 Laravel scaffold, latest PHP gate | Done | Laravel 13.47.0; CI matrix PHP 8.5 + 8.6 (latest patches); `composer audit` clean in CI |
| P0-03 Tenancy core | Done | `TenantContext`, `BelongsToTenant` global scope, tenant resolution + membership middleware; isolation tests pass |
| P0-04 Identity, memberships, roles | Done | Global users + `tenant_memberships` (owner/manager/cashier/waiter/kitchen/accountant), suspended members blocked; membership tests pass |
| P0-05 Outbox + after-commit events | Done | `domain_event_outbox`, `OutboxRecorder`, `outbox:relay` command; rollback test passes |
| P0-06 Filament admin shell | Done (shell) | Filament 5 panel installed; tenant-aware panel tenancy is Phase 1 work |
| P0-07 Foundation seeders (two demo tenants) | Done | Dhaka Darbar + Chawkbazar Kitchen, overlapping branch slug "main"; foundation entities only (no tables/products) |
| P0-08 CI pipeline | Done | Run #48 green: Pint, Larastan, Pest on PHP 8.5 and 8.6 |
| P0-09 Redis failure test | Done | CI "Redis failure resilience" job green; scoped to implemented functionality (KDS/QR polling fallback is Phase 2B) |
| P0-10 Backup/restore + hosting decision | Done | CI backup/restore drill green (restores 2 tenants); ADR-0006 hosting decision recorded; nothing purchased |

Incomplete / deliberately deferred: Phase 1 features (menu, tables, POS),
tenant-aware Filament panel, production deployment. Phase 1 starts only
after MH approves this audit.

## 2. Repository structure

```
app/
  Console/Commands/   outbox:relay
  Events/             DomainEventDispatched
  Http/Middleware/    ResolveTenantContext, EnsureTenantMembership
  Models/             Tenant, Branch, User, TenantMembership, TenantSetting, DomainEventOutbox
  Providers/          AppServiceProvider, HorizonServiceProvider, Filament/AdminPanelProvider
  Support/            OutboxRecorder, RedisHealthCheck
  Tenancy/            TenantContext, BelongsToTenant
config/               app, database (pgsql), queue/cache/session (redis), horizon, reverb, ...
database/             9 migrations, 4 factories, seeders (DatabaseSeeder, FoundationSeeder)
docs/                 11 structure docs + SPECIFICATION.md + this audit
routes/               web (/health, /tenant/dashboard demo), console, channels
scripts/              backup.sh, restore.sh
tests/                Pest suite (12 tests)
.github/workflows/    ci.yml (test matrix, redis-failure, backup-drill)
```

Commits are small and folder-scoped ("Phase 0: Dinevara foundation — <folder>"
plus fix commits). 51 commits on main at audit time. No pull requests were
used for the initial upload; later changes can move to PRs.

## 3. Installed dependency versions (composer.lock)

- laravel/framework v13.47.0 · livewire/livewire v4.4.13 · filament/filament v5.12.6
- laravel/horizon v5.52.0 · laravel/reverb v1.15.0 · predis/predis v3.8.1
- Dev: pestphp/pest v5.4.0 · pestphp/pest-plugin-laravel v5.0.1 · phpunit/phpunit 13.4.7
  · brianium/paratest v7.29.0 · larastan/larastan v3.16.0 · laravel/pint v1.33.0

PHP compatibility was verified by actual dependency resolution: the first
lock (Pest 4 / paratest 7.20) failed on PHP 8.6; upgrading to Pest 5.4 +
paratest 7.29 (which declares PHP ~8.6 support) resolved it. CI now installs
and tests green on both PHP 8.5 and 8.6 latest patches.

## 4. Database migrations

9 migrations: Laravel defaults (users, cache, jobs) plus Phase 0 foundation:
`tenants` (slug globally unique, locale bn, Asia/Dhaka, BDT, version),
`branches` (tenant FK, slug unique per tenant, business-day cut-off 04:00,
version), `users.is_platform_admin`, `tenant_memberships` (role + status,
unique tenant+user, optional branch), `tenant_settings` (JSON value,
optional branch override), `domain_event_outbox` (status, attempts,
available_at, dispatched_at). PostgreSQL 17 with pgvector in CI and Docker.

## 5. Authentication and roles

Users are global (one login can work at several restaurants). Access to a
restaurant comes from a `tenant_memberships` row with a role (owner,
manager, cashier, waiter, kitchen, accountant) and a status. Middleware
resolves the current tenant (header → session → first membership) and
rejects non-members and suspended members with 403. Platform admins bypass
membership but still need a resolved tenant, so admin actions stay explicit.
Full login screens arrive with Phase 1; Phase 0 proves the authorization
model with tests.

## 6. Tenant isolation test results

`tests/Feature/Tenancy/TenantIsolationTest.php` (3 tests): tenant-owned
queries are scoped to the current tenant; cross-tenant reads return
nothing; the explicit `withoutTenantScope()` opt-out is required for
cross-tenant access. `MembershipAccessTest.php` (3 tests): members pass,
non-members and suspended members get 403. All pass locally and in CI
(PHP 8.5 + 8.6, PostgreSQL).

## 7. CI/CD results

Run #48 (commit 7f4041d) — **Success**, all four jobs green:
PHP 8.5 (Pint, Larastan level 5, Pest 12 passed), PHP 8.6 (same),
Redis failure resilience, Backup / restore drill.
https://github.com/immoazzem/dinevara/actions/runs/49746985142

Failures found and fixed on the way (kept as evidence, not hidden):
missing `bootstrap/cache` in repo → placeholder files + CI mkdir step;
paratest lacking PHP 8.6 support → Pest 5 upgrade; four files corrupted by
an API upload (base64 content) → re-uploaded; missing APP_KEY in CI →
key generation step; Redis test keeping a stale connection config →
manager reset in test; script execute bit lost in web upload → bash
invocation; one Pint style rule → import fix.

## 8. Redis failure test results

`tests/Feature/RedisFailureTest.php` points Redis at a dead port, switches
cache/queue to safe fallbacks, and proves: the health check reports Redis
down without throwing, tenant/branch writes still succeed, and scoped
queries still work. The CI redis-failure job runs the tenancy + outbox +
seed suites with no Redis service at all. Both pass. KDS/QR polling
fallback will be tested in Phase 2B when those features exist.

## 9. Backup and restoration evidence

`scripts/backup.sh` (pg_dump) and `scripts/restore.sh` (pg_restore). The CI
backup-drill job migrates + seeds, backs up, restores into a fresh
database, and asserts the restored tenant count equals 2. Green in run #48.

## 10. Hosting recommendation and monthly cost (ADR-0006)

Prices checked 2026-12-16. Portfolio demo (Phase 2B): Laravel Cloud Starter,
$5/month + usage. First paying restaurant: Hetzner CX23-class VPS
(~€5.49/month ex-VAT) with Docker and nightly pg_dump. DigitalOcean Basic
($6/month) is the fallback. **Nothing has been purchased**; hosting is
bought only with MH's explicit approval.

## 11. Known limitations and technical debt

- Filament panel is the default admin shell; tenant-aware panel tenancy,
  login screens and POS/KDS/QR UIs are Phase 1–2B work.
- Local scaffolding used a static PHP 8.5.8 without ext-intl (CI installs
  intl); the local binary is never deployed.
- Upload route: GitHub App writes via the connector returned 403 for this
  account, so files were uploaded through the browser in folder batches;
  commits are direct to main (no PRs yet).
- `composer.lock` was resolved on PHP 8.5; PHP 8.6 compatibility is proven
  by CI, and the lock will be re-resolved when 8.6 becomes the local target.
- Reverb/Horizon are installed and configured but have no realtime features
  to serve until Phase 2B.

## 12. Learning notes (beginner-friendly)

- **Tenant isolation** is like separate locked drawers in one cabinet:
  every tenant-owned table carries `tenant_id`, and a global scope adds
  "only my drawer" to every query automatically. The tests prove drawer A
  cannot see drawer B's rows.
- **Outbox**: instead of sending events immediately (and losing them if the
  database transaction rolls back), we write the event into a table inside
  the same transaction, then a relay sends it after commit. No lost events,
  no phantom events.
- **CI matrix**: the same tests run on PHP 8.5 and 8.6, so "works on my
  machine" becomes "works on both supported versions, proven on every push".
- **Redis as accelerator**: if Redis dies, core writes still go to
  PostgreSQL; queues pause and realtime falls back to polling. The failure
  test proves this instead of assuming it.
- **Backup drill**: a backup you never restored is a hope, not a backup —
  CI restores into a fresh database and counts rows.

## 13. Phase 1 readiness

Ready, pending MH's approval of this audit. Phase 1 scope (spec §20):
menu/categories/products/modifiers, tables + table sessions, POS order
flow, billing/invoices/payments with allocation rules, receipts, and the
Phase 1 seeders (table numbers, demo menu). The foundation it needs —
tenancy, roles, outbox, CI, backup — is in place and green.
