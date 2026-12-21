#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA browser]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && $# -eq 0 ]] || die 'se requiere DEPLOY_ENV=staging, sin argumentos'
kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
web_network=everprop-staging-e2e-web
runtime=everprop-staging-e2e-runtime
gateway=everprop-staging-e2e-ingress
ca="$state/ingress/ca.pem"

[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] ||
    die 'se requiere el directorio privado de QA'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
[[ -f $ca && ! -L $ca && -O $ca ]] || die 'falta la CA privada de QA'
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$web_network") == "true|$runtime" ]] ||
    die 'la red web de QA no está aislada'
gateway_info=$(docker_local inspect --type container --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{len .HostConfig.PortBindings}}|{{len .NetworkSettings.Networks}}|{{(index .NetworkSettings.Networks "everprop-staging-e2e-web").IPAddress}}' "$gateway-ingress-1")
IFS='|' read -r running project dir ports networks ip <<< "$gateway_info"
[[ $running == true && $project == "$gateway" && $dir == "$state/ingress" && $ports == 0 && $networks == 1 &&
    $ip =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die 'el ingreso no corresponde al proxy privado de QA'

source "$kit/staging-gemini-chromium.sh"
configure_staging_qa_chromium "$kit" "$web_network" "$ca"
timeout 90s docker --host unix:///var/run/docker.sock run "${qa_browser_options[@]}" \
    --mount "type=bind,source=$kit/staging-gemini-browser.mjs,target=/qa/smoke.mjs,readonly" \
    --env "QA_INGRESS_IP=$ip" "$qa_browser_image" sh -ec "$qa_browser_entry" chromium node /qa/smoke.mjs
