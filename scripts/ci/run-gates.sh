#!/usr/bin/env bash
# Apache-2.0 · (c) Rodrigo Vicente - TeamX Agency
# Installed by Milpa Greenhouse family gates kit (decisions/0645).
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel 2>/dev/null)" || { echo "not inside a git checkout" >&2; exit 2; }
cd "$ROOT" || exit 2

TMP_OUT="$(mktemp "${TMPDIR:-/tmp}/milpa-kit-gate.XXXXXX")"
trap 'rm -f "$TMP_OUT"' EXIT

failed=0

_now_ms() {
  if [ -n "${EPOCHREALTIME:-}" ]; then
    local s="${EPOCHREALTIME%.*}" us="${EPOCHREALTIME#*.}"
    printf '%d' "$(( 10#$s * 1000 + 10#${us:0:3} ))"
  else
    printf '%d' "$(( SECONDS * 1000 ))"
  fi
}

run_gate() {
  local script="$1"
  shift
  if [ ! -f "scripts/gates/$script" ]; then
    echo "FAIL  $script (missing)"
    failed=$((failed + 1))
    return
  fi
  local t0 t1 ms rc
  t0="$(_now_ms)"
  php "scripts/gates/$script" "$@" >"$TMP_OUT" 2>&1
  rc=$?
  t1="$(_now_ms)"
  ms=$((t1 - t0))
  if [ "$rc" -eq 0 ]; then
    printf 'PASS  %s (%dms)
' "$script" "$ms"
  else
    printf 'FAIL  %s (exit %d, %dms)
' "$script" "$rc" "$ms"
    sed 's/^/      /' "$TMP_OUT" | head -n 120
    failed=$((failed + 1))
  fi
}

if [ -n "${MILPA_IDENTITY_RANGE:-}" ]; then
  run_gate verify-commit-identity.php --allow-bots --range="$MILPA_IDENTITY_RANGE"
  run_gate verify-commit-message.php --range="$MILPA_IDENTITY_RANGE"
  run_gate verify-staged-secrets-and-privacy.php --public-repo --range="$MILPA_IDENTITY_RANGE"
else
  run_gate verify-commit-identity.php --allow-bots --head
  run_gate verify-commit-message.php --head
  run_gate verify-staged-secrets-and-privacy.php --public-repo
fi
run_gate verify-staged-php-syntax.php
run_gate verify-conflict-markers.php
run_gate verify-strict-types.php
run_gate verify-license-headers.php
run_gate verify-hook-ci-parity.php

if [ "$failed" -gt 0 ]; then
  echo "BLOCKED: $failed gate(s) failed."
  exit 1
fi
echo "OK: every family gate passed."
exit 0
