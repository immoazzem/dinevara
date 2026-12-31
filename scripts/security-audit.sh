#!/usr/bin/env bash
# Security audit gate: composer audit of the locked dependency
# set, with exactly one time-limited exception approved by MH
# on 2026-12-31 (docs/SECURITY.md):
#
#   PKSA-ksz1-8djv-qfc9 / GHSA-2fvc-2hc6-3v92 (medium, no CVE)
#   openspout/openspout XLSX reader quadratic time on number
#   formats with unclosed brackets. Locked 4.33.2 is the latest
#   4.x release and no fixed stable release exists yet on
#   either line; Dinevara has no OpenSpout/ODS/XLSX reader
#   usage and Filament uses OpenSpout only as an XLSX writer,
#   so the vulnerable reader path is not reachable as
#   inspected. Adding any untrusted ODS/XLSX import voids
#   this exception until re-reviewed.
#
# The exception expires after 2027-01-14 (14 days). This job
# fails closed if the expiry date has passed, if
# config.audit.ignore is anything other than exactly that one
# advisory, if the locked openspout version differs from
# 4.33.2, or if composer audit reports any other advisory
# (ignored or not). Before expiry: update as soon as a fixed
# 4.33.x backport or a Filament release allowing a fixed 5.x
# lands and remove the ignore, or renew only with fresh
# explicit MH approval.
set -euo pipefail
cd "$(dirname "$0")/.."

ADVISORY="PKSA-ksz1-8djv-qfc9"
PACKAGE="openspout/openspout"
LOCKED_VERSION="v4.33.2"
EXPIRY="2027-01-14"

fail() {
    echo "Security audit gate FAILED: $1" >&2
    exit 1
}

today="$(date -u +%F)"
if [[ "$today" > "$EXPIRY" ]]; then
    fail "OpenSpout exception $ADVISORY expired after $EXPIRY (today $today UTC). Update openspout and remove the ignore, or renew only with fresh explicit MH approval."
fi

# Exact exception scope: composer.json must ignore exactly the
# one approved advisory, and composer.lock must pin exactly
# the approved openspout version.
php -r '
    [$advisory, $package, $lockedVersion] = [$argv[1], $argv[2], $argv[3]];
    $composer = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
    $ignore = $composer["config"]["audit"]["ignore"] ?? null;
    if ($ignore !== [$advisory]) {
        fwrite(STDERR, "config.audit.ignore must list exactly [$advisory]\n");
        exit(1);
    }
    $lock = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    $versions = [];
    foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $pkg) {
        if (($pkg["name"] ?? null) === $package) {
            $versions[] = $pkg["version"] ?? null;
        }
    }
    if ($versions !== [$lockedVersion]) {
        fwrite(STDERR, "$package must be locked at exactly $lockedVersion\n");
        exit(1);
    }
' "$ADVISORY" "$PACKAGE" "$LOCKED_VERSION" \
    || fail "exception scope mismatch (ignore list or locked $PACKAGE version changed)."

audit_json="$(mktemp)"
trap 'rm -f "$audit_json"' EXIT

if ! composer audit --locked --format=json > "$audit_json"; then
    cat "$audit_json" >&2
    fail "composer audit --locked reported unignored advisories."
fi

# Fail closed on any advisory other than the single approved
# ignored one, even if a future composer version changes exit
# code semantics.
php -r '
    [$advisory, $package] = [$argv[1], $argv[2]];
    $audit = json_decode(file_get_contents($argv[3]), true, 512, JSON_THROW_ON_ERROR);
    $reported = $audit["advisories"] ?? null;
    if (!is_array($reported) || $reported !== []) {
        fwrite(STDERR, "composer audit reported unignored advisories\n");
        exit(1);
    }
    $ignored = [];
    foreach (($audit["ignored-advisories"] ?? []) as $pkg => $advisories) {
        foreach ($advisories as $entry) {
            $ignored[] = [$pkg, $entry["advisoryId"] ?? null];
        }
    }
    if ($ignored !== [[$package, $advisory]]) {
        fwrite(STDERR, "ignored advisories must be exactly [[$package, $advisory]]; the exception is stale or widened\n");
        exit(1);
    }
' "$ADVISORY" "$PACKAGE" "$audit_json" \
    || fail "composer audit output does not match the exact approved exception."

echo "Security audit passed: no unignored advisories; exactly one MH-approved exception ignored ($ADVISORY, $PACKAGE $LOCKED_VERSION, expires after $EXPIRY)."
