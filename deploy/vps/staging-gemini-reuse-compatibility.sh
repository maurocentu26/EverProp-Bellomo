#!/usr/bin/env bash
set -euo pipefail

[[ $# == 2 && $1 =~ ^[a-f0-9]{40}$ && $2 =~ ^[a-f0-9]{40}$ ]] || exit 1
previous=$1
release=$2
git merge-base --is-ancestor "$previous" "$release"
protected=(everprop-api everprop-public 'deploy/vps/staging-gemini-data*'
    deploy/vps/staging-gemini-schema.sh ':(exclude)everprop-api/tests')
if git diff --quiet --no-ext-diff "$previous" "$release" -- "${protected[@]}" \
    ':(exclude,top,literal)everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php'; then
    exit 0
fi

# Reuse only for the reviewed CRM-029 source tree and its known active QA pair.
reviewed_runtime=cff948c0f7dd8d887f4599f464254f2600e16182
reviewed_fix=091d55cf6d904f8be265beb9ab08aff47edaccaa
[[ $previous == "$reviewed_runtime" ]] || exit 1
git merge-base --is-ancestor "$reviewed_fix" "$release"
git diff --quiet --no-ext-diff "$reviewed_fix" "$release" -- "${protected[@]}"
printf '%s\n' cf8a2f5f617d7c66652da653dc064c904ea7f065
