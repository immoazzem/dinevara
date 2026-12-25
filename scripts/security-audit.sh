#!/usr/bin/env bash
# Security audit gate with the single documented, time-limited
# OpenSpout exception (MH option 1, 2026-12-25; docs/SECURITY.md).
# Fails closed if: the exception has expired, the ignore list is
# anything other than exactly PKSA-fzw3-cjhk-3239, the locked
# openspout version is not 4.33.0, or composer audit reports any
# other advisory.
set -euo pipefail
cd "$(dirname "$0")/.."

EXPIRY="2027-01-08"
TODAY="$(date +%F)"
if [[ "$TODAY" > "$EXPIRY" ]]; then
  echo "OpenSpout audit exception EXPIRED on $EXPIRY (today $TODAY). Remove the ignore and update, or renew with explicit owner approval." >&2
  exit 1
fi

php -r '
$composer = json_decode(file_get_contents("composer.json"), true);
$ignore = $composer["config"]["audit"]["ignore"] ?? null;
if ($ignore !== ["PKSA-fzw3-cjhk-3239"]) {
    fwrite(STDERR, "config.audit.ignore must be exactly [PKSA-fzw3-cjhk-3239].\n");
    exit(1);
}
$lock = json_decode(file_get_contents("composer.lock"), true);
$version = null;
foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $package) {
    if ($package["name"] === "openspout/openspout") {
        $version = ltrim($package["version"], "v");
    }
}
if ($version !== "4.33.0") {
    fwrite(STDERR, "Locked openspout/openspout is ".var_export($version, true).", exception covers 4.33.0 only. Re-review docs/SECURITY.md.\n");
    exit(1);
}
echo "OpenSpout exception in scope: PKSA-fzw3-cjhk-3239, openspout 4.33.0, expires 2027-01-08.\n";
'

composer audit --locked
