# Decisions (ADR-lite, append-only)

## ADR-0001 — Product name: Dinevara (2026-12-16)

Context: the rebuild needed a unique, meaningful product/repo name.
Decision: **Dinevara** — "Dine" + coined ending "vara"; brand meaning
"খাবারের মিলনস্থল", the place where guests and food come together.
Alternatives checked and rejected as taken: DineCore, DineRoot, DineFlow,
DinePilot, ServeNest, Dineora. No restaurant software or GitHub repo named
Dinevara was found.

## ADR-0002 — TALL modular monolith (2026-12-16)

Context: v2 proposed Laravel API + Nuxt; MH's background is Laravel
Daily/TALL. Decision: Laravel 13 + Livewire 4 + Alpine 3 + Tailwind 4 +
Filament 5 (admin/CMS only), PostgreSQL/pgvector, Redis, Reverb; Nuxt removed.
One codebase, faster shipping, portfolio-legible.

## ADR-0003 — PHP latest-patch gate (2026-12-16)

Context: November 2026 PHP security incident; MH requires no known-bug
versions. Decision: CI matrix on PHP 8.6 + 8.5 latest patches,
`composer audit` on every run, no EOL branches. Local scaffolding used a
static PHP 8.5.8 build (tooling only, never deployed).

## ADR-0004 — Single-database tenancy with global scopes (2026-12-16)

Context: serve one restaurant or many SaaS tenants. Decision: shared schema,
`tenant_id` everywhere, model-level global scope + explicit opt-out,
membership-based staff identity. Rejected: database-per-tenant (ops cost),
subdomain-only resolution (kept as a future option).

## ADR-0005 — Domain events via outbox (2026-12-16)

Context: listeners must never observe rolled-back work. Decision: events are
written to `domain_event_outbox` inside the transaction and relayed after
commit (`outbox:relay`). Critical flows build on this from Phase 1.

## ADR-0006 — Hosting (2026-12-16, P0-10)

Context: Dinevara needs PostgreSQL+pgvector, Redis, Horizon workers and a
long-running Reverb process. Prices checked 2026-12-16 (verify before buying):

- **Laravel Cloud**: Starter $5/mo + usage ($5 credit, first month free;
  Flex compute caps $6/mo @512MiB, $12 @1GiB, $24 @2GiB; 1 managed queue,
  scale-to-zero). Growth $20/mo + usage adds Pro compute, worker clusters,
  10 managed queues. Managed Postgres/cache/queues; zero server work.
- **Hetzner Cloud**: entry CX23 ≈ €5.49/mo ex-VAT (CX22 retired after 2026
  price rises; ~€6.59 with German VAT), 2 vCPU/4GB/40GB, backups +20%.
  Cheapest raw box; we run Docker (app, Reverb, Horizon, PG, Redis) ourselves.
- **DigitalOcean**: Basic $6/mo (1GB) — more money for less RAM than Hetzner.

Decision: **portfolio demo (Phase 2B) on Laravel Cloud Starter** (cheap,
scale-to-zero, managed). **First paying restaurant on Hetzner CX23-class VPS**
with Docker Compose + nightly `pg_dump` backups (P0-08 scripts), because
Reverb/Horizon want persistent processes and the box is ~€7/mo all-in.
Revisit at Phase 5 (SaaS): Laravel Cloud Growth or multi-node Hetzner.
No hosting is purchased in Phase 0.

## ADR-0007 — Pest 5 upgrade for PHP 8.6 (2026-12-16, corrective pass)

Context: the first CI run failed on PHP 8.6 because paratest 7.20 (via
Pest 4.7.8) declares PHP ~8.3–8.5 only. The PHP gate (ADR-0003) requires
real 8.6 evidence, not a fallback claim.

Decision: upgrade dev tooling to **Pest 5.4.0, pest-plugin-laravel 5.0.1,
PHPUnit 13.4.7, paratest 7.29.0** (declares ~8.6 support). CI now installs
and tests green on PHP 8.5 and 8.6 latest patches.

## ADR-0008 — PHP runtime decision (2026-12-16, corrective pass)

Decision: the **production runtime is PHP 8.5 latest patch** until the
Phase 2B demo, with PHP 8.6 kept green in the CI matrix on every push.
Rationale: 8.5 is the conservative runtime for the first deployment while
8.6 compatibility is continuously proven; moving the runtime to 8.6 is a
one-line change once local tooling and hosting images settle. Exact patch
versions are printed by the CI "Record exact PHP runtime version" step on
every run and quoted in phase audits.

## ADR-0009 — Redis outage behaviour (2026-12-16, corrective pass)

Context: the first Redis-failure CI job reconfigured cache/session to
array and queues to sync. That proved operation under alternative
configuration, not automatic resilience during an unexpected outage.

Decision: the intended runtime configuration absorbs outages without
operator action —
- **Cache**: Laravel `failover` store (redis -> database -> array). A
  Redis outage degrades cache to the database automatically.
