# Dinevara — Restaurant Management System v3.1 — Final AI-Driven Master Engineering Specification

**Document status:** Approved by MH after second ChatGPT review (2026-12-16), with the final corrections in Section 2.1 applied.  
**Date:** 2026-12-16  
**Supersedes:** `restaurant-system-plan-v2.md` (Plan v2) and v3 draft.  
**Implementation status:** **Phase 0 only approved.** Phase 1 must not start until MH reviews and approves the Phase 0 audit.  
**Original repository:** `immoazzem/Restaurant-Management-System` (2021) remains intact and untouched. The rebuild lives in a new private repository.

**Approved Section 21.2 decisions (MH, 2026-12-16):** fictional professional Dhaka demo restaurant with realistic bilingual menu; Bengali default with English toggle, owner-configurable; business-day cut-off 04:00 Asia/Dhaka, branch-configurable; staff-opened QR sessions by default with optional auto-open; loyalty 1 point per ৳100 spent and 100 points = ৳50, owner-configurable; hosting decided during Phase 0 by cost/compatibility; AI provider decided during Phase 4 by evaluation/cost; thermal printing deferred to Phase 5.

---

## 0. Executive summary

Plan v2's product vision is retained: one Laravel codebase that gives each restaurant two faces — an owner-editable customer-facing site and a complete back-office management system — while supporting both a single-restaurant deployment and a multi-tenant SaaS. ChatGPT's review rated v2 **8.2/10** and approved the vision. v3 keeps that vision and upgrades the engineering specification so AI agents can build the system safely, consistently, and explainably from an Android phone.

The v3 direction is a **modular monolith** on **Laravel 13 + Livewire 4 + Alpine.js 3 + Tailwind CSS 4 + Filament 5**, with PostgreSQL/pgvector, Redis, Reverb, Horizon, and the Laravel AI SDK. The previous Nuxt recommendation is removed. Public pages, QR ordering, POS, and KDS are custom Blade/Livewire surfaces; Filament is used for admin, CMS, platform, and back-office CRUD where its speed is an advantage and its default look can be themed down to MH's restrained design direction.

The biggest engineering upgrades from v2 are: separate order/payment/fulfilment state machines; table sessions; kitchen tickets; invoices and payment allocations; integer minor-unit money; user memberships across restaurants; business dates; cash register sessions and reconciliation; stronger tenant isolation across database, storage, queues, cache, and broadcasting; transaction/concurrency/idempotency rules; backup and restore planning from day one; a phone-first AI-agent documentation system; and a learning component so MH can explain the system in 2027 job interviews.

**Portfolio commitment:** a working, demoable portfolio release ships at **Phase 2B** (public site + QR ordering + KDS + realtime). The fuller v1 commitment is preserved through **Phase 2C** (customer accounts, reservations, loyalty, reports).

---

Product name: **Dinevara** (approved 2026-12-16) — "Dine" + coined ending "vara"; brand meaning: "খাবারের মিলনস্থল", the place where guests and food come together. Repository: github.com/immoazzem/dinevara (private).

## 1. Independent evaluation of the ChatGPT review

ChatGPT's recommendations are mostly correct and are adopted. The points below record where this specification agrees, where it adds constraints, and where it challenges the review.

### 1.1 Accepted without change

- Final stack: Laravel 13, Livewire 4, Alpine.js 3, Tailwind CSS 4, Filament 5; PostgreSQL, Redis, Reverb, Horizon, Laravel AI SDK; Pest, Pint, Larastan, GitHub Actions.
- Remove the Nuxt architecture recommendation; build a modular monolith with reusable domain services and actions.
- Separate order, payment, and fulfilment statuses.
- Add table sessions, kitchen tickets, invoices, and payment allocations.
- Store money in integer minor units.
- Support multiple restaurant memberships per staff user.
- Strengthen tenant isolation across queries, storage, queues, cache, and broadcasting.
- Specify transactions, concurrency handling, and duplicate-order prevention.
- Add business dates, cash register sessions, and cash reconciliation.
- Plan backup/restoration from the beginning.
- Use the 11-file documentation structure for AI-agent continuity.
- Milestones Phase 0, 1, 2A, 2B, 2C, 3, 4, 5, with a portfolio release at 2B and v1 commitment through 2C.

### 1.2 Accepted with constraints (my additions)

1. **Filament is not the POS/KDS/public UI.** Filament is excellent for admin CRUD, CMS, settings, platform operations, and reports. POS, KDS, QR ordering, and the public site need custom Livewire/Blade screens optimized for speed, large touch targets, realtime behavior, and MH's Apple-inspired restraint. Using Filament everywhere would be faster to scaffold but weaker as a product and portfolio.
2. **PHP 8.6 is adopted through a compatibility gate, not blindly.** Laravel's official 13.x release table lists PHP **8.3–8.6** support, and PHP 8.6.0 is the newest stable branch release. However, PHP 8.6.1 was still in release-candidate testing in mid-December 2026, and third-party packages/plugins must prove compatibility. The rule is: target the **latest stable compatible PHP patch**. Phase 0 must run the full dependency/test/static-analysis matrix on PHP 8.6; if any required dependency fails, production starts on the latest PHP 8.5 patch and 8.6 becomes a tracked upgrade task. This satisfies MH's “latest PHP, no known-buggy versions” rule without confusing “newest branch” with “safest compatible patch.”
3. **Payment allocations and cash reconciliation are phased.** The schema is designed in Phase 0/1, basic allocation ships with Phase 1 billing, and advanced split/refund/reconciliation depth matures in Phase 3. Building every accounting edge case before the first sellable POS would delay the portfolio release.
4. **Staff users are global with memberships; customers are tenant-scoped.** A waiter/manager/owner may belong to multiple restaurants, so staff identity uses `users` + `tenant_memberships`. Customer accounts stay tenant-scoped (`customers` per tenant, phone unique per tenant) to avoid cross-restaurant privacy leakage and loyalty confusion.
5. **The 11 documentation files need an anti-staleness protocol.** More docs can mean more drift. `CURRENT-STATE.md` is the single “where are we now” file; `DECISIONS.md` is append-only ADR-lite; `CHANGELOG.md` is release-facing; `AGENTS.md` stays short and links to the rest. Every task ends by updating the affected docs in the same commit.
6. **Laravel AI SDK sits behind an internal AI gateway.** The SDK is first-party and appropriate, but domain code must call `App\Modules\Ai\AiGateway` (or equivalent) rather than scattering SDK calls. This keeps provider choice, cost tracking, evals, fallbacks, and tenant data boundaries under project control.
7. **No event sourcing.** Audit logs + explicit state machines + domain events are enough. Event sourcing would be unnecessary complexity for a one-developer AI-built product.
8. **Modules are folders/namespaces first, not separate Composer packages.** A modular monolith with enforced boundaries gives most benefits without package-versioning overhead.

### 1.3 Challenged / corrected

- **“Latest PHP” must mean latest compatible patch, not automatically the newest .0 branch.** PHP 8.6.0 is stable, but a .0 release plus RC-stage 8.6.1 means Phase 0 must prove the whole dependency set. The specification therefore sets a PHP decision gate with evidence, rather than hard-coding 8.6 unconditionally.
- **Table sessions should not replace orders.** A table session is the dining visit container; orders are kitchen/billing units inside it. Merging them would make split bills, transfers, and QR guest orders harder.
- **Invoices are not the same as orders.** An order records what was requested/served; an invoice records what is financially owed at a point in time. Split bills create multiple invoices or invoice shares against one table session/order set.
- **Realtime must degrade gracefully.** Reverb is the primary transport, but KDS/POS must keep working with polling and manual refresh if WebSockets fail. A restaurant cannot stop service because a socket process died.

---

## 2. Changes from Plan v2

| Area | Plan v2 | v3 change |
|---|---|---|
| Architecture | Laravel API + Nuxt recommended; Livewire fallback | **TALL modular monolith final**; Nuxt removed |
| UI surfaces | One Nuxt app for public/customer/staff | Blade/Livewire public + QR + POS/KDS; Filament admin/CMS/platform |
| Order model | Single order status lifecycle | Separate **order**, **payment**, and **fulfilment** state machines |
| Dining flow | Table + orders | **Table sessions** contain orders; transfers/merges act on sessions |
| Kitchen | KDS status board | **Kitchen tickets** + ticket items with station routing and timers |
| Billing | Orders + payments | **Invoices**, invoice lines/shares, **payment allocations**, refunds/voids |
| Money | Server-side totals | **Integer minor units** (paisa) + explicit rounding/allocation rules |
| Identity | Users with tenant/role fields | Global staff `users` + `tenant_memberships` + branch assignments |
| Tenancy | Global scope + middleware | Isolation across DB, files, queues, cache keys, broadcast channels, jobs, exports |
| Concurrency | Not specified | Transactions, row locks, optimistic versions, idempotency keys, duplicate-order prevention |
| Operations day | Day open/close mentioned | **Business date** with branch cut-off; cash register sessions; reconciliation |
| Reliability | Polling fallback mentioned | Backup/restore drills, restore runbook, export/import, failure modes |
| AI | Feature list | AI architecture, data boundaries, eval datasets, metrics, cost/latency budgets, fallbacks |
| Development | Phase audit habit | Full AI-agent operating system: 11 docs, task protocol, review gates, learning notes |
| Milestones | Phases 0–5 | Phase 0, 1, **2A/2B/2C**, 3, 4, 5; portfolio release at 2B |
| Quality | Tests mentioned | Pest strategy, Larastan level policy, Pint, GitHub Actions gates, acceptance criteria per phase |

