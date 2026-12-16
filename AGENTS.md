# Dinevara — Agent Guide

Dinevara is a multi-tenant restaurant operating system (POS, QR ordering,
kitchen display, inventory, AI insights) built as a Laravel modular monolith.
It serves one restaurant or many SaaS tenants from the same codebase.

## Stack

- PHP: latest stable patch only (8.6 target, 8.5 fallback; CI matrix + `composer audit`)
- Laravel 13 · Livewire 4 · Alpine 3 · Tailwind CSS 4 · Filament 5 (admin/CMS only)
- PostgreSQL 17 + pgvector · Redis · Laravel Reverb · Horizon
- Pest 4 · Larastan · Pint

## Commands

```bash
composer install
php artisan migrate --seed        # foundation seed: 2 demo tenants
vendor/bin/pest                   # tests
vendor/bin/pint                   # style (use --test in CI)
vendor/bin/phpstan analyse        # static analysis
php artisan outbox:relay          # dispatch pending domain events
docker compose up -d              # local PostgreSQL + Redis
```

## Rules

- The product and repository name is **Dinevara** — keep it always; never rename.
- Read `docs/CURRENT-STATE.md` first; update it in every task.
- Never bypass tenant scoping. Cross-tenant reads use `withoutTenantScope()` explicitly.
- Money is integer minor units (poisha). Issued financial history is never edited; use reversals.
- Domain events go through the outbox and dispatch after commit.
- Migrations are additive/backward-compatible unless an ADR in `docs/DECISIONS.md` says otherwise.
- Never commit secrets, real customer data, or production dumps.
- Small PRs: one vertical slice. CI green before merge. Phase gates need MH's approval.
- Explain engineering concepts in plain language in PR descriptions (learning notes).

## Docs

`docs/PRODUCT.md` · `docs/ARCHITECTURE.md` · `docs/DATABASE.md` ·
`docs/DESIGN-SYSTEM.md` · `docs/SECURITY.md` · `docs/ROADMAP.md` ·
`docs/CURRENT-STATE.md` · `docs/TESTING.md` · `docs/DECISIONS.md` ·
`docs/CHANGELOG.md`

The master engineering specification (v3.1) lives with the project owner and
is the normative source for schema names and business rules.
