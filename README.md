# Dinevara

**Dinevara** — *the place where guests and food come together.*
A multi-tenant restaurant operating system for Bangladesh-first restaurants:
public site + bilingual menu, POS billing, QR table ordering, kitchen display,
inventory, loyalty, reports and AI insights — one codebase for a single
restaurant or a SaaS platform of many.

## Status

Phase 0 (Foundation) in progress: tenancy core, identity & memberships,
domain-event outbox, CI, docs. Phase 1 (menu, tables, POS) starts only after
the Phase 0 audit is approved. See `docs/CURRENT-STATE.md` and `docs/ROADMAP.md`.

## Stack

| Layer | Choice |
|---|---|
| Backend | Laravel 13 (PHP latest stable patch: 8.6 target / 8.5 fallback) |
| UI | Livewire 4 · Alpine 3 · Tailwind CSS 4 · Filament 5 (admin/CMS) |
| Data | PostgreSQL 17 + pgvector · Redis |
| Realtime/queues | Laravel Reverb · Horizon |
| Quality | Pest · Larastan · Pint · GitHub Actions (incl. Redis-failure job) |

## Quick start

```bash
docker compose up -d          # PostgreSQL + Redis
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate:fresh --seed   # complete demo: tenants, menu, tables, public website
php artisan serve
```

The demo seed builds Dhaka Darbar end to end — branches, bilingual
menu with branch pricing, tables and the published public website
(`/r/dhaka-darbar`). To re-seed only the website content:
`php artisan db:seed --class=CmsDemoSeeder`.

Demo logins (local only): `platform@dinevara.test`,
`owner@dhaka-darbar.test`, `owner@chawkbazar-kitchen.test` — password `password`.

## Defaults (owner-configurable)

- Bengali default UI with English toggle
- Business-day cut-off 04:00 Asia/Dhaka
- QR ordering: staff-opened table sessions (auto-open optional)
- Loyalty: 1 point per ৳100 spent · 100 points = ৳50

## Docs

Start with `AGENTS.md`, then `docs/CURRENT-STATE.md`.