- **Sessions**: database driver, so logins survive a Redis outage.
- **Queue**: Redis/Horizon. During an outage jobs pause and Horizon
  retries with backoff after recovery; no job is silently dropped, but
  queued work does not execute while Redis is down. This is the
  documented operational limitation.
- **Realtime**: Reverb is a separate process; KDS/QR polling fallback is
  Phase 2B scope and will be tested then.

Evidence: `RedisFailureTest` runs the runtime configuration against a
dead Redis port (no driver switching) in both CI jobs.

## ADR-0010 — Modular structure reconciliation (2026-12-16, corrective pass)

Context: Phase 0 initially placed models under `app/Models` and tenancy
helpers under `app/Tenancy`; the approved architecture (spec section 5.1)
requires module namespaces.

Decision: code now lives in `app/Modules/{Platform,Identity,Tenancy,
Floor}` plus the shared kernel `app/Support` (outbox, health check).
Module ownership: Platform = tenants + platform panel; Identity = users,
memberships, roles, PIN switch, auth UI; Tenancy = tenant resolution,
scoping, settings, tenant switcher; Floor = branches. Future modules
(Menu, Ordering, Kitchen, Billing, Inventory, Customers, Cms, Reports,
Ai, Notifications) are created in their phases, not as empty folders.
Cross-module access goes through models' relationships, actions, gates
and policies; `withoutTenantScope()` remains explicit and greppable.


## ADR-0011 — Queue survival evidence (Phase 1 verification correction)

**Context.** Phase 0 documented that queued jobs pause during a Redis
outage (ADR-0009). MH's Phase 1 approval required evidence that queued
work survives an outage and processes after recovery, without claiming
guaranteed delivery.

**Evidence.** `tests/Feature/RedisQueueSurvivalTest.php` (runs in the CI
main job against real Redis) proves: (1) a job queued before the outage
remains in Redis and unprocessed during the outage; (2) dispatching
during the outage throws loudly instead of silently dropping work;
(3) after recovery the pre-outage job processes exactly once;
(4) outbox events recorded during the outage dispatch after recovery.

**Limits.** This proves survival across a connectivity outage where
Redis retains its data. It does not prove delivery if Redis loses its
dataset: production Redis must run with AOF persistence enabled, and
the DB-backed outbox remains the no-loss path for domain events.
Guaranteed delivery is not claimed.

**Boot checks.** The CI Horizon/Reverb step now fails the job when
Reverb is not listening or `horizon:status` does not report running;
the previous ignored-status behaviour was removed.

## ADR-0012 — Phase 3 design freeze and operating policy (2026-12-21)

Context: the Phase 3 plan (`docs/PHASE-3-PLAN.md`) went through
independent review rounds on 2026-12-20 (commits `e50bb3d`,
`b467125`, `be93273`): direction, architecture, task IDs P3-01…P3-06
and sequencing accepted; corrections applied for overflow-safe
valuation with cumulative proportional rounding, atomic
serve+deduction, physical vs management reconciliation,
settled-invoice refund semantics with dual refund limits,
multi-station tickets, per-batch transfer allocations, expiry
semantics, supplier-credit valuation and attendance separation.

Decision: **MH approves and freezes the Phase 3 engineering design
at commit `be93273`**, with a documentation cleanup (count
adjustments separate from recorded consumption cost, applied
exactly once; physical supplier returns in the reconciliation
identity with expiry write-offs counted once as spoilage;
permission wording reconciled). No further scope expansion or
planning rounds unless a material contradiction is discovered.

Approved configurable operating defaults:

- Permissive inventory, strict mode opt-in per branch.
- BDT 500 operational waste threshold; BDT 5,000 manager
  write-off ceiling.
- Independent count review above BDT 1,000 or 2% absolute
  variance, whichever triggers first.
- Weighted-average historical reference costs (period snapshots).
- BDT 2,000 cumulative manager refund approval ceiling for
  related refunds; owner above it.
- Eight scheduled orders per 30-minute branch slot; 30-minute
  preparation lead time; free cancellation before kitchen
  release; no cancellation fee.
- Zero percent purchase over-receipt tolerance.
- Net food sales excluding VAT, service and delivery.
- Recipe cloning included in P3-01; bulk import deferred.

Permission decisions:

- Accountant: inventory, purchasing and food-cost reports
  read-only.
- Kitchen and cashier: stock counting allowed without
  adjustment approval; waste recording allowed within approved
  thresholds.
- Cashier: stock availability visibility allowed without
  purchase costs; purchasing receipts disabled by default,
  configurable by owner; no refund approval and no inventory
  adjustment approval.

This approves the **design only**. Phase 3 implementation remains
unauthorized until the v1 PR stack (#31 → #30 → #32 → … → #38)
merges on green CI and MH explicitly authorizes implementation.
v1 functionality stays frozen; no billing changes, spending,
deployment, hosting purchases or Phase 4 work.
