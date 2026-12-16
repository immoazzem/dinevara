# Security

## Tenancy isolation

Tenant scoping is enforced in the model layer (`BelongsToTenant`) and at the
HTTP boundary (`tenant.resolve` + `tenant.member` middleware). Isolation is
tested with two tenants sharing slugs and settings keys. Platform admins
bypass membership but still require a resolved tenant.

## Auth

Laravel session auth for staff; memberships carry roles
(owner/manager/cashier/waiter/kitchen/accountant). Customers get
tenant-scoped accounts in Phase 2C. Passwords are hashed (bcrypt/argon via
Laravel defaults); demo seed passwords exist only in local/testing seeds.

## Secrets & data

No secrets in git; `.env` is local. No real customer data in seeds or tests.
PHP runs the latest stable patch; CI runs `composer audit` on every push.

## Backups

Phase 0 baseline: nightly `pg_dump` + restore drill documented in the
Phase 0 audit; object-storage backups and PITR arrive with hosting (P0-10).
