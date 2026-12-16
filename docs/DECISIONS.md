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
