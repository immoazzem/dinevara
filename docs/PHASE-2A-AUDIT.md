# Phase 2A Audit — Public website, CMS, bilingual menu

Status: revised after MH's conditional acceptance — corrective
pass complete, resubmitted for MH approval (2026-12-17). Phase 1
was officially accepted by MH on 2026-12-17; Phase 2A was approved
with one preceding billing correction (even-split shares within
one paisa), completed first. Phase 2B has not begun.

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

## Corrective pass (MH conditional acceptance, 2026-12-17)

1. **Branch persistence** — the chosen branch is remembered per
   restaurant and carried through menu item links, language
   toggles, search/filter forms and navigation. Verified end to
   end: Banani kacchi stays ৳480.00 and Firni stays unavailable
   through item navigation and the EN toggle (screenshots
   `public-menu-banani`, `public-item-banani`; regression tests).
2. **CMS authorization** — new `cms.edit` role-matrix ability
   (active owner/manager). `SiteContentPolicy`/`MediaPolicy`,
   publish/unpublish/rollback action authorization, and draft
   preview all enforce it. Tests cover cashier (403), suspended
   owner (403, no preview), cross-tenant owner (denied) and
   manager (allowed).
3. **Media upload workflow** — Filament `FileUpload` now uses
   `storeFiles(false)` so `MediaService` receives a real
   `UploadedFile`; stored extensions derive from the validated
   mime type, never the client file name. Verified through the
   Filament interface in tests and browser evidence
   (`cms-media-uploaded`): upload → responsive variants → edit →
   delete removes files.
4. **Allergen honesty** — `products.allergens_verified` separates
   "checked, no listed allergens" from "not checked". Unconfirmed
   items display "অ্যালার্জেন নিশ্চিত নয় — কর্মীদের জিজ্ঞাসা করুন"
   and are excluded by allergen-avoidance filters. Demo data:
   Borhani is deliberately unverified.
5. **Demo seeding and localization** — `DatabaseSeeder` now
   seeds the complete demo (foundation, menu, floor, published
   website); documented in README. The public site respects the
   tenant's `default_locale`, falling back to Bengali.
6. **Verification** — 8 regression tests
   (`Phase2aCorrectiveTest`) plus browser evidence: branch
   switching, CMS edit (`cms-edit-content`), draft preview with
   banner (`cms-preview`), publish (`public-home-published`),
   rollback, and media upload — all captured and visually
   inspected. Mobile performance is measured in CI with budgets
   (load ≤ 5s, transfer ≤ 2MB): mobile home load 216ms /
   201,105 bytes / 7 requests; mobile menu load 133ms /
   48,207 bytes / 3 requests (CI run #157).

## Evidence

- Pull requests: billing correction #16 (`4301715`); CMS backend #17 (`6ba55ea`); public website #18 (`035d776`); CMS admin #19 (`a60c867`); screenshot evidence #20 (`5b1bd20`); audit #21 (`f5b5ed6`); corrective #22 (`679b76e`); corrective evidence #23 (`7ebd942`)
- Latest successful CI run (main): run #158 https://github.com/immoazzem/dinevara/actions/runs/50064452489 (all jobs green)
- Test totals at this submission: 140 tests / 635 assertions (PHP 8.5 job).
  New coverage: CMS draft/publish/rollback/locale-fallback/tenant
  isolation, media variants + rejection, public home/menu/item
  rendering, live branch price + 86 marking, menu filters, language
  persistence, cross-tenant 404s, Filament Website admin, owner-only
  draft preview.
- Screenshots (CI Playwright, visually inspected): public home
  desktop/mobile, visit section, public menu desktop/mobile,
  Banani menu/item, English menu, item page, CMS site contents,
  CMS edit, draft preview, published home, CMS media library,
  uploaded media —
  https://github.com/immoazzem/dinevara/tree/screenshots/phase-1/docs/screenshots
  (branch name retained from Phase 1; Phase 2A captures are added
  alongside).

## Demo content

`DatabaseSeeder` seeds the complete demo (foundation, menu,
floor, and `CmsDemoSeeder` website content) so
`php artisan migrate:fresh --seed` produces a working restaurant
with the public site live at `/r/dhaka-darbar`.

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
