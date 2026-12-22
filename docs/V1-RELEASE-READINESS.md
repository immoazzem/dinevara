# Dinevara v1 Release-Readiness Checklist

Status: **v1 technical implementation accepted 2026-12-20**
(PR #38, commit `79e498d8`; all four corrective rounds
accepted). This checklist separates what is already proven
from what a public release still needs. Nothing here is
started without MH's explicit approval: no hosting purchase,
billing change, public deployment or paid service is
authorized by technical acceptance.

## A. Code and verification gates

- [x] Phase 0–2C implemented; consolidated audit
  `docs/PHASE-2C-AUDIT.md` §7 (incl. §7.15) accepted
- [x] Local verification green: PostgreSQL 260/1187,
  SQLite 252/1164 (8 skipped), Redis healthy, Reverb 11/11,
  Playwright Visual CI passed (56 screenshots), Pint +
  Larastan clean (`docs/evidence/phase-2c/`)
- [ ] GitHub Actions CI green on the open stack — blocked by
  the Actions minutes limit until 2027-01-01 (or MH raising
  the budget / providing a self-hosted runner)
- [ ] Merge in dependency order on green CI only:
  #31 → #30 → #32 → #33 → #34 → #35 → #36 → #37 → #38
- [ ] Tag the merged v1 release (e.g. `v1.0.0`) after the
  final merge; keep PRs, audits and evidence preserved

## B. Infrastructure decisions (MH approval required)

- [ ] Hosting target chosen (VPS vs managed platform) and
  budget approved — no purchase made yet
- [ ] Domain + TLS (custom domain, certificate automation)
- [ ] Production PostgreSQL 17 + Redis + Reverb process
  management (queue workers, scheduler, Horizon)
- [ ] Backups: scheduled dumps + restore drill re-run on the
  production-shaped environment (`docs/RESTORE-DRILL.md`)
- [ ] Object storage for media (tenant-scoped paths)

## C. Production configuration

- [ ] `.env` production values: `APP_ENV=production`,
  `APP_DEBUG=false`, fresh `APP_KEY`, real mailer
- [ ] SMS provider chosen and configured for customer OTP
  (production currently fails closed by design)
- [ ] Payment gateways decided: recorded methods only, or
  bKash/Nagad/card integration (Phase 3 scope)
- [ ] Queue + Reverb + scheduler supervision and log rotation
- [ ] Error tracking / uptime monitoring chosen (free tier
  acceptable)

## D. Data and onboarding readiness

- [ ] Demo tenants separated from production data; seeders
  reviewed so no demo credentials ship
- [ ] Tenant onboarding path exercised end-to-end (create
  tenant → menu → QR sheet → first order → Z-report)
- [ ] Physical thermal-printer check (80mm receipts/KOT
  verified as HTML only so far)
- [ ] Bangladesh defaults confirmed in production config:
  BDT, Asia/Dhaka, 04:00 business-date cutoff, EN/BN

## E. Security and compliance

- [ ] `composer audit` clean on the release commit; PHP on
  latest security patch
- [ ] Secrets only in environment/secret store; no keys in
  the repository (GitGuardian historical flag dismissed by
  MH as false positive — still open)
- [ ] Rate limits and auth hardening re-verified on the
  production build (OTP, checkout, reservations)
- [ ] Privacy/terms pages for customer accounts (phone OTP,
  order history) before public sign-up opens

## F. Release process

- [ ] Public release approval given by MH (separate from
  technical acceptance)
- [ ] Release notes from `docs/CHANGELOG.md` published
- [ ] Portfolio demo updated to the merged v1 (README,
  screenshots, demo script — P2B-05)
- [ ] Rollback plan: previous tag + database backup restore
  rehearsed once

## G. Post-release (Phase 3+ candidates, not started)

- Phase 3 inventory and advanced operations — see
  `docs/PHASE-3-PLAN.md` (proposal only)
- Real payment gateways, production SMS scale-up, AI
  features (Phase 4), commercial SaaS hardening (Phase 5)
