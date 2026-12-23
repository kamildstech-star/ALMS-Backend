#!/usr/bin/env bash
# Read-only preflight for the assembled workspace. No deployment or migration.
set -euo pipefail
test -f .env && test ! -L .env && test "$(stat -c %a .env)" = 600 || { echo '.env must be a private regular mode-600 file.' >&2; exit 1; }
docker compose -f compose.production.yaml config --quiet
# Parse only the nonsecret values without sourcing an arbitrary shell file.
value() { sed -n "s/^$1=//p" .env | tail -1; }
host=$(value ALMS_HOST)
origin=$(value ALMS_PUBLIC_URL)
stateful=$(value ALMS_STATEFUL_HOST)
tag=$(value ALMS_RELEASE_TAG)
[[ "$host" =~ ^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$ && "$tag" =~ ^[a-zA-Z0-9_.-]+$ ]] || { echo 'Invalid DNS hostname or immutable release tag.' >&2; exit 1; }
port=${stateful#"$host:"}
[[ "$origin" == "https://$stateful" && ( "$stateful" == "$host" || ( "$stateful" == "$host:$port" && "$port" =~ ^[0-9]{1,5}$ ) ) ]] || { echo 'HTTPS origin, host and stateful domain must match.' >&2; exit 1; }
tls=$(value ALMS_TLS_DIR)
auth=$(value ALMS_AUTH_FILE)
test -s "$tls/fullchain.pem" && test -s "$tls/privkey.pem" && test -s "$auth"
openssl x509 -in "$tls/fullchain.pem" -noout -checkend 86400
openssl x509 -in "$tls/fullchain.pem" -noout -checkhost "$host"
test "$(openssl x509 -noout -pubkey -in "$tls/fullchain.pem" | sha256sum)" = "$(openssl pkey -pubout -in "$tls/privkey.pem" 2>/dev/null | sha256sum)" || { echo 'TLS key and cert do not match.' >&2; exit 1; }
echo "Preflight passed; private HTTPS config, certificate and key match. No application changes."
