# Dinevara

A multi-tenant restaurant operating system for Bangladesh-first
restaurants — public website, QR table ordering, kitchen display,
POS billing and reports in one codebase, for a single restaurant
or a SaaS platform of many.

[![CI](https://github.com/immoazzem/dinevara/actions/workflows/ci.yml/badge.svg)](https://github.com/immoazzem/dinevara/actions/workflows/ci.yml)
![PHP 8.5 / 8.6](https://img.shields.io/badge/PHP-8.5%20%7C%208.6-777BB4)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20)

**Status:** v1.0.0, released 23 December 2026. Main is CI-green
(PHP 8.5 and 8.6 against PostgreSQL and Redis, Redis-failure
resilience, backup/restore drill, Playwright screenshots);
276 tests / 1,275 assertions.

![Public home](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/public-home.png)

## Overview

Dinevara runs the full service loop of a restaurant: a guest
browses the bilingual public menu, orders from the table by QR
code, the kitchen works station tickets in realtime, and the
cashier bills, splits, takes payment and reconciles the register
— with every financial record preserved exactly as issued.

It is built for Bangladesh first: BDT in integer paisa,
Asia/Dhaka business days with a 04:00 cut-off, Bengali by default
with an English toggle, BD phone validation, and VAT /
service-charge snapshots on every invoice. Multi-tenancy is
structural, not bolted on: one database, `tenant_id` on every
tenant-owned table, and isolation enforced across files, queues,
cache and broadcast channels. The same schema also runs in a
single-tenant mode that pins one restaurant and hides the
platform panel.

## Features

### Guest experience

- **Public website and CMS** — Bengali-first site with live menu,
  branch pricing and allergen information; owner-edited content
  with draft, preview, publish and rollback.
- **QR table ordering** — signed, rotatable table links. Guests
  order with modifiers from their phone, track kitchen progress
  live, call the waiter and request the bill. Orders are
  idempotent and priced server-side; guest access is bound to one
  dining session and revoked on rotation, closure, transfer or
  merge.
- **Customer accounts** — phone-number accounts with one-time-code
  sign-in, order history and saved addresses.
- **Online ordering** — delivery zones per branch with live order
  tracking.
- **Reservations and waitlist** — table reservations with a
  90-minute window and waitlist handling.
- **Loyalty and reviews** — points earned and redeemed against
  real invoices (default: 1 point per ৳100, 100 points = ৳50),
  and verified reviews tied to completed orders.

### Operations

- **Floor plan** — visual tables by zone with live states; open,
  transfer, merge, bill and close sessions, and handle waiter
  calls from the plan.
- **Kitchen display (KDS)** — station boards for kitchen, grill
  and drinks bar, an expo readiness view, ticking timers with
  escalation, new-ticket sound, rush priority and one-tap
  stock-out (86) that syncs everywhere.
- **Realtime with graceful fallback** — Laravel Reverb private
  tenant/branch channels; every screen also polls and shows a
  connection state, so service continues if a socket or Redis
  goes down.
- **Menu management** — categories, products, modifier groups,
  per-branch pricing and availability, managed in the admin panel.

### Billing and money

- **POS billing** — server-authoritative pricing in integer
  paisa, modifier snapshots, VAT (inclusive or exclusive),
  service charge, discounts, split bills (even, by item, by
  guest), refunds, and printable receipts and kitchen tickets.
- **Financial session-closure guard** — a table session cannot
  close normally while any chargeable, non-voided item lacks
  invoice coverage; partial invoicing and voided invoices do not
  satisfy coverage. Manager/owner override requires a reason and
  writes an audit event. The check runs transactionally under
  the session lock, so concurrent ordering and invoicing cannot
  strand revenue.
- **Exact residual reissuance** — voiding one share of an even
  split reissues that share with identical discount, service,
  VAT and lines; nothing is recomputed or duplicated. Invoices
  with any payment or refund history cannot be voided.
- **Cash management** — registers, sessions, movements,
  reconciliation and Z-report, with role-gated open, count,
  close and reporting.
- **Reports** — sales, peak hours (branch-local time), payment
  and item reporting with CSV export, reconciled against issued
  invoices.

### Platform

- **Tenancy and roles** — strict tenant isolation, a role matrix
  (owner, manager, cashier, waiter, kitchen, accountant,
  platform admin) enforced through gates and policies, optional
  branch pinning per membership, and PIN fast-switch on shared
  terminals with audit events.
- **Audit-friendly events** — domain events recorded through an
  outbox and relayed after commit.
- **Failure posture** — PostgreSQL is the system of record;
  cache fails over (Redis, database, array), sessions live in
  the database, and a Redis outage pauses queued work instead
  of blocking core writes. Redis-failure resilience and a
  backup/restore drill run in CI on every push.

## Screenshots

| QR ordering | Kitchen display | Floor plan |
|---|---|---|
| ![QR menu](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/qr-menu-mobile.png) | ![KDS](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/kds-stations.png) | ![Floor plan](https://raw.githubusercontent.com/immoazzem/dinevara/screenshots/phase-1/docs/screenshots/floor-plan.png) |

The full set is captured by Playwright in CI on every merge and
published to the `screenshots/phase-1` branch under
`docs/screenshots/`.

## Tech stack

| Layer | Choice |
|---|---|
| Backend | Laravel 13.47 · PHP 8.5 / 8.6 (latest security-current patch) |
| UI | Livewire 4.4 · Alpine 3 · Tailwind CSS 4 · Filament 5.12 (admin and CMS) |
| Data | PostgreSQL 17 · Redis 7 |
| Realtime and queues | Laravel Reverb 1.15 · Horizon 5.52 |
| Quality | Pest 5.4 · Larastan (level 5) · Pint · Playwright · GitHub Actions |

## Architecture

A modular monolith: one Laravel application, one database, one
deployable unit. Modules live under `app/Modules/` with explicit
boundaries; cross-module calls go through actions, gates and
policies, relationships and domain events.

```text
app/Modules/
  Platform/    Tenants and the platform panel
  Identity/    Users, memberships, role matrix, PIN switch
  Tenancy/     Tenant context, scoping, settings
  Menu/        Categories, products, modifiers, branch pricing
  Floor/       Branches, tables, sessions, floor plan
  Ordering/    QR, POS and online orders
  Kitchen/     Station tickets and expo
  Billing/     Invoices, payments, splits, refunds, cash
  Customers/   OTP accounts, loyalty, reviews, reservations
  Cms/         Public site content
  Pos/         Point-of-sale screens
```

Money is integer paisa everywhere and prices are always resolved
server-side. Issued financial history is never edited;
corrections are new records. See
[docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and
[docs/DECISIONS.md](docs/DECISIONS.md) for the reasoning.

## Getting started

Requirements: PHP 8.5+, Composer, Node.js, PostgreSQL 17 and
Redis — or Docker for the database and Redis.

```bash
docker compose up -d               # PostgreSQL 17 + Redis 7
cp .env.example .env
composer install
npm ci && npm run build
php artisan key:generate
php artisan migrate:fresh --seed   # complete demo restaurants
php artisan serve
```

For realtime updates and queued work, also run:

```bash
php artisan reverb:start
php artisan queue:work redis
```

### Demo accounts

The seeder creates two demo tenants — **Dhaka Darbar**
(`dhaka-darbar`, with main and Banani branches) and
**Chawkbazar Kitchen** (`chawkbazar-kitchen`) — each with one
staff user per role. All demo passwords are `password`.

| Surface | URL / account |
|---|---|
| Public site | `http://127.0.0.1:8000/r/dhaka-darbar` |
| QR table demo | `http://127.0.0.1:8000/t/dhaka-darbar/1?k=demo-t1` (tokens `demo-t1`…`demo-t8`) |
| Staff sign-in | `http://127.0.0.1:8000/login` — `owner@dhaka-darbar.test` / `password` |
| Other roles | `manager@`, `cashier@`, `waiter@`, `kitchen@`, `accountant@` on either tenant domain |
| Platform admin | `platform@dinevara.test` / `password` |

Demo PINs for fast-switch are `1001`–`1006` by role (owner
through accountant). These credentials are for local evaluation
only; rotate QR tokens in Admin → Tables before any real use.

A five-minute guided walkthrough is in
[docs/DEMO-SCRIPT.md](docs/DEMO-SCRIPT.md); backup and restore
procedure is in [docs/RESTORE-DRILL.md](docs/RESTORE-DRILL.md).

## Testing and CI

```bash
php artisan test        # Pest suite (PostgreSQL)
vendor/bin/pint         # code style
vendor/bin/phpstan analyse --memory-limit=1G   # Larastan
```

CI runs on every push and pull request: the full Pest suite on
PHP 8.5 and 8.6 against PostgreSQL and Redis, `composer audit`,
Pint, Larastan, migration smoke test, Horizon/Reverb boot checks,
a Redis-failure resilience job, a backup/restore drill, and a
Playwright screenshot journey that exercises the same-session QR
order → invoice → payment → receipt → table-closed flow with
exact amount assertions. Concurrency behaviour (session closure
versus ordering and invoicing) is covered by genuine forked
PostgreSQL race tests. See [docs/TESTING.md](docs/TESTING.md).

## Documentation

- [Specification](docs/SPECIFICATION.md) — the v3.1 product and
  engineering spec the phases were built against
- [Current state](docs/CURRENT-STATE.md) — what is merged,
  verified and pending, kept current every change
- [Architecture](docs/ARCHITECTURE.md) ·
  [Database](docs/DATABASE.md) ·
  [Decisions](docs/DECISIONS.md) ·
  [Security](docs/SECURITY.md)
- [Phase audits](docs/PHASE-2C-AUDIT.md) and the
  [v1 acceptance matrix](docs/V1-ACCEPTANCE-MATRIX.md)
- [Release readiness](docs/V1-RELEASE-READINESS.md) ·
  [Changelog](docs/CHANGELOG.md) ·
  [Roadmap](docs/ROADMAP.md)

## Roadmap

Phase 3 is designed and frozen
([docs/PHASE-3-PLAN.md](docs/PHASE-3-PLAN.md)); implementation
starts on owner authorization. It adds the inventory and
food-cost layer: ingredients and versioned recipes, a stock
engine with exactly-once FEFO deduction on serve, suppliers and
purchasing with a credit ledger, advanced billing, staff
operations (attendance), and deeper delivery — sequenced so the
food-cost percentage milestone lands before the rest.
