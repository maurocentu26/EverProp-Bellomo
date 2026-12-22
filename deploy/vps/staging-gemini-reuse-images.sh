#!/usr/bin/env bash
set -euo pipefail
umask 077

die() { printf 'ERROR [QA imágenes derivadas]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }
digest() { sha256sum < "$1" | cut -d ' ' -f 1; }

[[ ${DEPLOY_ENV:-} == staging && $# == 4 ]] || die 'se requiere staging, revisión base, candidata, archivo y SHA-256'
base=$1
release=$2
patch=$3
patch_sha=$4
[[ $base =~ ^[a-f0-9]{40}$ && $release =~ ^[a-f0-9]{40}$ && ${base:0:7} != "${release:0:7}" &&
   $patch_sha =~ ^[a-f0-9]{64}$ && -f $patch && ! -L $patch ]] || die 'revisiones o archivo inválidos'

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
snapshot="$work/patch.tar"
limit=1048576
head -c "$((limit + 1))" -- "$patch" > "$snapshot"
[[ $(stat -c %s -- "$snapshot") -le $limit && $(digest "$snapshot") == "$patch_sha" ]] || die 'tamaño o SHA-256 del archivo inválido'

directory=everprop-api/app/Domain/AgentRuntime
files=(Coordinator/AgentCoordinator.php Coordinator/OutputGuard.php Tools/ToolGateway.php)
knowledge=Knowledge/KnowledgeService.php
listing=$(LC_ALL=C tar -tvf "$snapshot" --ignore-zeros --numeric-owner --full-time --quoting-style=escape) || die 'archivo tar inválido'
declare -A members expected_hash
while read -r mode owner size date time name; do
    case "$name" in
        everprop-api/|everprop-api/app/|everprop-api/app/Domain/|everprop-api/app/Domain/AgentRuntime/|"$directory/"|"$directory/Coordinator/"|"$directory/Tools/"|"$directory/Knowledge/")
            [[ $mode == drwxrwxr-x || $mode == drwxr-xr-x ]] || die 'el tar contiene un directorio inválido'
            [[ $size == 0 ]] || die 'el tar contiene un directorio con datos'
            ;;
        "$directory/Coordinator/AgentCoordinator.php"|"$directory/Coordinator/OutputGuard.php"|"$directory/Tools/ToolGateway.php"|"$directory/$knowledge")
            [[ $mode == -rw-rw-r-- || $mode == -rw-r--r-- ]] || die 'el tar contiene un PHP no regular o con modo inválido'
            [[ $size =~ ^[1-9][0-9]{0,6}$ && $size -le $limit ]] || die 'tamaño de PHP inválido'
            ;;
        *) die 'el tar contiene una ruta inesperada' ;;
    esac
    [[ -z ${members[$name]:-} ]] || die 'el tar contiene miembros repetidos'
    members[$name]=$size
done <<< "$listing"

if [[ -n ${members[$directory/$knowledge]:-} ]]; then files+=("$knowledge"); fi
mkdir -- "$work/api" "$work/panel"
for file in "${files[@]}"; do
    member="$directory/$file"
    [[ -n ${members[$member]:-} ]] || die "falta $file en el tar"
    destination="$work/api/${member#everprop-api/}"
    mkdir -p -- "$(dirname -- "$destination")"
    tar -xOf "$snapshot" -- "$member" > "$destination"
    [[ $(stat -c %s -- "$destination") == "${members[$member]}" ]] || die "tamaño extraído inválido para $file"
    chmod 0644 -- "$destination"
    expected_hash[$file]=$(digest "$destination")
    if [[ $file == "$knowledge" ]]; then
        case "${expected_hash[$file]}" in
            3bf50d30323d9e39a0fd193628ce937e60e5914795c77f84328f9f53505b5953|8dc9f61b1e50e59a277c2fbc6c052641b05ccab35d3b5e907f98e2a9c3291028) ;;
            *) die 'el servicio de conocimiento difiere de las revisiones de expensas aprobadas para QA' ;;
        esac
    fi
done