### 2.1 v3.1 final corrections (MH-approved, 2026-12-16)

These corrections are normative and override any conflicting v3 draft wording:

1. **ERD/catalogue/business-rule consistency:** every entity named in business rules appears in the ERD and table catalogue with the same name and relationships; Section 7 is the single source for schema names.
2. **Missing entities added:** `cash_registers`, `service_requests`, `waitlist_entries`, `site_content_revisions`, and `table_session_events` (table-session history).
3. **Version columns:** mutable aggregates (`tenants`, `branches`, `products`, `tables`, `table_sessions`, `orders`, `invoices`, `cash_register_sessions`, `reservations`, `site_contents`) carry an integer `version` for optimistic locking; stale writes fail with a refresh prompt.
4. **Financial snapshots:** invoices snapshot tenant/branch display names, currency, VAT/service rates and mode, business date, customer/guest label, and receipt footer; payments snapshot method/reference/tendered amount; refunds snapshot the original payment and invoice totals they reverse.
5. **Idempotency extended:** orders, payments, refunds, and payment allocations carry tenant-scoped idempotency keys with unique constraints; retries return the original record.
6. **No double-counting:** cash reconciliation counts each captured cash payment and each paid cash refund exactly once by ID; allocations settle invoices but never create cash. Invoice paid/balance caches are derived from allocations and refunds and are reconcilable.
7. **Events after commit:** domain events dispatch only after successful DB commit (`ShouldDispatchAfterCommit` / `DB::afterCommit`); critical cross-module events also write to a `domain_event_outbox` in the same transaction.
8. **Two demo tenants:** isolation testing uses two seeded demo tenants with deliberately overlapping slugs, table numbers, and product names.
9. **Phase 0 seeder dependencies corrected:** Phase 0 seeds only foundation data (platform admin, two demo tenants, branches, users, memberships, settings). Menu/order/demo-service seeders belong to the phases that implement those features.
10. **Redis failure is tested:** CI includes a Redis-down scenario proving core DB writes still succeed, queued work fails safe, and KDS/order tracking fall back to polling.
11. **Tool-agnostic AI workflow:** the agent workflow must work with ChatGPT Dot and Meta Muse using plain Markdown docs and GitHub evidence; no other paid AI tool is required.

---

## 3. Product vision and scope

### 3.1 Vision (retained from v2)

One platform, two faces per restaurant:

- **Front:** owner-editable landing page, live HTML menu, QR table ordering, online ordering, reservations, customer accounts, loyalty, reviews, EN/BN.
- **Back:** POS, KDS/KOT, floor plan, menu management, inventory/recipes/suppliers, staff, reports, settings, CMS, multi-branch operations.

Deployment modes:

- **Single-restaurant deployment:** one tenant, restaurant's own domain, operated for that restaurant.
- **Multi-tenant SaaS:** many tenants, subdomain/custom domain per restaurant, platform admin, subscription hardening in Phase 5.

### 3.2 Bangladesh-specific requirements (priority)

- Currency **BDT (৳)**; money stored in paisa minor units; display with Latin numerals and Bengali labels where appropriate.
- Timezone **Asia/Dhaka** by default; business-date cut-off configurable per branch.
- Phone-first customer identity; Bangladeshi mobile validation; tap-to-call on public pages.
- Payments: cash first; bKash/Nagad recorded payments early, online merchant integration later with per-tenant credentials and sandbox mode.
- VAT/service-charge configurable per tenant (inclusive/exclusive), because restaurant practice varies.
- Bilingual EN/BN public site and menu; admin English-first with BN labels where operationally useful.
- Fast on mid-range Android phones; low-bandwidth tolerance; printable bills/KOTs via browser print before thermal-printer complexity.
- Halal/dietary/allergen/spice tags are first-class menu data.

### 3.3 Non-goals for v1 (through Phase 2C)

- Native mobile apps (responsive web + QR only).
- Full offline-first POS sync (connectivity assumed; action queue is Phase 5 stretch).
- Payroll calculation (attendance/shift export only).
- Marketplace/delivery-rider network.
- Accounting ledger beyond restaurant operational finance (invoices, payments, cash reconciliation, exports for accountant).
- Public API for third parties (internal actions first; API later if needed).

---

## 4. Technology stack and version verification

Versions below were checked on 2026-12-16 against official or primary sources. Phase 0 re-verifies at scaffold time and records exact resolved versions in `CURRENT-STATE.md` and `composer.lock`/`package-lock.json`.

| Layer | Choice | Verified position (2026-12-16) | Rule |
|---|---|---|---|
| Language | PHP | PHP 8.6.0 released 19 Nov 2026; 8.6.1 RC testing in Dec 2026; PHP 8.5.13 is the latest 8.5 security patch from 19 Nov 2026 | Latest stable **compatible** patch; 8.6 gate in Phase 0 |
| Framework | Laravel 13 | Official 13.x release table: PHP **8.3–8.6**, released 17 Mar 2026, security fixes to 17 Mar 2028 | `laravel/framework:^13.0`; latest patch |
| UI reactivity | Livewire 4 | Official docs: Laravel 10+, PHP 8.1+; v4 current | Single-file components where suitable; full-page Livewire routes for staff screens |
| Client interactions | Alpine.js 3 | Bundled by Livewire | Do not install a second Alpine copy |
| CSS | Tailwind CSS 4 | Filament v5 requires Tailwind v4.1+ for custom themes | One design-token source in CSS |
| Admin | Filament 5 | Official v5 requirements: PHP 8.2+, Laravel 11.28+, Livewire 4.0+, Tailwind 4.1+ | Admin/CMS/platform only; custom theme restrained |
| Database | PostgreSQL + pgvector | Laravel 13 supports native vector workflows with pgvector | Tenant-scoped schema; vector columns only for AI features |
| Cache/queues | Redis + Horizon | Horizon requires Redis; ext-pcntl/ext-posix on server | Separate queues by priority; tenant context in every job |
| Realtime | Reverb + Echo | First-party WebSocket server; Laravel 13 supported | Private/presence channels tenant-scoped; polling fallback |
| AI | Laravel AI SDK (`laravel/ai`) | First-party; PHP 8.3+, Laravel 12/13; agents, embeddings, vector stores | Behind internal AI gateway; provider keys server-side only |
| Tests | Pest 4 | Laravel 13 upgrade path uses Pest ^4 | Feature/unit/architecture tests; tenant-isolation suite mandatory |
| Style | Laravel Pint | First-party formatter | CI check mode; no style debates in review |
| Static analysis | Larastan 3 | Requires PHP 8.2+, Laravel 11.15+/13 supported | Start level 5, raise deliberately; baseline only with expiry notes |
| CI | GitHub Actions | — | Test, Pint, Larastan, `composer audit`, frontend build, migration smoke test |

**PHP decision gate (Phase 0, blocking):**

1. Scaffold on PHP 8.6 latest stable available in the dev/CI environment.
2. Run `composer update` resolution, full Pest suite, Larastan, Pint, Filament install, Reverb/Horizon boot checks, and frontend build.
3. Record results in `DECISIONS.md` (ADR: PHP runtime).
4. If all pass: PHP 8.6 is the runtime. If any required dependency fails: runtime is latest PHP 8.5 patch, with a dated 8.6 upgrade task and the failing dependency named.
5. CI runs a matrix: primary runtime + previous supported PHP patch, so upgrades are evidence-based.

**Dependency policy:** no end-of-life PHP/Laravel branches; security releases applied promptly; `composer audit` in CI; Dependabot or equivalent for Composer/npm; exact versions locked; major upgrades only through a written ADR and a green full-suite run.

---

## 5. System architecture

### 5.1 Modular monolith

One Laravel application, one database, one deployable unit. Modules are namespaces/folders with explicit boundaries; cross-module calls go through actions/services/events, never by reaching into another module's models from Blade/Livewire components.

```text
app/
  Modules/
    Platform/        # tenants, plans (later), platform admin, feature flags
    Identity/        # users, memberships, roles, permissions, PIN switch
    Tenancy/         # tenant resolution, scoping, settings, branding
    Menu/            # categories, products, modifiers, availability, pricing
    Floor/           # branches, tables, table sessions, reservations, floor plan
    Ordering/        # orders, order items, channels, guest QR flow
    Kitchen/         # kitchen tickets, stations, KDS, 86 actions
    Billing/         # invoices, payments, allocations, refunds, cash sessions
    Inventory/       # ingredients, recipes, stock, suppliers, purchases
    Customers/       # customer accounts, addresses, loyalty, reviews
    Cms/             # public site content, media, offers, QR sheets
    Reports/         # dashboards, Z-report, exports, analytics queries
    Ai/              # AI gateway, agents, embeddings, evals, insights
    Notifications/   # waiter calls, bill requests, future SMS/email
  Support/           # Money, BusinessDate, Idempotency, Audit, Tenancy helpers
```

Module rules:

