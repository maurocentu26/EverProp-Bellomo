#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA outbound]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && $# == 1 && $1 =~ ^[a-f0-9]{40}$ ]] || die 'se requiere la revisión exacta del QA privado'
revision=$1
kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] || die 'directorio privado inválido'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
readonly data_project=everprop-staging-e2e-data
active="$state/database-active"
run_file="$state/widget-runs/$revision/run-id"
for file in "$active" "$run_file"; do
    [[ -f $file && ! -L $file && -O $file && $(stat -c %a -- "$file") == 600 ]] || die 'falta la identidad privada de la corrida'
done
[[ $(cat "$active") == "$revision" ]] || die 'la base activa no corresponde a la corrida original'
run_id=$(cat "$run_file")
[[ $run_id =~ ^[a-f0-9]{32}$ ]] || die 'identidad de corrida inválida'
mounted=$(docker_local inspect --type container --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$data_project-mysql-1")
[[ $mounted == "true|$data_project|${data_project}_qa_mysql_$revision" ]] || die 'el volumen activo no corresponde al QA'

status=$(E2E_GEMINI_PRIVATE_QA=1 E2E_GEMINI_VERIFY_FIXTURE_DB=1 bash "$kit/staging-gemini-preflight.sh" "$revision") || die 'no se pudo acreditar el runtime'
grep -q '^staging-runtime .*"matchesExpected":true' <<< "$status" || die 'API, worker y panel requieren la revisión exacta'
worker=everprop-staging-e2e-runtime-worker-1
worker_id=$(docker_local inspect --type container --format '{{.Id}}' "$worker")
[[ $worker_id =~ ^[a-f0-9]{64}$ ]] || die 'no se pudo identificar el worker'
timeout 45s docker --host unix:///var/run/docker.sock exec -i -e "E2E_QA_RECOVERY_RUN_ID=$run_id" \
    --workdir /var/www/html "$worker_id" php -d display_errors=0 < "$kit/staging-gemini-resume-fixture-outbound.php"