project=everprop-staging-e2e-runtime
container_format='{{.Id}}|{{.Name}}|{{.State.Running}}|{{.State.Health.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{.Image}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{len .HostConfig.PortBindings}}'
image_format='{{.Id}}|{{.Os}}|{{.Architecture}}|{{with index . "Variant"}}{{.}}{{end}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{index .Config.Labels "everprop.deploy"}}'
derived_format="$image_format"'|{{index .Config.Labels "com.everprop.qa.base-revision"}}|{{index .Config.Labels "com.everprop.qa.base-image"}}|{{index .Config.Labels "com.everprop.qa.patch-sha256"}}'
config_format='{{range $key := split "User Env Entrypoint Cmd WorkingDir Healthcheck ExposedPorts Volumes StopSignal OnBuild Shell ArgsEscaped" " "}}{{json (index $.Config $key)}}{{println}}{{end}}'
layers_format='{{range .RootFS.Layers}}{{println .}}{{end}}'
declare -A identity active_id active_revision base_id base_tag release_tag base_layers base_config release_id existing_id

for service in api worker panel; do
    name="$project-$service-1"
    identity[$service]=$(docker_local inspect --type container --format "$container_format" "$name") || die "falta $service en QA privado"
    IFS='|' read -r id container running health owner member image revision ports <<< "${identity[$service]}"
    [[ $id =~ ^[a-f0-9]{64}$ && $container == "/$name" && $running == true && $health == healthy &&
       $owner == "$project" && $member == "$service" && $image =~ ^sha256:[a-f0-9]{64}$ &&
       $revision =~ ^[a-f0-9]{40}$ && $ports == 0 ]] || die "$service no acredita el QA privado activo"
    active_id[$service]=$image
    active_revision[$service]=$revision
done
active=${active_revision[api]}
[[ ${active_revision[worker]} == "$active" && ${active_revision[panel]} == "$active" &&
   ${active_id[api]} == "${active_id[worker]}" ]] || die 'API, worker y panel activos no acreditan una revisión común'

for service in api panel; do
    base_tag[$service]="everprop-staging-qa-$service:${base:0:7}"
    release_tag[$service]="everprop-staging-qa-$service:${release:0:7}"
    info=$(docker_local image inspect --format "$image_format" "${base_tag[$service]}") || die "falta la imagen original de $service"
    image=${info%%|*}
    [[ $image =~ ^sha256:[a-f0-9]{64}$ && $info == "$image|linux|amd64||$base|github-actions" ]] ||
        die "la imagen original de $service no acredita su ID, plataforma y procedencia"
    base_id[$service]=$image
    base_layers[$service]=$(docker_local image inspect --format "$layers_format" "$image")
    [[ ${base_layers[$service]} =~ ^sha256:[a-f0-9]{64}($'\n'sha256:[a-f0-9]{64})*$ ]] || die "capas base inválidas de $service"
    base_config[$service]=$(docker_local image inspect --format "$config_format" "$image")
    triggers=$(docker_local image inspect --format '{{if index .Config "OnBuild"}}true{{else}}false{{end}}' "$image")
    [[ $triggers == false ]] || die "la base de $service tiene instrucciones de compilación heredadas"
    existing_id[$service]=$(docker_local image ls --no-trunc --quiet "${release_tag[$service]}")
    [[ -z ${existing_id[$service]} || ${existing_id[$service]} =~ ^sha256:[a-f0-9]{64}$ ]] || die "etiqueta de candidata ambigua de $service"
done

