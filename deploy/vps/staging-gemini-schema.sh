#!/usr/bin/env bash
# Print the schema for a fresh, disposable Gemini QA database.
set -euo pipefail
export LC_ALL=C

schema_dir="$(cd "$(dirname "$0")/../../everprop-api/database/schema" && pwd)"
baseline="$schema_dir/bellomo_crm_omnichannel_mysql8.baseline.sql"
digest=4c8b170bc6f8b6827e9b85e756acb2254ccf392b0ff4c11459c775366bae472d
if ! printf '%s  %s\n' "$digest" "$baseline" | sha256sum --check --status; then
    printf '%s\n' 'The schema baseline does not match the expected SHA-256' >&2
    exit 1
fi

shopt -s nullglob
forwards=("$schema_dir"/forward/*.sql)
(( ${#forwards[@]} > 0 )) || { printf '%s\n' 'No schema forwards found' >&2; exit 1; }

# The hash pins both the schema and the boundaries of the seed block.
# CREATE fails on an existing database when imported in batch mode without --force.
awk '
    /^-- SEED BELLOMO$/ { skip = 1 }
    /^INSERT IGNORE INTO schema_versions / { skip = 0 }
    skip { next }
    /^CREATE DATABASE IF NOT EXISTS bellomo_crm$/ { $0 = "CREATE DATABASE everprop_staging_e2e" }
    /^USE bellomo_crm;$/ { $0 = "USE everprop_staging_e2e;" }
    { print }
' "$baseline"
for forward in "${forwards[@]}"; do
    printf '\n'
    cat "$forward"
done
