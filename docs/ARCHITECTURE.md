# Architecture

Modular monolith: one Laravel application, modules as folders/namespaces
under `app/` (Tenancy, Identity, Menu, Orders, Billing, Kitchen, Inventory,
Customers, Ai, Platform). Modules communicate through domain events written
to the outbox and dispatched after commit — never by reaching into each
other's tables.

## Tenancy

Single database, `tenant_id` on every tenant-owned table. `TenantContext`
(scoped binding) holds the resolved tenant; `BelongsToTenant` applies the
global scope and fills `tenant_id` on create. Cross-tenant access requires
the explicit `withoutTenantScope()` opt-out. Staff are global users linked
by `tenant_memberships`; customers are tenant-scoped (Phase 2C).

## Surfaces

- Filament 5: platform + tenant admin/CMS only.
- Custom Livewire: POS, KDS, QR ordering, public site (speed-critical, custom UX).
- Reverb broadcasts kitchen/POS updates; polling fallback when Redis is down.

## Failure posture

PostgreSQL is the system of record. Redis accelerates cache/queues/broadcast;
its failure pauses queues and realtime but never blocks core writes
(verified by the CI redis-failure job).
