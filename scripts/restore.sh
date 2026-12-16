#!/usr/bin/env bash
# Restore a Dinevara backup into a target database.
# Usage: DATABASE_URL=postgres://user:pass@host:5432/db ./scripts/restore.sh backups/dinevara-YYYYMMDD-HHMMSS.dump
set -euo pipefail

: "${DATABASE_URL:?DATABASE_URL is required}"
FILE="${1:?backup file path is required}"

pg_restore --clean --if-exists --no-owner --dbname="$DATABASE_URL" "$FILE"
echo "Restore complete from: $FILE"
