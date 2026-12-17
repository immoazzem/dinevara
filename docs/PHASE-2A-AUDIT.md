# Phase 2A Audit — Public website, CMS, bilingual menu

Status: submitted for MH final review (2026-12-17). Phase 1 was
officially accepted by MH on 2026-12-17; Phase 2A was approved with
one preceding billing correction (even-split shares within one
paisa), completed first. Phase 2B has not begun.

## Scope delivered (v3.1 P2A-01…P2A-04)

### P2A-01 Public site shell
- Photography-led restaurant website at `/r/{tenant}` (tenant slug):
  full-bleed hero, today strip, house favourites, live menu preview,
  offers, about/story, gallery, visit-us with hours and map link.
- Bengali-first rendering with an EN toggle persisted in session;
  `lang` attribute, SEO title/description/OpenGraph and Restaurant
  JSON-LD per locale.
- Accessibility: skip link, landmarks, labelled navigation and
  forms, visible focus rings, alt text from the media library,
  reduced-motion support, AA-conscious palette; sticky mobile CTA
  (menu + call).
- Responsive at 360/390/412/768/1440 — asserted in visual CI.

### P2A-02 CMS editing (Filament, "Website" group)
- Section editors (hero, today, highlights, about, offers, gallery,
  visit) per locale with structured fields — owners never edit JSON.
- Draft → preview (signed-in tenant members only, banner-marked) →
  publish flow; every publish snapshots an immutable revision;
  rollback republishes an older revision as a new revision; unpublish
  hides a section without losing history.
- Hours are edited as part of the visit section.

### P2A-03 Live menu
- `/r/{tenant}/menu` shares POS data: branch price overrides win,
  86/paused items stay visible but marked unavailable, exactly as
  the kitchen sees them.
- Search (EN/BN), category, dietary tag, allergen-avoidance and
  max-spice filters (server-side, accessible GET form).
- Item pages show branch price, description, spice, dietary tags,
  allergens, prep time and modifier groups with price deltas.
- Multi-branch tenants get a branch switcher.

### P2A-04 Media pipeline
- Tenant-isolated uploads (`media/{tenant_id}/…` on the public disk),
  JPEG/PNG/WebP validation, 8 MB cap, bilingual alt text.
- Responsive variants (400/900/1600w, downscale-only, GD) with
  `srcset` rendering; originals preserved.
- Media library in Filament with upload, alt editing and safe delete
  (removes variants too).

### Billing correction (pre-Phase-2A, MH-ordered)
- `splitEvenly()` now allocates lines against per-part subtotal
  targets and balances final payable shares to a spread of at most
  one paisa (280+350 ÷ 3 = 210.00/210.00/210.00), preserving
  component totals, per-invoice reconciliation and snapshots.
  Regression tests cover the reported example plus exclusive and
  inclusive VAT with discount and service charge.

## Evidence

- Pull requests: billing correction #16 (`4301715`); CMS backend #17 (`6ba55ea`); public website #18 (`035d776`); CMS admin #19 (`a60c867`); screenshot evidence #20 (`5b1bd20`)
- Latest successful CI run (main): run #139 https://github.com/immoazzem/dinevara/actions/runs/49997810857 (all jobs green)
- Test totals at this submission: 132 tests / 570 assertions (PHP 8.5 job).
  New coverage: CMS draft/publish/rollback/locale-fallback/tenant
  isolation, media variants + rejection, public home/menu/item
  rendering, live branch price + 86 marking, menu filters, language
  persistence, cross-tenant 404s, Filament Website admin, owner-only
  draft preview.
- Screenshots (CI Playwright, visually inspected): public home
  desktop/mobile, visit section, public menu desktop/mobile,
  English menu, item page, CMS site contents, CMS media library —
  https://github.com/immoazzem/dinevara/tree/screenshots/phase-1/docs/screenshots
  (branch name retained from Phase 1; Phase 2A captures are added
  alongside).

## Demo content

`CmsDemoSeeder` (run by `ScreenshotSeeder`) publishes BN+EN content
for Dhaka Darbar with four photo assets (hero kacchi, kebab,
interior, dessert) under `database/seeders/assets/`, so the site is
demonstrable immediately after `migrate:fresh --seed`.

## Known limitations (documented, not hidden)

- Reservations block is informational (visit/hours/call) — booking
  flows are Phase 2C per spec.
- Reviews section is not implemented (Phase 2C customer accounts).
- QR ordering remains Phase 2B; the public menu is read-only.
- Media variants require the GD extension; without it originals are
  served (CI installs GD).
- Demo phone number is a placeholder (`+8801XXXXXXXXX`).

## Exit criteria check (v3.1)

- Public site live for demo tenant: yes (seeded, screenshot-verified).
- Owner edits content/menu without code: yes (Filament Website admin
  + existing menu admin; publish/revision flow tested).
- EN/BN menu fast on mobile: yes (server-rendered, responsive
  images, overflow-asserted at 360–768px).

Phase 2B (QR ordering, realtime KDS) starts only after MH approves
this audit. No hosting purchase or production deployment has been
made.