- Each module owns its models, actions, policies, Livewire components, Filament resources, jobs, events, and tests.
- Write operations are **actions** (e.g., `PlaceOrder`, `AllocatePayment`, `CloseCashSession`) with typed inputs, authorization, transaction boundaries, and audit writes.
- Read-heavy screens use query objects/view models; no business rules in Blade.
- Domain events (`OrderPlaced`, `KitchenTicketReady`, `PaymentAllocated`, `StockLow`) decouple modules; listeners are queued where they do slow work.
- Shared kernel stays tiny: `Money`, `BusinessDate`, tenant context, audit, idempotency, media handling.

### 5.2 Surfaces

| Surface | Tech | Users | Notes |
|---|---|---|---|
| Public site | Blade + Livewire islands, SSR-friendly | Guests/customers | SEO, fast menu, EN/BN, sticky CTA |
| QR ordering | Livewire full-page, mobile-first | Table guests | Signed table token; optional session PIN; realtime status |
| Customer account | Livewire | Registered customers | Orders, reservations, loyalty, addresses |
| POS | Custom Livewire | Waiter/cashier/manager | Speed-first; keyboard/touch; server-side money |
| KDS | Custom Livewire + Reverb | Kitchen/expo | Full-screen; station filters; timers; sound; polling fallback |
| Back office | Filament 5 (custom theme) | Owner/manager | Menu, CMS, staff, inventory, reports, settings |
| Platform admin | Filament 5 separate panel | MH/platform | Tenants, feature flags, support impersonation with audit |

### 5.3 Request and data flow (order example)

1. Guest opens QR link → tenant + table resolved from signed token → menu read from tenant-scoped query.
2. Guest submits cart with an **idempotency key** → `PlaceOrder` action validates tenant/branch/table session, prices from server-side menu snapshots, creates order + items + kitchen ticket(s) in one transaction.
3. Domain events broadcast to tenant/branch channels; KDS updates via Reverb; polling fallback reads the same state.
4. Kitchen advances ticket items; fulfilment status rolls up to order/table session.
5. Cashier creates invoice(s) from billable lines; payments allocated to invoices; cash payments attach to the open cash register session.
6. Reports read from orders/invoices/payments using **business_date**, not raw calendar date.

### 5.4 Deployment shape (initial)

Single VPS or Laravel-friendly host: Nginx + PHP-FPM, PostgreSQL, Redis, Horizon workers, Reverb process, scheduler, object/file storage. Single-tenant deployments use the same shape with one tenant. Scaling path: separate Reverb/queue workers first; database read replicas and per-tenant databases are explicitly out of scope until evidence demands them.

---

## 6. Multi-tenancy strategy

### 6.1 Model

- **Single database, shared schema.** Every tenant-owned table has `tenant_id`; branch-owned tables also have `branch_id`.
- Tenant resolution order: custom domain → subdomain → path fallback (dev/demo) → configured single tenant (single-restaurant deployment).
- A `TenantContext` is resolved per request/job/channel and is required before any tenant-owned query runs.

### 6.2 Isolation layers (defense in depth)

1. **Database:** global Eloquent scope via `BelongsToTenant`; composite unique constraints include `tenant_id`/`branch_id`; foreign keys prevent cross-tenant references where practical; policies check membership + branch assignment.
2. **Storage:** paths `tenants/{tenant_id}/...`; media records tenant-owned; signed URLs scoped and short-lived.
3. **Queues:** every job carries `tenant_id` (and `branch_id` where relevant); job middleware restores tenant context and fails closed if missing.
4. **Cache:** cache keys prefixed `tenant:{id}:...`; no unprefixed tenant data in shared cache.
5. **Broadcasting:** private channels named `tenant.{id}.branch.{id}....`; channel authorization checks membership/role or guest table-session token.
6. **Exports/search/AI:** exports, embeddings, and AI retrieval always filter by tenant (and branch where applicable) before ranking/generation.
7. **Tests:** cross-tenant read/write/channel/job/cache tests are release-blocking.

### 6.3 Platform-admin exceptions

Platform code paths that cross tenants must be explicit (`withoutTenantScope` only inside Platform module actions), require platform role, and write audit entries. Support impersonation is time-boxed, banner-visible, and audited.

### 6.4 Single-tenant mode

`TENANCY_MODE=single` fixes the tenant from configuration, hides platform UI, and uses the restaurant domain. The schema and tests remain identical; only resolution and operations differ.

---

## 7. Domain model and ERD

### 7.1 ERD (core relationships)

```mermaid
erDiagram
  TENANTS ||--o{ BRANCHES : has
  TENANTS ||--o{ TENANT_MEMBERSHIPS : grants
  USERS ||--o{ TENANT_MEMBERSHIPS : belongs
  TENANTS ||--o{ CATEGORIES : owns
  CATEGORIES ||--o{ PRODUCTS : contains
  PRODUCTS ||--o{ MODIFIER_GROUPS : has
  MODIFIER_GROUPS ||--o{ MODIFIERS : contains
  BRANCHES ||--o{ TABLES : has
  TABLES ||--o{ TABLE_SESSIONS : hosts
  TABLE_SESSIONS |o--o{ ORDERS : contains
  BRANCHES ||--o{ ORDERS : receives
  CUSTOMERS |o--o{ ORDERS : places
  ORDERS ||--o{ ORDER_ITEMS : lines
  ORDER_ITEMS ||--o{ ORDER_ITEM_MODIFIERS : snapshots
  ORDERS ||--o{ KITCHEN_TICKETS : creates
  KITCHEN_TICKETS ||--o{ KITCHEN_TICKET_ITEMS : lines
  TABLE_SESSIONS ||--o{ INVOICES : billed_by
  ORDERS ||--o{ INVOICES : billed_by
  INVOICES ||--o{ INVOICE_LINES : lines
  INVOICES ||--o{ PAYMENT_ALLOCATIONS : settled_by
  PAYMENTS ||--o{ PAYMENT_ALLOCATIONS : allocated
  CASH_REGISTER_SESSIONS ||--o{ PAYMENTS : collects
  BRANCHES ||--o{ CASH_REGISTER_SESSIONS : opens
  BRANCHES ||--o{ RESERVATIONS : books
  CUSTOMERS ||--o{ RESERVATIONS : makes
  PRODUCTS ||--o{ RECIPES : consumes
  INGREDIENTS ||--o{ RECIPES : used_in
  INGREDIENTS ||--o{ STOCK_BATCHES : stocked
  INGREDIENTS ||--o{ STOCK_MOVEMENTS : journaled
  SUPPLIERS ||--o{ PURCHASES : supplies
  PURCHASES ||--o{ PURCHASE_ITEMS : lines
  CUSTOMERS ||--o{ LOYALTY_TRANSACTIONS : earns
  ORDERS ||--o{ REVIEWS : reviewed
  TENANTS ||--o{ SITE_CONTENTS : publishes
  SITE_CONTENTS ||--o{ SITE_CONTENT_REVISIONS : versioned_by
  TENANTS ||--o{ MEDIA : owns
  BRANCHES ||--o{ CASH_REGISTERS : operates
  CASH_REGISTERS ||--o{ CASH_REGISTER_SESSIONS : opened_as
  TABLE_SESSIONS ||--o{ TABLE_SESSION_EVENTS : history
  TABLE_SESSIONS ||--o{ SERVICE_REQUESTS : raises
  BRANCHES ||--o{ WAITLIST_ENTRIES : queues
  RESERVATIONS |o--o{ WAITLIST_ENTRIES : may_create
  PAYMENTS ||--o{ REFUNDS : reversed_by
  INVOICES ||--o{ REFUNDS : credited
  TENANTS ||--o{ TENANT_SETTINGS : configures
  BRANCHES |o--o{ TENANT_SETTINGS : overrides
  BRANCHES |o--o{ TENANT_MEMBERSHIPS : assigns
  TENANTS |o--o{ DOMAIN_EVENT_OUTBOX : emits
```

### 7.2 Table catalogue

All money columns are integer minor units (`*_minor`), currency `BDT` unless tenant settings say otherwise. All tenant-owned tables include `tenant_id`, `created_at`, `updated_at`; mutable aggregates also include an integer `version` column for optimistic locking (incremented on every update; stale writes are rejected). Soft deletes only where recovery matters (menu, customers, staff memberships), never for financial records. Financial records are corrected by reversal records, never by silent edits.

**Platform & identity**

- `tenants`: id, name, slug (**globally unique** across all tenants), domain, subdomain, status, plan, subscription_status, default_locale, timezone, currency, version, created/updated. Tenant-owned identifiers (branch slugs, table numbers, invoice numbers) are unique only within their tenant/branch scope and may overlap between restaurants.
- `branches`: id, tenant_id, name, slug (unique per tenant), address, phone, timezone, business_day_cutoff (time), is_active, version.
- `users`: id, name, email (unique), phone (nullable unique), password, is_platform_admin, last_login_at.
- `tenant_memberships`: id, tenant_id, user_id, branch_id (nullable; null = all branches of the tenant), role, status, pin_hash (nullable), invited_at, joined_at; unique(tenant_id,user_id).
- `branch_assignments`: id, tenant_id, branch_id, membership_id; unique(branch_id,membership_id).
- `audit_logs`: id, tenant_id nullable, branch_id nullable, actor_type/id, action, subject_type/id, before/after JSON, ip, user_agent, created_at.

