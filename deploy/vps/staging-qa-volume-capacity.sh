#!/usr/bin/env bash
set -euo pipefail

[[ ${DEPLOY_ENV:-} == staging && $# == 0 ]] || exit 1
project=everprop-staging-e2e-data
docker_local() { timeout 10s docker --host unix:///var/run/docker.sock "$@"; }

root=$(docker_local info --format '{{.DockerRootDir}}')
[[ $root == /* && -d $root/volumes ]] || exit 1
volumes=$(docker_local volume ls --format '{{.Name}}' \
    --filter "label=com.docker.compose.project=$project" \
    --filter "label=com.docker.compose.volume=qa_mysql")
total=0
unreferenced=0
count=0
if [[ -n $volumes ]]; then
    while IFS= read -r volume; do
        [[ $volume =~ ^everprop-staging-e2e-data_qa_mysql(_[a-f0-9]{40})?$ ]] || exit 1
        info=$(docker_local volume inspect --format '{{.Driver}}|{{len .Options}}|{{.Mountpoint}}' "$volume")
        expected="$root/volumes/$volume/_data"
        [[ $info == "local|0|$expected" && -d $expected && ! -L $expected && $(realpath -e -- "$expected") == "$expected" ]] || exit 1
        references=$(docker_local ps -aq --filter "volume=$volume")
        bytes=$(timeout 15s nice -n 19 du -s -x -B1 -- "$expected" | cut -f1)
        [[ $bytes =~ ^[0-9]{1,15}$ ]] || exit 1
        total=$((total + bytes))
        count=$((count + 1))
        attached=yes
        if [[ -z $references ]]; then
            attached=no
            unreferenced=$((unreferenced + bytes))
        fi
        printf 'QA MySQL volume=%s allocated_bytes=%s attached=%s\n' "$volume" "$bytes" "$attached"
    done <<< "$volumes"
fi
printf 'QA MySQL volumes=%s allocated_bytes=%s unreferenced_bytes=%s\n' "$count" "$total" "$unreferenced"
