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

# Reviewed application-only updates may reuse this exact private QA database.
case "$previous" in
    cff948c0f7dd8d887f4599f464254f2600e16182) reviewed_fix=091d55cf6d904f8be265beb9ab08aff47edaccaa ;;
    fcfff8041b2c06e83e23030e7d9d52d9cb7d2221) reviewed_fix=4eae50bb96f66aba6942624526a33b1578445b9f ;;
    a9eb96e3070abc10556c1fcb3981ce2e45999f00) reviewed_fix=030e31620380bd370dff84f7853ec3f517aa9210 ;;
    7ecbd7a4bcdfdc7564a53b201f9eaa896473e5f9) reviewed_fix=dc2cfcce0625813c93840579950b37c23ecdeac6 ;;
    3b1946d64e6858fa0699488c558ddf45a85759af) reviewed_fix=ffd66980270db23feae6f2ab0c40ab2b9a2bb7dc ;;
    d9f50c9598148198c0e302dfcd50ca25c40b3803) reviewed_fix=90a8ba7bef463c538dbcd8746ba9090c27fdae76 ;;
    3511834e1f851f85556daab8c599949b1a796ae4) reviewed_fix=8de3275d3b71c3b70028825b12f3d769c8be0124 ;;
    *) exit 1 ;;
esac
git merge-base --is-ancestor "$reviewed_fix" "$release"
git diff --quiet --no-ext-diff "$reviewed_fix" "$release" -- "${protected[@]}"
printf '%s\n' cf8a2f5f617d7c66652da653dc064c904ea7f065