**Menu**

- `categories`: id, tenant_id, name_en, name_bn, slug, sort_order, is_active, available_from/to (nullable).
- `products`: id, tenant_id, category_id, name_en, name_bn, description_en, description_bn, price_minor, cost_price_minor nullable, photo_media_id, prep_minutes, spice_level, dietary_tags JSON, allergens JSON, is_available, paused_until, sort_order.
- `branch_products`: id, tenant_id, branch_id, product_id, price_override_minor nullable, is_available; unique(branch_id,product_id).
- `modifier_groups`: id, tenant_id, product_id nullable, category_id nullable, name_en/bn, min_select, max_select, is_required.
- `modifiers`: id, tenant_id, modifier_group_id, name_en/bn, price_delta_minor, is_available.

**Floor, sessions, reservations**

- `tables`: id, tenant_id, branch_id, name, zone, seats, qr_token_hash, status_cache, pos_x, pos_y, version.
- `table_sessions`: id, tenant_id, branch_id, table_id, business_date, status, guest_count, opened_by_membership_id, opened_at, closed_at, pin_hash nullable, source (staff/qr/reservation), version.
- `table_session_events`: id, tenant_id, branch_id, table_session_id, event (opened/transferred/merged_in/merged_out/bill_requested/settling/closed/cancelled), from_table_id nullable, to_table_id nullable, actor_membership_id nullable, meta JSON, created_at. Append-only history; merges/transfers are explained here, never by rewriting the session.
- `service_requests`: id, tenant_id, branch_id, table_session_id, type (call_waiter/request_bill/water/other), status (open/acknowledged/done/cancelled), requested_by (guest/staff), acknowledged_by_membership_id nullable, created_at, resolved_at nullable. Idempotent per session+type while open.
- `reservations`: id, tenant_id, branch_id, customer_id nullable, name, phone, party_size, reserved_for (datetime), status, table_id nullable, notes, version.
- `waitlist_entries`: id, tenant_id, branch_id, reservation_id nullable, name, phone, party_size, status (waiting/notified/seated/expired/cancelled), quoted_wait_minutes nullable, created_at, notified_at nullable, seated_table_session_id nullable.

**Ordering & kitchen**

- `orders`: id, tenant_id, branch_id, table_session_id nullable, customer_id nullable, channel (pos/qr/online/phone), type (dine_in/takeaway/delivery), business_date, order_status, fulfilment_status, payment_status_cache, idempotency_key, placed_by_membership_id nullable, guest_name/phone nullable, notes, placed_at, version. Unique(tenant_id, idempotency_key).
- `order_items`: id, tenant_id, order_id, product_id, name_snapshot_en/bn, unit_price_minor_snapshot, qty, line_total_minor, fulfilment_status, station, note, served_at nullable, voided_at nullable.
- `order_item_modifiers`: id, tenant_id, order_item_id, modifier_id nullable, name_snapshot, price_delta_minor_snapshot.
- `kitchen_tickets`: id, tenant_id, branch_id, order_id, table_session_id nullable, station, status, priority, fired_at, ready_at, completed_at.
- `kitchen_ticket_items`: id, tenant_id, kitchen_ticket_id, order_item_id, qty, status, started_at, ready_at.
- `order_events`: id, tenant_id, order_id, event, actor, meta JSON, created_at.

**Billing & cash**

- `invoices`: id, tenant_id, branch_id, table_session_id nullable, order_id nullable, business_date, invoice_no, status, subtotal_minor, discount_minor, service_charge_minor, vat_minor, total_minor, paid_minor_cache, balance_minor_cache, issued_at, voided_at nullable, void_reason nullable, version. Snapshots at issue: tenant_name_snapshot, branch_name_snapshot, currency_snapshot, vat_rate_snapshot, vat_mode_snapshot, service_charge_rate_snapshot, customer_label_snapshot, receipt_footer_snapshot.
- `invoice_lines`: id, tenant_id, invoice_id, order_item_id nullable, description_snapshot, qty, unit_price_minor, line_total_minor, discount_minor, vat_minor.
- `payments`: id, tenant_id, branch_id, cash_register_session_id nullable, method (cash/bkash/nagad/card/bank), amount_minor, tendered_minor nullable, change_minor nullable, reference nullable, status (captured/failed/refunded/partially_refunded), received_by_membership_id, received_at, business_date, idempotency_key, version. Unique(tenant_id, idempotency_key).
- `payment_allocations`: id, tenant_id, payment_id, invoice_id, amount_minor, allocated_at, idempotency_key. Unique(tenant_id, idempotency_key) and unique(payment_id, invoice_id, idempotency_key); allocation sums are validated transactionally against payment amount and invoice balance.
- `refunds`: id, tenant_id, branch_id, payment_id, invoice_id, amount_minor, reason_code, approved_by_membership_id, status (requested/approved/paid/rejected), cash_register_session_id nullable (set when cash is paid out), idempotency_key, original_payment_amount_snapshot, original_invoice_total_snapshot, created_at, paid_at nullable. Unique(tenant_id, idempotency_key). A refund reverses allocations; it never edits the original payment.
- `cash_registers`: id, tenant_id, branch_id, name, is_active, version. A branch may operate multiple registers; each session belongs to one register.
- `cash_register_sessions`: id, tenant_id, branch_id, cash_register_id, business_date, opened_by, opened_at, opening_float_minor, closed_by nullable, closed_at nullable, expected_cash_minor nullable, counted_cash_minor nullable, variance_minor nullable, status, version. Unique open session per register (enforced transactionally).
- `cash_movements`: id, tenant_id, cash_register_session_id, type (in/out/drop/payout), amount_minor, reason, actor, created_at.

**Customers, loyalty, reviews**

- `customers`: id, tenant_id, name, phone, email nullable, password nullable, loyalty_points_cache, status; unique(tenant_id,phone).
- `customer_addresses`: id, tenant_id, customer_id, label, address, zone, is_default.
- `loyalty_transactions`: id, tenant_id, customer_id, order_id nullable, invoice_id nullable, points_delta, reason, created_at.
- `reviews`: id, tenant_id, branch_id, order_id, customer_id nullable, rating, body, is_visible.

**Inventory**

- `ingredients`: id, tenant_id, name, unit, reorder_level, is_active.
- `recipes`: id, tenant_id, product_id, ingredient_id, qty_per_unit, unit, modifier_id nullable.
- `stock_batches`: id, tenant_id, branch_id, ingredient_id, qty_remaining, unit_cost_minor, expiry_date, received_at.
- `stock_movements`: id, tenant_id, branch_id, ingredient_id, stock_batch_id nullable, type (in/out/sale/waste/adjust/transfer), qty_delta, reason, ref_type/id, actor, created_at.
- `suppliers`: id, tenant_id, name, phone, address, notes.
- `purchases`: id, tenant_id, branch_id, supplier_id, status, total_minor, received_at nullable.
- `purchase_items`: id, tenant_id, purchase_id, ingredient_id, qty, unit_cost_minor, expiry_date nullable.

**CMS, media, settings, AI**

- `site_contents`: id, tenant_id, section_key, locale, content JSON, is_published, published_at, version; unique(tenant_id,section_key,locale).
- `site_content_revisions`: id, tenant_id, site_content_id, revision_no, content JSON, change_note nullable, edited_by_membership_id, created_at. Every publish creates a revision; rollback republishes an older revision as a new revision.
- `domain_event_outbox`: id, tenant_id nullable, event_type, aggregate_type/id, payload JSON, status (pending/dispatched/failed), attempts, available_at, dispatched_at nullable, created_at. Written in the same transaction as the aggregate change; a relay dispatches after commit.
- `media`: id, tenant_id, branch_id nullable, disk, path, mime, size, alt_en/bn, uploaded_by.
- `tenant_settings`: id, tenant_id, branch_id (nullable; null = tenant-wide), key, value JSON; unique per (tenant_id, branch_id, key) enforced by the settings service. (Typed settings service wraps this.)
- `ai_documents`: id, tenant_id, branch_id nullable, source_type, source_id, locale, content, embedding vector, content_hash, indexed_at.
- `ai_runs`: id, tenant_id, feature, provider, model, prompt_version, input_hash, output_summary, tokens_in/out, cost_minor_estimate, latency_ms, status, created_at. (No raw secrets; minimized content retention.)
- `ai_evaluations`: id, tenant_id nullable, feature, dataset_version, case_id, expected, actual, score, passed, notes, created_at.

### 7.3 Indexing and integrity rules

- Composite indexes: `(tenant_id, branch_id, business_date)` on orders/invoices/payments; `(tenant_id, status)` on operational queues; `(branch_id, table_id, status)` on table sessions; unique `(tenant_id, idempotency_key)` on orders; unique `(branch_id, business_date, invoice_no)`.
- Financial tables are append/correct-by-reversal: voids/refunds create records; issued invoice totals never silently mutate.
- Snapshots: order/invoice lines snapshot names/prices/modifiers so menu edits never rewrite history.
- Derived caches (`paid_minor_cache`, table status) are rebuildable from source records and covered by reconciliation tests.

---

## 8. Business rules and state machines

### 8.1 Three separate statuses (core v3 rule)

An order's life is tracked on three independent axes. Collapsing them was v2's main modeling weakness.

