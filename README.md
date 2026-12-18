# Dinevara

**Dinevara** — *the place where guests and food come together.*
A multi-tenant restaurant operating system built for Bangladesh-first
restaurants: a public bilingual website with live menu, POS billing,
secure QR table ordering, a realtime kitchen display, floor plan,
inventory-ready operations and reports — one codebase for a single
restaurant or a SaaS platform of many.

![Public home](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/public-home.png)

## What works today (Phase 2B portfolio release)

- **Public website + CMS** — Bengali-first landing page, live menu with
  branch pricing and honest allergen information, owner-edited content
  with draft → preview → publish → rollback, responsive media pipeline.
- **QR table ordering** — signed, rotatable table links; guests order
  with modifiers from their phone, track kitchen progress live, call
  the waiter and request the bill. Orders are idempotent and priced
  server-side. Guest access is bound to one dining session and token
  generation and is revoked on rotation, closure, transfer or merge.
- **Kitchen display (KDS)** — station boards (kitchen / grill / drinks
  bar), expo readiness view, ticking timers with amber/red escalation,
  new-ticket sound, rush priority and one-tap 86 that syncs everywhere.
- **Realtime with graceful fallback** — Laravel Reverb private
  tenant/branch channels; every screen keeps polling and shows a
  connection badge, so service never stops when a socket dies.
- **Floor plan** — visual tables by zone with live states; open,
  transfer, merge, bill and close sessions and handle waiter calls
  from the plan.
- **POS & billing** — server-authoritative pricing in integer paisa,
  modifier snapshots, split bills (even / by item / by guest), cash
  register with Z-report, printable receipts and KOTs.
- **Platform** — strict tenant isolation, role matrix, audit-friendly
  domain events with an outbox, backup/restore drill in CI, Redis
  failure resilience tested in CI.

## Screenshots

| QR ordering | Kitchen display | Floor plan |
|---|---|---|
| ![QR menu](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/qr-menu-mobile.png) | ![KDS](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/kds-stations.png) | ![Floor plan](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/floor-plan.png) |

Full set: `docs/screenshots/` on the `screenshots/phase-1` branch
(captured by CI Playwright on every merge).

## Run the demo

```bash
docker compose up -d               # PostgreSQL + Redis
cp .env.example .env
composer install
npm ci && npm run build
php artisan key:generate
php artisan migrate:fresh --seed   # complete demo restaurant
php artisan serve
# optional realtime: php artisan reverb:start
```

Then open:

- Public site: `http://127.0.0.1:8000/r/dhaka-darbar`
- QR table demo: `http://127.0.0.1:8000/t/dhaka-darbar/1?k=demo-t1`
  (demo tokens are `demo-t1`…`demo-t8`; rotate them in Admin → Tables)
- Staff: `http://127.0.0.1:8000/login` —
  `owner@dhaka-darbar.test` / `password` (also `manager@`, `cashier@`,
  `kitchen@`, `waiter@` on the same domain; platform:
  `platform@dinevara.test`)

A five-minute guided walkthrough lives in `docs/DEMO-SCRIPT.md`.
Backup and restore procedure: `docs/RESTORE-DRILL.md` (the drill runs
in CI on every push).

## Stack

| Layer | Choice |
|---|---|
| Backend | Laravel 13 · PHP 8.5/8.6 (latest security-current patch) |
| UI | Livewire 4 · Alpine 3 · Tailwind CSS 4 · Filament 5 (admin/CMS) |
| Data | PostgreSQL 17 · Redis |
| Realtime/queues | Laravel Reverb · Horizon |
| Quality | Pest · Larastan · Pint · GitHub Actions (incl. Redis-failure and restore-drill jobs) |

## Engineering rules

- Money is integer paisa; prices are always resolved server-side.
- Tenant isolation across database, files, queues, cache and
  broadcast channels.
- Issued financial history is never edited; corrections are new
  records.
- Small reviewable PRs; CI green (tests, static analysis, browser
  evidence) before merge; phase gates need owner approval.

## Status & docs

Phase 2B (QR ordering, KDS, realtime, floor plan) is the portfolio
release, conditionally accepted after independent review; the
corrective pass is recorded in `docs/PHASE-2B-AUDIT.md` §6.
Verification status, stated plainly: PRs #26–#29 are CI-verified
(159 tests / 712 assertions); the corrective pass is locally
verified on PostgreSQL 16 (172 tests / 765 assertions, real-Reverb
11/11, Playwright E2E) with CI verification pending a GitHub
Actions billing resolution. Phase 2C (customer accounts,
reservations, loyalty, reports) is next and not started. See
`docs/CURRENT-STATE.md`, `docs/SPECIFICATION.md` (v3.1),
`docs/PHASE-2B-AUDIT.md` and `AGENTS.md`.

## Defaults (owner-configurable)

- Bengali default UI with English toggle
- Business-day cut-off 04:00 Asia/Dhaka
- QR ordering: staff-opened table sessions (auto-open optional;
  enabled for the demo tenant)
- Loyalty: 1 point per ৳100 spent · 100 points = ৳50
