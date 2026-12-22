#!/usr/bin/env bash
set -euo pipefail
shopt -s nullglob

[[ ${DEPLOY_ENV:-} == staging && $# == 1 && $1 =~ ^(/[a-zA-Z0-9_./-]+)?$ ]] ||
    { printf 'ERROR [QA storage]: se requiere staging y una ruta de almacenamiento verificada\n' >&2; exit 1; }

staging=/opt/everprop-staging
state=$staging/gemini-qa-data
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
    elif total=$(timeout 15s ionice -c3 nice -n 19 du -x -s -B1 -- "${paths[@]}" 2>/dev/null |
            awk '{sum += $1} END {printf "%.0f",sum}'); then
        printf 'QA storage: %s paths=%d bytes=%s\n' "$label" "${#paths[@]}" "$total"
    else
        printf 'QA storage: %s medición incompleta\n' "$label"
    fi
}

volume_row() {
    local volume=$1 data=$2 revision=legacy recipe_dir=$state run_dir="$state/widget-runs"
    local reference_rows references=unknown running_refs=unknown recipe=incomplete schema=unknown allocated=unknown marker=no file
    local -a recipe_files=(schema.sql staging-gemini-data.compose.yaml staging-gemini-data-grant.sql)
    if [[ $volume != "${project}_qa_mysql" ]]; then
        revision=${volume##*_}
        recipe_dir="$state/database-$revision"
        run_dir="$run_dir/$revision"
        recipe_files+=(staging-gemini-data-volume.compose.yaml)
    fi
    if [[ -e $recipe_dir/staging-gemini-data-compact.compose.yaml || -L $recipe_dir/staging-gemini-data-compact.compose.yaml ]]; then
        recipe_files+=(staging-gemini-data-compact.compose.yaml staging-gemini-data-compact.cnf)
    fi
    if [[ -d $recipe_dir && ! -L $recipe_dir && -O $recipe_dir && -f $recipe_dir/mysql.env &&
        ! -L $recipe_dir/mysql.env && -O $recipe_dir/mysql.env && $(stat -c %a -- "$recipe_dir/mysql.env") == 600 ]]; then
        recipe=complete
        for file in "${recipe_files[@]}"; do
            if [[ ! -f $recipe_dir/$file || -L $recipe_dir/$file || ! -O $recipe_dir/$file ]]; then
                recipe=incomplete
                break
            fi
        done
        if [[ $recipe == complete ]]; then
            schema=$(sha256sum -- "$recipe_dir/schema.sql" | awk '{print $1}') || schema=unknown
        fi
    fi
    if [[ -f $run_dir/run-id && ! -L $run_dir/run-id && -O $run_dir/run-id ]]; then marker=yes; fi
    if reference_rows=$(docker_local ps -a --filter "volume=$volume" --format '{{.State}}' 2>/dev/null); then
        references=$(awk 'NF {n++} END {print n+0}' <<< "$reference_rows")
        running_refs=$(awk '$0 == "running" || $0 == "paused" || $0 == "restarting" {n++} END {print n+0}' <<< "$reference_rows")
    fi
    allocated=$(timeout 5s ionice -c3 nice -n 19 du -x -s -B1 -- "$data" 2>/dev/null | awk '{print $1}') || allocated=unknown
    printf 'QA volume: revision=%s bytes=%s references=%s running=%s recipe=%s schema=%s run_marker=%s\n' \
        "$revision" "$allocated" "$references" "$running_refs" "$recipe" "$schema" "$marker"
}

docker_root=$(docker_local info --format '{{.DockerRootDir}}')
[[ $docker_root == /* && -d $docker_root/volumes ]] || { printf 'ERROR [QA storage]: raíz Docker sin acreditar\n' >&2; exit 1; }
mounts=(/tmp "$staging" "$docker_root/volumes" /dev/shm)
for filesystem in "$docker_root/overlay2" "$1"; do
    if [[ -d $filesystem ]]; then mounts+=("$filesystem"); fi
done
df --output=target,size,used,avail,pcent -B1 -- "${mounts[@]}"

runtime_format='{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{.Image}}'
for service in api worker panel; do
    runtime=$(docker_local inspect --type container --format "$runtime_format" "everprop-staging-$service" 2>/dev/null || true)
    IFS='|' read -r running_service runtime_project work_dir service_label revision image_id <<< "$runtime"
    observed_revision=unknown
    if [[ $running_service == true && $runtime_project == everprop-staging && $work_dir == "$staging" &&
        $service_label == "$service" && $revision =~ ^[a-f0-9]{7,40}$ && $image_id =~ ^sha256:[a-f0-9]{64}$ ]]; then
        image_revision=$(docker_local inspect --type image --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image_id" 2>/dev/null || true)
        if [[ $image_revision == "$revision" ]]; then observed_revision=$revision; fi
    fi
    printf 'Shared staging: service=%s revision=%s\n' "$service" "$observed_revision"
done

usage transports /tmp/everprop-staging-qa-{release,release-*,outbound-*,data,runtime,ingress,fixtures,browser,widget,widget-report}
usage staging_qa_state "$state"
usage widget_runs "$state/widget-runs"
usage image_store "$docker_root/overlay2" "$1"
usage host_logs /var/log

identity=$(docker_local inspect --type container --format '{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}|{{.Image}}' \
    "$project-mysql-1" 2>/dev/null || true)
IFS='|' read -r live owner active image <<< "$identity"
if [[ $live != true || $owner != "$project" ]]; then active=""; fi
if [[ -n $active && $image =~ ^sha256:[a-f0-9]{64}$ ]]; then
    printf 'QA MySQL: image=%s\n' "$image"
fi
volumes=$(docker_local volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}')
running=() others=()
while IFS= read -r volume; do
    [[ $volume == "${project}_qa_mysql" ||
        ( $volume == "${project}_qa_mysql_"* && ${volume##*_} =~ ^[a-f0-9]{40}$ ) ]] || continue
    path="$docker_root/volumes/$volume/_data"
    [[ -d $path && ! -L $path ]] || continue
    if [[ $volume == "$active" ]]; then
        running+=("$path")
    else
        others+=("$path")
    fi
    volume_row "$volume" "$path"
done <<< "$volumes"
usage active_qa_mysql "${running[@]}"
if (( ${#running[@]} )); then
    usage other_qa_mysql "${others[@]}"
else
    usage unattributed_qa_mysql "${others[@]}"
fi