**Order status** (commercial acceptance): `draft → placed → accepted → completed`, with `cancelled` exit. QR orders enter as `placed`; staff POS orders may start `draft` until fired.

**Fulfilment status** (kitchen/service progress): `not_started → queued → preparing → partially_ready → ready → partially_served → served`, with `voided` per item. Order-level fulfilment rolls up from item/ticket states.

**Payment status** (financial settlement, derived from invoices/allocations): `unpaid → partially_paid → paid`, with `refunded`/`partially_refunded` and `void` at invoice level. Payment status is computed, cached, and reconcilable — never hand-edited.

### 8.2 Table session state machine

`open → bill_requested → settling → closed`, with `cancelled` for no-order sessions. Rules:

- A table has at most one `open/bill_requested/settling` session (enforced transactionally).
- QR ordering requires an open session; staff may open it, or the first QR order opens it if tenant settings allow.
- Transfer moves the session to another table; merge combines sessions by moving orders and closing the source with an audit event.
- A session closes only when fulfilment is terminal or explicitly overridden by manager, and invoices are paid/voided or moved to a tracked unpaid state.

### 8.3 Kitchen ticket state machine

`new → preparing → ready → completed`, with `held` and `cancelled`. Ticket items: `queued → preparing → ready → served` / `voided`. Rules:

- Firing an order creates one ticket per station present in its items.
- KDS timers start at `fired_at`; late thresholds are tenant settings (amber/red minutes).
- “86” marks a product/branch-product unavailable immediately across POS, QR, and public menu; already-placed items are unaffected and staff are prompted to substitute/void.
- Completing all ticket items rolls the order fulfilment forward; expo view shows table-session readiness.

### 8.4 Invoice and payment allocation rules

- Invoices are issued from billable order lines of a table session (dine-in) or order (takeaway/delivery).
- Split bill strategies: by item, by seat/guest share, evenly, custom amounts. Each split produces invoice(s) whose line allocations sum exactly to the billable total.
- A payment may allocate across multiple invoices; an invoice may receive multiple payments. Allocation sum never exceeds payment amount or invoice balance.
- Partial payments keep the invoice `partially_paid`; overpayment becomes change (cash) or a refundable credit record — never silent rounding.
- Voids require reason code + permission; refunds require approval threshold by role; both write an audit record. A cash refund is counted exactly once in cash reconciliation — as a paid cash refund by refund ID (Section 8.5) — and never again as a generic cash-out movement; the refund record itself is the cash record.
- Invoice numbers are sequential per branch per business date; gaps from voids are explained by void records, not reused numbers.

### 8.5 Business date and cash sessions

- Each branch has a timezone (default Asia/Dhaka) and a **business-day cut-off** (default 04:00). Orders/invoices/payments store `business_date` computed at creation.
- A cash register session is opened per cash register per business date with an opening float. Cash payments, cash refunds paid out, and cash movements must attach to an open session of that register.
- Close-out (no double-counting rule, normative): expected cash = opening float + Σ captured cash payments in the session (by payment ID, tendered − change) − Σ paid cash refunds in the session (by refund ID) + cash-in movements − cash-out movements. Each payment and each refund enters this formula exactly once, by its own ID, at the moment cash is captured or paid out. Cash-in/out movements cover only non-sale cash (float top-ups, petty cash, bank drops) and must never duplicate a payment or refund. Payment allocations settle invoices; they are **not** counted as cash. A refund reverses allocations for invoice-balance purposes, but the cash side is recognised only through the paid-refund term above — the two views reconcile, they do not add. Invoice paid/balance caches derive from allocations minus refund reversals and must reconcile to the same totals.
- Z-report is generated from business-date records and the closed cash session; reprinting is allowed, editing history is not.

### 8.6 Reservations

`requested → confirmed → seated → completed`, with `cancelled` and `no_show`. Seating a reservation opens/links a table session. Waitlist entries promote manually (v1) with staff confirmation.

### 8.7 Inventory rules (Phase 3 depth, schema-ready earlier)

- Sale deduction happens on fulfilment completion (served) by default, using recipes and FEFO batches; void before serve reverses nothing because nothing deducted; waste after serve is a separate movement.
- Stock never goes negative silently: deduction clamps with a variance movement and low-stock alert if batches are insufficient (configurable strict mode for mature operations).
- Every stock change is a `stock_movements` row; batch quantities are derived/reconcilable.

### 8.8 Duplicate-order and concurrency rules

- Every order, payment, refund, and payment-allocation submission carries a tenant-scoped idempotency key (UUID from client/session). Re-submitting the same key returns the original record; unique constraints make duplicates impossible even under races.
- Table-session open/transfer/merge, invoice issue, payment allocation, and refund approval/payment run in DB transactions with row locks (`lockForUpdate`) on session/invoice/payment/refund rows. Allocation validation (Σ allocations ≤ payment amount; Σ allocations − Σ refund reversals ≤ invoice total) happens inside the same transaction.
- Optimistic `version` columns on mutable aggregates guard stale-screen edits; conflicts return a refresh prompt, not data loss.
- Domain events dispatch **only after successful commit**. Listeners that must not be lost use the `domain_event_outbox`; broadcasts are after-commit and clients refetch authoritative state.
- QR guest actions are rate-limited per table token + IP; service requests (waiter call/bill request) are idempotent while open, not repeated inserts.

---

## 9. Money, pricing, tax, and rounding

- All money is stored as **integer minor units** (BDT paisa). A `Money` value object handles arithmetic, allocation, and formatting; floats are banned in money paths (Larastan/architecture test).
- Prices are server-authoritative. Clients submit product/modifier IDs and quantities only.
- Line total = (unit price + modifier deltas) × qty, computed in minor units.
- Discounts: percentage discounts compute per-invoice with largest-remainder allocation across lines so line discounts sum to invoice discount exactly.
- Service charge and VAT: tenant settings define rate and inclusive/exclusive mode. Exclusive VAT is added after discount; inclusive VAT is extracted from prices for reporting. The chosen mode is snapshotted on the invoice.
- Rounding: round half-up at defined points only (percentage discount, VAT). Split-even allocations distribute remainder paisa deterministically (first shares get +1 paisa) and record the allocation.
- Formatting: `৳1,250.50` style display; receipts may show whole-taka rounding only if tenant setting enables it, with the rounding difference recorded as a line.

---

## 10. Roles and permission matrix

Permissions are enforced by policies + membership role + branch assignment. PIN fast-switch re-authenticates the acting membership on shared terminals and is audited.

| Capability | Platform | Owner | Manager | Waiter/Cashier | Kitchen | Customer | Guest (QR) |
|---|---:|---:|---:|---:|---:|---:|---:|
| Manage tenants/platform | ✓ | — | — | — | — | — | — |
| Tenant settings/branding | — | ✓ | view | — | — | — | — |
| Menu/CMS edit | — | ✓ | ✓ | — | 86 only | — | — |
| Staff/memberships | — | ✓ | ✓ (limited) | — | — | — | — |
| Open/transfer/merge table session | — | ✓ | ✓ | ✓ | — | — | open via QR if enabled |
| Place/edit order | — | ✓ | ✓ | ✓ | — | own online | own QR order |
| Void item/order | — | ✓ | ✓ | reason + limit | — | — | — |
| KDS advance tickets | — | ✓ | ✓ | view | ✓ | — | — |
| Issue invoice/split bill | — | ✓ | ✓ | ✓ | — | — | request bill |
| Take payment | — | ✓ | ✓ | ✓ | — | own online later | counter/online later |
| Refund | — | ✓ | ✓ threshold | request only | — | — | — |
| Cash session open/close | — | ✓ | ✓ | open/count | — | — | — |
| Inventory/purchases | — | ✓ | ✓ | — | waste entry | — | — |
| Reports/exports | platform only | ✓ | ✓ | day summary | — | — | — |
| Reservations manage | — | ✓ | ✓ | ✓ | — | own | request |
| AI insights approve | — | ✓ | ✓ | — | — | — | — |

Branch rule: membership alone is not enough for branch operations; the membership must be assigned to the branch (owners implicitly all branches in their tenant).

---

## 11. Screen and navigation inventory

### Public / customer

1. Tenant home (landing): hero, today strip, highlights, menu preview, reservation block, gallery, about, reviews, visit us.
2. Full menu: categories, search, dietary/allergen/spice filters, item detail modal/page.
3. QR table menu: session-aware menu, cart, modifiers, order tracking, call waiter, request bill.
4. Online order: cart, checkout (pickup/delivery), order tracking.
5. Reservation: book, confirmation, manage/cancel via phone verification link.
6. Customer account: login/register (phone-first), orders, re-order, addresses, reservations, loyalty, reviews.
7. AI menu assistant (Phase 4): chat panel grounded in menu data with item citations.

### Staff operations

8. POS: table grid/floor mini-map, order builder, modifiers, split bill, payment, receipt print.
9. Floor plan: zones, table states, session open/transfer/merge, reservation seating.
10. KDS: station boards, expo view, ticket detail, 86 quick action, timers/sound.
11. Orders queue: channels unified, filters by status/business date, order detail timeline.
12. Reservations board: day view, waitlist, seat/cancel/no-show.
13. Cash: open session, movements, close-out count, variance approval, Z-report.
14. Reports: dashboard, Z-report, item/category sales, peak hours, payments, voids/refunds, exports.

