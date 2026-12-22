#!/usr/bin/env bash
set -euo pipefail
shopt -s nullglob

[[ ${DEPLOY_ENV:-} == staging && $# == 1 && $1 =~ ^(/[a-zA-Z0-9_./-]+)?$ ]] ||
    { printf 'ERROR [QA storage]: se requiere staging y una ruta de almacenamiento verificada\n' >&2; exit 1; }

state=/opt/everprop-staging/gemini-qa-data
project=everprop-staging-e2e-data
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

usage() {
    local label=$1 total path
    shift
    local -a paths=()
    for path; do
        if [[ -d $path && ! -L $path ]]; then paths+=("$path"); fi
    done
    if (( ${#paths[@]} == 0 )); then
        printf 'QA storage: %s paths=0 bytes=0\n' "$label"
    elif total=$(timeout 15s ionice -c3 nice -n 19 du -x -s -B1 -- "${paths[@]}" |
            awk '{sum += $1} END {printf "%.0f",sum}'); then
        printf 'QA storage: %s paths=%d bytes=%s\n' "$label" "${#paths[@]}" "$total"
    else
        printf 'QA storage: %s medición incompleta\n' "$label"
    fi
}

docker_root=$(docker_local info --format '{{.DockerRootDir}}')
[[ $docker_root == /* && -d $docker_root/volumes ]] || { printf 'ERROR [QA storage]: raíz Docker sin acreditar\n' >&2; exit 1; }
df --output=target,size,used,avail,pcent -B1 -- /tmp /opt/everprop-staging "$docker_root/volumes" /dev/shm

usage transports /tmp/everprop-staging-qa-{release-*,outbound-*,data,runtime,ingress,fixtures,browser,widget,widget-report}
usage staging_qa_state "$state"
usage widget_runs "$state/widget-runs"
usage image_store "$docker_root/overlay2" "$1"
usage host_logs /var/log

active=""
if [[ -f $state/database-active && ! -L $state/database-active ]]; then
    read -r active < "$state/database-active" || true
fi
volumes=$(docker_local volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}')
running=() retained=()
while IFS= read -r volume; do
    [[ $volume == "${project}_"qa_mysql_* && ${volume##*_} =~ ^[a-f0-9]{40}$ ]] || continue
    if [[ ${volume##*_} == "$active" ]]; then
        running+=("$docker_root/volumes/$volume/_data")
    else
        retained+=("$docker_root/volumes/$volume/_data")
    fi
done <<< "$volumes"
usage active_qa_mysql "${running[@]}"
usage retained_qa_mysql "${retained[@]}"
