# Backup & restore drill

Dinevara treats restore as a rehearsed operation, not a hope. The
drill runs in CI on every push (job "Backup / restore drill") and
should be rehearsed manually before any production release and
monthly after.

## What CI proves

1. Seed a database with the demo dataset.
2. Back it up with `scripts/backup.sh`.
3. Restore into a fresh database.
4. Assert row counts (tenants, branches, users, memberships,
   settings, PINs) and relationship joins match the seeded state,
   including the demo owner identity.

Media files live on the `public` disk under `media/{tenant_id}/`;
the drill covers the database, and media restore is a file copy of
that tree (documented below).

## Manual restore (single server)

```bash
# 1. Stop writers
php artisan down
# (stop Horizon workers and Reverb)

# 2. Restore the database
pg_restore --clean --if-exists -d dinevara backup.dump

# 3. Restore media
rsync -a backup-media/ storage/app/public/media/

# 4. Rebuild caches and relink storage
php artisan optimize:clear
php artisan storage:link

# 5. Verify before reopening
php artisan migrate:status
curl -s http://127.0.0.1:8000/health
php artisan up
```

## Single-tenant export

For support or migration, export one tenant as: a filtered database
dump (`pg_dump --data-only` with tenant-scoped tables), its
`media/{tenant_id}/` tree, and its `tenant_settings` rows. Import
reverses the same steps into a fresh tenant id mapping.

## Schedule

- Automated: CI drill on every push; nightly `pg_dump` + media
  snapshot in production with an encrypted off-site copy.
- Manual rehearsal: before Phase 2B public release, then monthly;
  record date, dump used and verification result in
  `docs/CHANGELOG.md`.