### Back office (Filament)

15. Menu: categories, products, modifiers, branch availability/pricing, import.
16. Site/CMS: sections, offers, gallery, hours, preview/publish, QR sheet generator, reviews moderation.
17. Inventory: ingredients, recipes, stock, movements, counts, suppliers, purchases.
18. Staff: memberships, branch assignments, PINs, shifts/attendance.
19. Settings: VAT/service charge, currency, business-day cut-off, feature toggles, receipt text, payment credentials.
20. Platform: tenants, status, feature flags, support impersonation, system health.

Navigation rule: staff land on their job screen (POS for cashier, KDS for kitchen, dashboard for manager). Every operational screen shows tenant/branch/business-date context and connection state.

---

## 12. UI/UX design system

Direction: **Apple-inspired restraint** — generous whitespace, strong typography, subtle surfaces, hairline borders, restrained blue accents, native-feeling interactions. No neon, glow, decorative gradients, AI badges, or oversized marketing text.

- **Tokens:** color (surface, muted surface, text, muted text, border, accent blue, success/amber/danger for status only), spacing scale, radius, shadows (subtle), type scale. Tenant branding changes logo + accent only.
- **Typography:** one Latin family + Hind Siliguri/Noto Sans Bengali for BN; matched line-heights; tabular numerals for money/timers.
- **Components:** buttons (primary/secondary/danger), inputs, selects, quantity steppers, menu rows, cart drawer, ticket cards, table tiles, status chips, dialogs, toasts, empty states, skeletons. Each component documented in `DESIGN-SYSTEM.md` with states (hover/focus/disabled/loading/error).
- **Touch & speed:** targets ≥44px; POS/KDS optimized for minimal taps; keyboard shortcuts for POS search/payment; KDS readable at distance.
- **Accessibility:** visible focus, labels for all inputs, color never the only status signal (icon/text too), contrast-checked status colors, reduced-motion respect.
- **Public performance budget:** menu page interactive on mid-range Android over 4G; images responsive/compressed; no PDF menus.
- **Print:** bill and KOT print stylesheets (browser print first); receipt shows tenant/branch, invoice no, business date/time, lines, VAT/service/discount, payment summary, footer.

---

## 13. Security, privacy, and audit

- Authentication: staff email/password + optional PIN switch; customers phone-first with password/OTP-ready design; platform admin separate guard/panel.
- Authorization: policies per action; membership + branch checks; guest QR tokens are signed, table-bound, rotatable, and rate-limited.
- Tenant isolation tests are mandatory (Section 6.2). Any `withoutTenantScope` outside Platform actions fails architecture tests.
- Secrets: provider/payment keys in environment/secret storage only; per-tenant payment credentials encrypted at rest; never in docs, logs, or AI prompts.
- Audit: financial voids/refunds, price/settings changes, membership changes, impersonation, exports, and AI approvals write audit logs with before/after.
- Privacy: customer data minimized; AI features use tenant operational data only; no customer PII in prompts beyond necessity; retention settings for AI runs/logs.
- Backups: automated DB + media backups; encrypted off-site copy; **restore drill** documented and rehearsed before Phase 2B release and monthly after; single-tenant export (DB dump + media + settings) supported.
- Security maintenance: `composer audit`, npm audit, dependency updates, PHP/Laravel security releases applied promptly; security headers, CSRF, rate limits, file-upload validation.

---

## 14. Reliability: transactions, queues, realtime

- **Transactions:** order placement, invoice issue, payment allocation, cash close, stock deduction, and table transfer/merge are transactional actions.
- **Queues (Horizon):** queues `critical` (broadcasts, payment side-effects), `default`, `reports`, `ai`, `media`. Jobs are tenant-aware, idempotent where retried, and monitored with failed-job alerts.
- **Realtime:** Reverb private channels per tenant/branch; events carry IDs + minimal payloads, clients refetch authoritative state. Polling fallback every few seconds on KDS/order-tracking when sockets disconnect; visible connection badge.
- **Failure modes:** payment recorded but broadcast failed → state still correct, clients converge by polling; AI provider down → feature shows fallback; Redis down → queues pause safely, POS core reads/writes continue on DB.
- **Observability:** structured logs with tenant/branch/request IDs; Horizon dashboard; uptime/health endpoint; error tracking hook (provider chosen at deployment).

---

## 15. Testing and acceptance criteria

### 15.1 Test strategy (Pest)

- **Unit:** Money arithmetic/rounding/allocation, BusinessDate cut-off, state-machine transitions, pricing/VAT calculations.
- **Feature:** every action's happy path + authorization + validation; POS order-to-paid flow; QR guest flow; reservation seating; cash close variance.
- **Tenant isolation suite:** cross-tenant reads/writes, storage paths, cache keys, broadcast channel auth, queued job context, AI retrieval scoping.
- **Concurrency/idempotency:** duplicate order submission, double payment allocation, simultaneous table-session open, split-bill sum integrity.
- **Architecture tests:** module boundaries, no floats in money paths, no `withoutTenantScope` outside Platform, Livewire components contain no direct cross-module model writes.
- **Browser/E2E (targeted):** public menu → QR order → KDS ready → POS payment → receipt; run on phase gates, not every commit if slow.
- **AI evals:** golden datasets per AI feature (Section 17); regression thresholds block AI releases.

### 15.2 Quality gates

- CI must pass: Pest, Pint (check), Larastan, `composer audit`, frontend build, migration + seed smoke test.
- Coverage expectation: money/tenancy/state-machine code near-total; overall coverage tracked as a signal, not a vanity target.
- Every phase ends with: tests green, role-by-role click-through on demo tenant, tenant-isolation suite green, docs updated, demo data refreshed, screenshots captured for portfolio.

### 15.3 Acceptance examples (release-blocking)

- Two tenants with identical table numbers/product slugs operate without interference.
- Same QR order submitted twice creates one order and one kitchen ticket set.
- Split bill allocations sum to invoice total to the paisa in all strategies.
- Cash close variance equals hand-computed expected cash in seeded scenario.
- KDS works with Reverb stopped (polling) and recovers when Reverb returns.
- Restore drill: fresh environment restored from backup passes smoke tests.

---

## 16. CI/CD and deployment strategy

- **GitHub Actions:** on PR/push — PHP matrix (primary + previous supported), Composer install, Pint, Larastan, Pest, `composer audit`, npm build, migration smoke test with PostgreSQL + Redis services.
- **Environments:** local (Termux/cloud dev), staging (demo tenant), production. `.env` per environment; secrets never committed.
- **Deploy:** build assets, migrate with care (backward-compatible migrations for zero-downtime where feasible), restart Horizon/Reverb, health check, rollback note in `CHANGELOG.md`.
- **Phone-managed operations:** deploys triggered from GitHub (Actions workflow_dispatch) so MH can release from Android; runbooks in `ARCHITECTURE.md`/`SECURITY.md` include backup, restore, queue restart, and incident steps in phone-readable form.
- **Demo tenant:** seeded fictional Dhaka restaurant with bilingual menu, tables, orders, and cash session; resettable on staging for portfolio demos.

---

## 17. AI architecture, evaluation, and metrics

AI features are differentiators, never blockers for core operations. Every AI output is a suggestion requiring human approval where it changes data or money.

### 17.1 AI gateway

- All AI calls go through an internal gateway using the Laravel AI SDK: provider/model selection, prompt versions, tenant context, cost/latency logging (`ai_runs`), retries, and fallbacks.
- Data boundary: prompts receive the minimum tenant data needed; menu RAG retrieves only the current tenant's published menu documents; customer PII excluded unless a feature explicitly needs it and settings allow it.
- Embeddings stored in `ai_documents` (pgvector) with content hash + indexed_at; menu changes re-index via queued job.

### 17.2 Features

1. **Weekly sales insights:** deterministic report queries first (sales, items, peak hours, deltas); LLM only narrates computed facts in EN/BN. Fallback: templated summary.
2. **Stock-out prediction:** moving-average consumption from recipes/sales; LLM optional for explanation. Fallback: reorder-level alerts.
3. **Menu Q&A (RAG):** retrieves tenant menu documents; answers cite product IDs/names/prices; allergen answers must be conservative (“ask staff” when data incomplete). Fallback: filtered menu search.
4. **Menu engineering:** popularity × margin matrix computed deterministically; LLM suggests actions. Fallback: matrix table only.
5. **Prep demand forecast (stretch):** weekday/item forecasts from order history.
6. **AI menu import (stretch):** photo → draft menu items → owner approval before publish.

### 17.3 Evaluation datasets and metrics

- **Menu Q&A golden set:** EN/BN questions (spice, budget, allergens, halal, group size) with expected product IDs and forbidden claims. Metrics: groundedness (cited items exist & available), allergen safety (no unsupported “safe” claims), price accuracy, fallback correctness.
- **Insights eval:** seeded sales weeks with known deltas; metric: factual consistency of narration vs computed facts.
- **Forecast eval:** backtesting on demo/synthetic history; metric: MAPE vs naive baseline; ship only if it beats baseline.
- **Operational metrics:** latency p95, cost per tenant/month, error rate, approval rate of suggestions. Budgets set per feature; exceeding budget disables the feature gracefully.
- Eval runs are versioned (`dataset_version`, prompt version, model) in `ai_evaluations`; regressions block AI feature releases.