verify_derived() {
    local service=$1 image=$2 revision=$3 patch_digest=$4 layers extra
    [[ $(docker_local image inspect --format "$derived_format" "$image") == \
       "$image|linux|amd64||$revision|staging-qa-delta|$base|${base_id[$service]}|$patch_digest" ]] ||
        die "procedencia inválida de $service para la revisión $revision"
    [[ $(docker_local image inspect --format "$config_format" "$image") == "${base_config[$service]}" ]] ||
        die "cambió la configuración de ejecución de $service"
    layers=$(docker_local image inspect --format "$layers_format" "$image")
    if [[ $service == api ]]; then
        [[ $layers == "${base_layers[$service]}"$'\n'* ]] || die 'la API no conserva sus capas base'
        extra=${layers#"${base_layers[$service]}"$'\n'}
        [[ $extra =~ ^sha256:[a-f0-9]{64}$ ]] || die 'la API derivada debe agregar una sola capa'
    else
        [[ $layers == "${base_layers[$service]}" ]] || die 'cambiaron las capas del panel'
    fi
}

if [[ $active != "$base" ]]; then
    active_patch=$(docker_local image inspect --format '{{index .Config.Labels "com.everprop.qa.patch-sha256"}}' "${active_id[api]}")
    [[ $active_patch =~ ^[a-f0-9]{64}$ ]] || die 'la revisión activa no acredita un SHA-256 de parche'
fi

for service in api panel; do
    if [[ $active == "$base" ]]; then
        [[ ${active_id[$service]} == "${base_id[$service]}" ]] || die "la imagen activa de $service difiere de la original"
    else
        [[ $(docker_local image inspect --format '{{.Id}}' "everprop-staging-qa-$service:${active:0:7}") == "${active_id[$service]}" ]] ||
            die "la etiqueta activa de $service no apunta a su imagen verificada"
        verify_derived "$service" "${active_id[$service]}" "$active" "$active_patch"
    fi
done

for service in api panel; do
    image=${existing_id[$service]}
    if [[ -n $image ]]; then verify_derived "$service" "$image" "$release" "$patch_sha"; fi
done

printf 'ARG BASE_IMAGE\nFROM ${BASE_IMAGE}\n' > "$work/panel/Dockerfile"
cp -- "$work/panel/Dockerfile" "$work/api/Dockerfile"
printf 'COPY --chown=everprop:everprop app/ /var/www/html/app/\n' >> "$work/api/Dockerfile"
for service in api panel; do
    image=${existing_id[$service]}
    if [[ -z $image ]]; then
        [[ $(docker_local image inspect --format '{{.Id}}' "${base_tag[$service]}") == "${base_id[$service]}" ]] || die "cambió la etiqueta base de $service"
        timeout 120s docker --host unix:///var/run/docker.sock build --network none --pull=false \
            --build-arg "BASE_IMAGE=${base_tag[$service]}" --iidfile "$work/$service.iid" \
            --label "org.opencontainers.image.revision=$release" --label 'everprop.deploy=staging-qa-delta' \
            --label "com.everprop.qa.base-revision=$base" --label "com.everprop.qa.base-image=${base_id[$service]}" \
            --label "com.everprop.qa.patch-sha256=$patch_sha" "$work/$service" >&2
        image=$(cat -- "$work/$service.iid")
    fi
    [[ $image =~ ^sha256:[a-f0-9]{64}$ ]] || die "ID de candidata inválido para $service"
    verify_derived "$service" "$image" "$release" "$patch_sha"
    release_id[$service]=$image
done

# Check the candidate without invoking the application entrypoint or mounting QA data.
installed=()
for file in "${files[@]}"; do installed+=("/var/www/html/${directory#everprop-api/}/$file"); done
observed=$(docker_local run --rm --pull=never --network none --read-only --cap-drop ALL --security-opt no-new-privileges \
    --entrypoint /bin/sh "${release_id[api]}" -ec '
        for file in "$@"; do
            stat -c "%a|%U|%G" -- "$file"
            sha256sum < "$file" | cut -d " " -f 1
        done
    ' sh "${installed[@]}") ||
    die 'no se pudieron comprobar los PHP de la API derivada'
expected=$(for file in "${files[@]}"; do printf '644|everprop|everprop\n%s\n' "${expected_hash[$file]}"; done)
[[ $observed == "$expected" ]] || die 'los PHP de la candidata no coinciden con el archivo verificado'

for service in api worker panel; do
    [[ $(docker_local inspect --type container --format "$container_format" "$project-$service-1") == "${identity[$service]}" ]] ||
        die "el contenedor activo de $service cambió durante la preparación"
done
for service in api panel; do
    current=$(docker_local image ls --no-trunc --quiet "${release_tag[$service]}")
    [[ -z $current || $current == "${release_id[$service]}" ]] || die "la etiqueta candidata de $service cambió durante la preparación"
done
for service in api panel; do
    docker_local image tag "${release_id[$service]}" "${release_tag[$service]}" >&2
done
printf 'qa-derived-images: %s %s\n' "${release_id[api]}" "${release_id[panel]}"
