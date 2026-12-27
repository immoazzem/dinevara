#!/usr/bin/env bash
# Security audit gate: unfiltered composer audit of the locked
# dependency set. No advisory exceptions or ignores — any
# advisory fails the job (docs/SECURITY.md).
set -euo pipefail
cd "$(dirname "$0")/.."

composer audit --locked