---

## 18. AI-driven development system (phone-first)

MH manages the project entirely from an Android phone using AI agents. The repository and workflow are designed so different agents can continue across sessions without losing context or breaking architecture. The workflow must remain compatible with **ChatGPT Dot and Meta Muse** and must not require any other paid AI tool: all context lives in plain Markdown docs, all evidence lives in GitHub (commits, PRs, CI results), and tasks are written so any capable agent can pick them up cold.

### 18.1 Documentation structure (repository root `/docs` plus root `AGENTS.md`)

| File | Purpose | Update rule |
|---|---|---|
| `AGENTS.md` | Short agent entry point: stack, commands, rules, links | Keep short; update when workflow changes |
| `PRODUCT.md` | Vision, users, scope, non-goals, BD requirements | Update on product decisions |
| `ARCHITECTURE.md` | Modules, boundaries, flows, deployment, runbooks | Update with structural changes |
| `DATABASE.md` | ERD, table catalogue, invariants, migration policy | Update in same PR as schema changes |
| `DESIGN-SYSTEM.md` | Tokens, components, states, print styles | Update with UI changes |
| `SECURITY.md` | Tenancy isolation, auth, secrets, backups, incident steps | Update with security-relevant changes |
| `ROADMAP.md` | Phases, milestones, exit criteria | Update at phase gates |
| `CURRENT-STATE.md` | What is done, in progress, next task, exact versions, known issues | **Update every task** — single source of “now” |
| `TESTING.md` | Test strategy, commands, acceptance suites, evals | Update with test changes |
| `DECISIONS.md` | ADR-lite log: context, decision, alternatives, consequences | Append-only; supersede, never rewrite |
| `CHANGELOG.md` | Release-facing changes | Update per release/phase gate |

This v3 specification becomes the seed for `PRODUCT.md`, `ARCHITECTURE.md`, `DATABASE.md`, `DESIGN-SYSTEM.md`, `SECURITY.md`, `ROADMAP.md`, and `TESTING.md` at Phase 0.

### 18.2 Agent task protocol

Every implementation task follows the same loop:

1. Read `AGENTS.md` + `CURRENT-STATE.md` + relevant module docs.
2. Restate task scope, files/modules touched, and tests to add — in the PR description or task note.
3. Implement the smallest vertical slice; run Pint, Larastan, Pest (targeted, then full at gate).
4. Update docs touched by the change (`DATABASE.md` for schema, `DECISIONS.md` for choices, `CURRENT-STATE.md` always).
5. Write a short **learning note** (Section 20) in plain language.
6. Open PR with checklist; CI must be green; MH approves merge from phone.
7. After merge: update `CURRENT-STATE.md` next-task pointer.

Hard rules for agents:

- Never bypass tenant scoping, money rules, or state machines “temporarily.”
- Never edit issued financial history; use reversal records.
- Never commit secrets, real customer data, or production dumps.
- Migrations are additive/backward-compatible unless an ADR approves otherwise.
- If docs and code disagree, stop and reconcile in the same PR — docs are part of the deliverable.
- Small PRs: one vertical slice per PR; large refactors need an ADR first.

### 18.3 Repository layout

```text
dinevara/
  AGENTS.md
  docs/ (PRODUCT, ARCHITECTURE, DATABASE, DESIGN-SYSTEM, SECURITY,
         ROADMAP, CURRENT-STATE, TESTING, DECISIONS, CHANGELOG)
  app/Modules/...        # modular monolith
  resources/views/...    # Blade + Livewire
  tests/                 # Pest: Unit, Feature, Architecture, E2E, AiEvals
  .github/workflows/     # CI + deploy
  README.md              # portfolio front door
```

---

## 19. Milestones and implementation backlog

Task IDs are stable references for `CURRENT-STATE.md` and PRs. “Done” always includes: tests, docs update, learning note, demo-tenant check where user-visible.

### Phase 0 — Foundation, tenancy, authentication, CI

Exit criteria: demo tenant boots; staff login per role; tenant-isolation suite green; CI green on PHP gate; docs seeded.

- **P0-01 Repo + stack scaffold** — Laravel 13, Livewire 4, Tailwind 4, Filament 5 panels (admin/platform), PostgreSQL, Redis. Depends: none. Done: app boots locally/staging; README skeleton.
- **P0-02 PHP compatibility gate** — PHP 8.6 matrix evidence or 8.5 fallback ADR. Depends: P0-01. Done: `DECISIONS.md` ADR with command outputs summarized.
- **P0-03 Tenancy core** — tenant resolution, `BelongsToTenant`, TenantContext, settings service, single-tenant mode. Depends: P0-01. Done: isolation tests pass.
- **P0-04 Identity** — users, memberships, branch assignments, roles/policies, PIN switch. Depends: P0-03. Done: role click-through per matrix.
- **P0-05 CI pipeline** — GitHub Actions: Pint, Larastan, Pest, audit, build, migration smoke. Depends: P0-01. Done: PR gates enforced.
- **P0-06 Docs seed** — 11 docs created from v3; `CURRENT-STATE.md` live. Depends: P0-01. Done: agent protocol dry-run by a second agent.
- **P0-07 Foundation seeders (two demo tenants)** — seeds only Phase 0 data: platform admin, **two** fictional Dhaka demo tenants (overlapping branch slugs and settings keys for isolation tests), branches, users, memberships, settings. Foundation entities only: table numbers, products and menus are Phase 1 seeders and must never appear in Phase 0 seeds. Depends: P0-03/04. Done: resettable seed command; isolation suite uses both tenants.
- **P0-08 Backup/restore baseline** — automated backup + restore runbook + first drill. Depends: P0-01. Done: restore smoke test documented.
- **P0-09 Redis failure test** — CI scenario with Redis stopped, scoped to Phase 0 implemented functionality only: core DB writes succeed, the health endpoint reports Redis down without failing, and queue/cache fall back safely. KDS and QR polling-fallback behaviour is tested in Phase 2B when those features exist. Depends: P0-03/05. Done: failure test green in CI.
- **P0-10 Hosting decision** — compare small VPS vs Laravel platform by cost + PHP/Reverb/Horizon/PostgreSQL compatibility; record ADR. Depends: P0-02. Done: staging target chosen with monthly cost noted.

### Phase 1 — Menu, tables, POS, billing, receipts

Exit criteria: full dine-in order taken → fired → served → invoiced → paid (cash + recorded bKash/Nagad) → receipt; money tests green.

- **P1-01 Menu admin** — categories/products/modifiers/branch availability (Filament). Depends: P0.
- **P1-02 Tables & sessions** — tables CRUD, open/transfer/merge sessions, QR tokens generated. Depends: P1-01.
- **P1-03 Order placement** — `PlaceOrder` action, idempotency, snapshots, channels (POS first). Depends: P1-01/02.
- **P1-04 Kitchen tickets (basic)** — ticket creation, station assignment, simple KDS list. Depends: P1-03.
- **P1-05 Billing engine** — invoices/lines, VAT/service/discount, split basics, payment allocations. Depends: P1-03.
- **P1-06 Cash sessions** — open/close, movements, expected/counted/variance, Z-report v1. Depends: P1-05.
- **P1-07 POS screen** — custom Livewire POS, receipt/KOT print. Depends: P1-03/05.
- **P1-08 Phase 1 audit** — money/concurrency/isolation suites, role click-through, screenshots. Depends: P1-01..07.

### Phase 2A — Public website, CMS, bilingual menu

Exit criteria: public site live for demo tenant; owner edits content/menu without code; EN/BN menu fast on mobile.

- **P2A-01 Public site shell** — Blade/Livewire landing sections, SEO meta, sticky CTA. Depends: P1-01.
- **P2A-02 CMS editing** — site contents, offers, gallery, hours, preview/publish (Filament). Depends: P2A-01.
- **P2A-03 Live menu** — categories/search/filters/allergens, branch availability, 86 sync. Depends: P1-01/04.
- **P2A-04 Media pipeline** — tenant-scoped uploads, responsive images, alt text. Depends: P0-03.

### Phase 2B — QR ordering, KDS, realtime ★ portfolio release

Exit criteria: guest QR order → KDS realtime → served → bill request → POS payment; works with polling fallback; public demo link + README screenshots.

- **P2B-01 QR guest flow** — signed table links, cart, modifiers, idempotent submit, tracking, waiter/bill calls. Depends: P2A-03, P1-03.
- **P2B-02 Full KDS** — station boards, expo, timers/escalation, sound, 86 action. Depends: P1-04.
- **P2B-03 Reverb realtime** — tenant/branch channels, auth, polling fallback, connection badge. Depends: P2B-01/02.
- **P2B-04 Floor plan** — visual tables/zones/states, session actions from plan. Depends: P1-02.
- **P2B-05 Portfolio release** — staging demo, README, screenshots, demo script, restore drill. Depends: P2B-01..04.

### Phase 2C — Customer accounts, reservations, loyalty, reports ★ v1 complete

Exit criteria: customers register/order/reserve/earn-redeem; owner runs a full service day and reads Z-report + core reports.

