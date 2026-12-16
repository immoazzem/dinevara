#!/usr/bin/env bash
# Dinevara database backup (Phase 0 baseline).
# Usage: DATABASE_URL=postgres://user:pass@host:5432/db ./scripts/backup.sh [output-dir]
set -euo pipefail

: "${DATABASE_URL:?DATABASE_URL is required}"
OUT_DIR="${1:-backups}"
mkdir -p "$OUT_DIR"

STAMP="$(date +%Y%m%d-%H%M%S)"
FILE="$OUT_DIR/dinevara-$STAMP.dump"

pg_dump --format=custom --no-owner --file="$FILE" "$DATABASE_URL"
echo "Backup written: $FILE"
pg_restore --list "$FILE" > /dev/null
echo "Backup verified readable by pg_restore."
