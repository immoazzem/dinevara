# Architecture

Modular monolith: one Laravel application, one database, one deployable
unit. Modules are namespaces/folders under `app/Modules/` with explicit
boundaries (spec section 5.1; ADR-0010). Cross-module calls go through
actions, gates/policies, relationships and domain events — never by
reaching into another module's tables from Blade/Livewire.

## Implemented modules (Phase 0)

```text
app/
  Modules/
    Platform/   # Tenant model, platform panel, TenantPolicy
    Identity/   # User, TenantMembership, RolePermissions, PIN switch,
                # login/logout Livewire, membership middleware, policies
    Tenancy/    # TenantContext, BelongsToTenant, tenant resolution,
                # TenantSetting, tenant switcher, Filament tenant sync
    Floor/      # Branch model + Filament resource + policy
  Support/      # shared kernel: outbox (model, recorder, relay command,
                # event), RedisHealthCheck
```

Future modules (Menu, Ordering, Kitchen, Billing, Inventory, Customers,
Cms, Reports, Ai, Notifications) are created in their phases.

## Tenancy

Single database, `tenant_id` on every tenant-owned table. `TenantContext`
(scoped binding) holds the resolved tenant, acting membership and acting
branch; `BelongsToTenant` applies the global scope and fills `tenant_id`
on create. Cross-tenant access requires the explicit
`withoutTenantScope()` opt-out. Staff are global users linked by
`tenant_memberships` (role + optional branch assignment + PIN);
customers are tenant-scoped (Phase 2C).

Modes: `TENANCY_MODE=multi` resolves per request (header → session →
first membership) with a tenant switcher. `TENANCY_MODE=single` pins the
tenant from `TENANCY_SINGLE_TENANT_SLUG`, disables switching and hides
the platform panel; schema and tests are identical.

## Identity and roles

Staff sign in with email/password (Livewire). PIN fast-switch
re-authenticates the acting membership on shared terminals and writes an
audit event to the outbox. Authorization is the spec section 10 matrix
(`RolePermissions`) enforced through Laravel gates and module policies,
plus branch assignment (a branch-pinned membership cannot act on another
branch). Filament has two panels: tenant admin (`/admin`, tenant-aware)
and platform admin (`/platform`, platform admins only).

## Surfaces

- Filament 5: platform + tenant admin/CMS only.
- Custom Livewire: staff auth now; POS, KDS, QR ordering, public site in
  later phases (speed-critical, custom UX).
- Reverb broadcasts kitchen/POS updates; polling fallback when Redis is
  down (Phase 2B).

## Failure posture

PostgreSQL is the system of record. Runtime configuration (ADR-0009):
cache uses the `failover` store (redis -> database -> array), sessions
use the database, queues use Redis/Horizon. A Redis outage therefore
degrades cache automatically, keeps logins alive, and pauses queued
work until recovery (Horizon retries) — core writes never block.