- **P2C-01 Customer accounts** — phone-first auth, addresses, order history/re-order. Depends: P2B-01.
- **P2C-02 Online ordering** — pickup/delivery, zones/fees/minimums, tracking. Depends: P2C-01, P1-05.
- **P2C-03 Reservations** — public booking, staff board, waitlist, seat → session. Depends: P1-02.
- **P2C-04 Loyalty & reviews** — earn/redeem rules, post-order reviews + moderation. Depends: P2C-01, P1-05.
- **P2C-05 Reports suite** — dashboard, Z-report final, item/category, peak hours, payments, CSV export. Depends: P1-05/06.
- **P2C-06 v1 audit & release** — full acceptance suite, performance pass, docs/CHANGELOG. Depends: P2C-01..05.

### Phase 3 — Inventory and advanced operations

Exit criteria: food-cost % report real; stock reconciles; advanced billing depth live.

- **P3-01 Ingredients & recipes** — units, recipe editor, variant deductions. Depends: P1-01.
- **P3-02 Stock engine** — batches/FEFO, movements, deduction on serve, counts/variance, alerts. Depends: P3-01, P1-03.
- **P3-03 Suppliers & purchases** — PO/receipt/stock-in, price history. Depends: P3-02.
- **P3-04 Advanced billing** — refunds/void depth, multi-payment polish, unpaid tracking. Depends: P1-05/06.
- **P3-05 Staff operations** — shifts/attendance, per-staff sales, exports. Depends: P0-04.
- **P3-06 Delivery depth** — zones, scheduled orders, delivery status. Depends: P2C-02.

### Phase 4 — AI engineering features

Exit criteria: each AI feature passes its eval thresholds with fallbacks; costs visible per tenant.

- **P4-01 AI gateway + runs/evals scaffolding** — provider config, logging, golden datasets. Depends: P2C-05.
- **P4-02 Sales insights** — deterministic facts + narration EN/BN. Depends: P4-01.
- **P4-03 Menu engineering + stock-out prediction** — matrix + forecasts vs baseline. Depends: P3-02, P4-01.
- **P4-04 Menu Q&A RAG** — embeddings, grounded answers, allergen safety evals. Depends: P2A-03, P4-01.
- **P4-05 Stretch** — prep forecast, AI menu import. Depends: P4-01.

### Phase 5 — Commercial SaaS hardening

Exit criteria: a new restaurant can self-onboard, pay, and run; platform operates safely.

- **P5-01 Onboarding wizard** — register tenant, seed menu template, QR sheet, go-live checklist.
- **P5-02 Subscriptions** — plans, trial/active/past-due/suspended, bKash/SSLCommerz billing, plan gating.
- **P5-03 Custom domains + SSL** — domain verification, certificate automation.
- **P5-04 Platform ops** — tenant console, impersonation audit, backups/exports, status page basics.
- **P5-05 Stretch hardware/offline** — ESC/POS thermal printing, POS action-queue sync.

---

## 20. Learning component (2027 interview readiness)

MH must be able to explain what the AI built. Every merged PR includes a short learning note in `docs/learning/` (or PR-linked note) with:

1. **What changed** in plain language (EN, with BN gloss for hard terms where helpful).
2. **Why** this design was chosen and what alternative was rejected.
3. **Key concepts** (e.g., idempotency, optimistic locking, tenant scoping, state machines, minor-unit money) with a restaurant example.
4. **How to explain it in an interview** — 3–5 sentence spoken answer.
5. **One thing to verify manually** on the demo tenant.

Phase gates add a 30-minute self-review: MH walks the demo as owner/cashier/kitchen/customer and explains the phase's hardest concept aloud. Interview drill topics accumulate: multi-tenancy isolation, money rounding, concurrency, realtime fallbacks, RAG grounding/evals, CI quality gates, backup/restore.

---

## 21. Risks, unresolved decisions, and recommendations

### 21.1 Risks

| Risk | Impact | Mitigation in v3 |
|---|---|---|
| Scope creep | v1 never ships | Phase gates; 2B portfolio release; non-goals list |
| PHP 8.6 dependency lag | Blocked scaffold or unstable runtime | Compatibility gate; 8.5 fallback ADR; CI matrix |
| Filament look fights design direction | Generic admin feel | Custom theme/tokens; Filament only where appropriate |
| Reverb on cheap hosting | KDS realtime failures | Polling fallback; single-node first; health checks |
| Money bugs | Financial distrust | Minor units, allocation rules, reconciliation tests |
| Tenant data leak | Existential trust failure | Defense-in-depth isolation + release-blocking tests |
| AI hallucination (allergens/prices) | Customer harm/trust loss | Grounded RAG, citations, conservative fallbacks, evals |
| Doc drift across agents | Architectural inconsistency | CURRENT-STATE discipline; docs-in-same-PR rule |
| Phone-only management | Slow reviews/deploys | Small PRs, GitHub Actions deploys, phone-readable runbooks |
| Payment merchant onboarding | Online payment delay | Record-only payments first; sandbox; per-tenant credentials |

### 21.2 Decisions resolved by MH (2026-12-16)

1. Demo restaurant: professional fictional Dhaka-based restaurant with a realistic bilingual menu (two demo tenants for isolation testing).
2. Public-site default language: Bengali default with English toggle, owner-configurable.
3. Business-day cut-off: 04:00 Asia/Dhaka, branch-configurable.
4. QR session opening: staff-opened sessions by default; auto-open optional per tenant.
5. Loyalty defaults: 1 point per ৳100 spent; 100 points = ৳50; owner-configurable.
6. Hosting: decided during Phase 0 (P0-10) by cost and compatibility.
7. AI provider: decided during Phase 4 by evaluation and cost.
8. Thermal printing: deferred to Phase 5.

### 21.3 My recommendations (priority order)

1. Approve v3 with the PHP compatibility gate and Filament-scope constraint — they prevent the two most likely early stalls.
2. Treat Phase 2B as the public portfolio deadline; protect it by deferring Phase 3 depth without guilt.
3. Keep the demo tenant fictional and polished; it is the interview asset.
4. Run the restore drill before calling anything “production-ready.”
5. Let AI features earn their place through evals; deterministic reports first, narration second.

---

## 22. Approval checklist for v3.1 (approved 2026-12-16)

MH approved the architecture and product direction after the second ChatGPT review, with the Section 2.1 corrections applied, and confirmed final approval after a third ChatGPT review of Dinevara v3.1 on 2026-12-16. All items below are completed. Phase 0 is approved; Phase 1 requires a separate Phase 0 audit approval. Confirmed:

- [x] Stack final: TALL modular monolith; Nuxt removed.
- [x] PHP rule: latest stable compatible patch with Phase 0 gate (8.6 target, 8.5 fallback).
- [x] Filament scope: admin/CMS/platform; custom Livewire for POS/KDS/QR/public.
- [x] State machines: order/payment/fulfilment separated; table sessions, kitchen tickets, invoices, allocations adopted.
- [x] Money: integer minor units + allocation/rounding rules.
- [x] Tenancy: shared-schema isolation layers + single-tenant mode.
- [x] Milestones: 2B portfolio release; v1 through 2C.
- [x] Docs/agent protocol + learning component accepted.
- [x] Unresolved decisions in 21.2 answered or explicitly deferred.
- [x] Implementation approval: Phase 0 may start only after this checklist is approved.

---

## Appendix A. Sources checked for Dinevara v3.1 (2026-12-16)

- Laravel 13.x Release Notes (official): PHP 8.3–8.6 support table; Laravel AI SDK; vector/pgvector support. https://laravel.com/php/docs/releases
- PHP Supported Versions (official): PHP 8.6 branch dates; 8.5/8.4 support windows. https://www.php.net/supported-versions.php
- PHP 8.6 release announcement and 8.6.1 RC notices (official): 8.6.0 on 19 Nov 2026; 8.6.1 in RC testing mid-Dec 2026.
- Filament v5 upgrade guide (official): PHP 8.2+, Laravel 11.28+, Livewire 4.0+, Tailwind 4.1+. https://filamentphp.com/docs/5.x/upgrade-guide
- Livewire 4 installation docs (official): Laravel 10+, PHP 8.1+. https://livewire.laravel.com/docs/4.x/installation
- Laravel AI SDK docs (official): unified API for agents, embeddings, vector stores; `laravel/ai` install. https://laravel.com/php/docs/12.x/ai-sdk (13.x equivalent)
- Larastan package metadata: v3.16.0 (4 Dec 2026), PHP ^8.2, Laravel 11/12/13.
- Plan v2 research sources retained: QRPos product site; restaurant website teardowns; GitHub repos `Raktim94/orderrestro`, `satisfecho/pos`, `siddik-web/restaurant-manager`.

## Appendix B. Glossary

- **Business date:** the operational day a transaction belongs to, computed with branch timezone + cut-off.
- **Table session:** one dining visit at a table; contains orders and invoices.
- **Kitchen ticket:** station-specific work unit created by firing order items.
- **Invoice:** financial document of amounts owed; settled by payment allocations.
- **Payment allocation:** assignment of part/all of a payment to an invoice.
- **86:** mark an item sold out/unavailable everywhere immediately.
- **Z-report:** end-of-business-day sales/cash summary.
- **Minor units:** smallest currency unit (BDT paisa); money stored as integers.
- **Idempotency key:** client-generated unique key making retries safe.

*End of v3 specification. Next step: MH + ChatGPT review against Section 22; implementation starts only after approval.*
