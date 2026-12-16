# Database

PostgreSQL 17 + pgvector. Money is integer minor units (poisha). Mutable
aggregates carry a `version` column for optimistic locking. Financial
records snapshot names/rates at issue time and are never edited afterwards.

## Phase 0 tables

| Table | Purpose |
|---|---|
| `tenants` | Restaurant tenants: slug, status, locale (bn), timezone, currency |
| `branches` | Tenant branches; unique slug per tenant; `business_day_cutoff` (04:00) |
| `users` | Global staff identities + `is_platform_admin` |
| `tenant_memberships (incl. pin_hash for PIN fast-switch)` | User↔tenant link with role + status; unique per pair |
| `tenant_settings` | Owner-configurable settings (tenant or branch scope), JSON values |
| `domain_event_outbox` | Domain events written in-transaction, relayed after commit |

## Invariants

- Every tenant-owned row carries `tenant_id`; queries are scoped by default.
- Cash reconciliation counts captured cash payments and paid cash refunds
  once by ID; allocations settle invoices but never create cash (Phase 1).
- Idempotency keys are tenant-scoped uniques on payments/refunds/allocations (Phase 1).

## Migration policy

Additive and backward-compatible by default; destructive changes need an ADR.
