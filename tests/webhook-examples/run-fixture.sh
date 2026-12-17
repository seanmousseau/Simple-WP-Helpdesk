#!/usr/bin/env bash
# Run one verify example against tests/fixtures/webhook-signature.json.
#
#   bash tests/webhook-examples/run-fixture.sh php tests/webhook-examples/verify.php
#
# The valid case must exit 0 and print "valid". Every rejected case must exit 1 and print
# "invalid", which also shows that the example does not crash on bad input. Needs jq.
set -u

if [ "$#" -eq 0 ]; then
  echo "usage: $0 COMMAND [ARGS...]" >&2
  exit 2
fi

fixture="$(cd "$(dirname "$0")/.." && pwd)/fixtures/webhook-signature.json"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

secret="$(jq -j .secret "$fixture")"
timestamp="$(jq -j .timestamp "$fixture")"
signature="$(jq -j .signature "$fixture")"
jq -j .body "$fixture" > "$work/body"
{ cat "$work/body"; printf ' '; } > "$work/changed-body"

failures=0

# check NAME EXPECTED_EXIT NOW SECRET BODY_FILE [TIMESTAMP [SIGNATURE]]
# The exit code alone is not enough: a crash can also exit 1. So the message on stderr must be
# exactly "valid" for 0, exactly "invalid" for 1, and start with "usage:" for 2.
check() {
  local name="$1" expected="$2" now="$3" key="$4" body="$5" message code
  shift 5
  message="$(SWH_NOW="$now" SWH_WEBHOOK_SECRET="$key" "${RUN[@]}" "$body" "$@" 2>&1 >/dev/null)"
  code=$?
  local ok=0
  case "$expected" in
    0) [ "$code" -eq 0 ] && [ "$message" = "valid" ] && ok=1 ;;
    1) [ "$code" -eq 1 ] && [ "$message" = "invalid" ] && ok=1 ;;
    2) [ "$code" -eq 2 ] && [ "${message#usage:}" != "$message" ] && ok=1 ;;
  esac
  if [ "$ok" -eq 1 ]; then
    echo "ok   $name (exit $code: $(printf '%s' "$message" | head -c 20))"
  else
    echo "FAIL $name: expected exit $expected, got $code, stderr: $(printf '%s' "$message" | head -c 200)"
    failures=$((failures + 1))
  fi
}

RUN=("$@")
now=$((timestamp + 10))

check "valid"                      0 "$now" "$secret"       "$work/body"         "$timestamp" "$signature"
check "valid at the 5 minute edge" 0 $((timestamp + 300)) "$secret" "$work/body" "$timestamp" "$signature"
check "changed body"               1 "$now" "$secret"       "$work/changed-body" "$timestamp" "$signature"
check "changed timestamp"          1 "$now" "$secret"       "$work/body"         "$((timestamp + 1))" "$signature"
check "old timestamp"              1 $((timestamp + 301)) "$secret" "$work/body" "$timestamp" "$signature"
check "future timestamp"           1 $((timestamp - 301)) "$secret" "$work/body" "$timestamp" "$signature"
check "wrong secret"               1 "$now" "${secret}x"    "$work/body"         "$timestamp" "$signature"
check "missing signature"          1 "$now" "$secret"       "$work/body"         "$timestamp"
check "missing timestamp"          1 "$now" "$secret"       "$work/body"
check "empty signature"            1 "$now" "$secret"       "$work/body"         "$timestamp" ""
check "no sha256 prefix"           1 "$now" "$secret"       "$work/body"         "$timestamp" "${signature#sha256=}"
check "signature too short"        1 "$now" "$secret"       "$work/body"         "$timestamp" "sha256=00"
check "signature too long"         1 "$now" "$secret"       "$work/body"         "$timestamp" "${signature}00"
check "signature not hex"          1 "$now" "$secret"       "$work/body"         "$timestamp" "sha256=$(printf 'z%.0s' $(seq 1 64))"
check "uppercase signature"        1 "$now" "$secret"       "$work/body"         "$timestamp" "sha256=$(printf '%s' "${signature#sha256=}" | tr 'a-f' 'A-F')"
check "non-ASCII signature"        1 "$now" "$secret"       "$work/body"         "$timestamp" "sha256=é"
check "malformed timestamp"        1 "$now" "$secret"       "$work/body"         "abc" "$signature"
check "bad usage: no secret"       2 "$now" ""              "$work/body"         "$timestamp" "$signature"
check "bad usage: SWH_NOW text"    2 "abc"  "$secret"       "$work/body"         "$timestamp" "$signature"
check "bad usage: SWH_NOW minus"   2 "-5"   "$secret"       "$work/body"         "$timestamp" "$signature"

if [ "$failures" -ne 0 ]; then
  echo "$failures check(s) failed"
  exit 1
fi
echo "all checks passed"
