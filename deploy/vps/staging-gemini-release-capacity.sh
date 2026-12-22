#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [QA release]: %s\n' "$*" >&2; exit 1; }
bytes() { [[ ${1:-} =~ ^[1-9][0-9]{0,14}$ ]]; }

widget_checkout_fits_memory() {
    local checkout_bytes=$1 shm=/dev/shm available inodes memory_kib device other path
    local headroom cgroup scope limit used
    shift
    bytes "$checkout_bytes" && [[ -d $shm && ! -L $shm && -w $shm && -k $shm ]] || return 1
    [[ $(stat -f -c %T -- "$shm") == tmpfs ]] || return 1
    [[ $(stat -c %u -- "$shm") == 0 ]] || return 1
    device=$(stat -Lc %d -- "$shm") || return 1
    for path in "$@"; do
        other=$(stat -Lc %d -- "$path") || return 1
        [[ $device != "$other" ]] || return 1
    done
    available=$(df --output=avail -B1 -- "$shm" | awk 'NR == 2 {print $1}') || return 1
    inodes=$(df --output=iavail -- "$shm" | awk 'NR == 2 {print $1}') || return 1
    memory_kib=$(awk '/^MemAvailable:/ {print $2; exit}' /proc/meminfo) || return 1
    bytes "$available" && bytes "$inodes" && bytes "$memory_kib" || return 1
    # The browser is capped at 448 MiB. Keep additional host headroom before using RAM for Git.
    headroom=$((checkout_bytes + 512 * 1024 * 1024))
    (( available >= checkout_bytes && inodes >= (checkout_bytes + 4095) / 4096 + 128 &&
       memory_kib >= (headroom + 1023) / 1024 )) || return 1
    cgroup=$(awk -F: '$1 == 0 && $2 == "" {print $3; exit}' /proc/self/cgroup) || return 1
    [[ $cgroup == /* && $cgroup != *..* ]] || return 1
    scope="/sys/fs/cgroup${cgroup%/}"
    [[ -d $scope && -r $scope/cgroup.procs ]] || return 1
    while [[ $scope == /sys/fs/cgroup || $scope == /sys/fs/cgroup/* ]]; do
        if [[ -e $scope/memory.max ]]; then
            [[ -r $scope/memory.max ]] || return 1
            read -r limit < "$scope/memory.max" || return 1
            if [[ $limit != max ]]; then
                read -r used < "$scope/memory.current" || return 1
                bytes "$limit" && { [[ $used == 0 ]] || bytes "$used"; } || return 1
                (( limit - used >= headroom )) || return 1
            fi
        fi
        scope=${scope%/*}
    done
    printf 'QA widget tmpfs: libre=%s bytes, inodos=%s, MemAvailable=%s KiB, checkout=%s bytes\n' \
        "$available" "$inodes" "$memory_kib" "$checkout_bytes"
}

[[ ${DEPLOY_ENV:-} == staging ]] || die 'se requiere el entorno staging'
if [[ ${1:-} == --widget-checkout-memory ]]; then
    [[ $# == 3 && $3 == /* && -d $3 ]] && widget_checkout_fits_memory "$2" /tmp "$3" ||
        die 'el montaje temporal de QA no tiene memoria acreditada'
    exit
fi

[[ $# == 5 || $# == 6 || $# == 7 || $# == 8 ]] || die 'argumentos de capacidad de QA inválidos'
bytes "$1" && bytes "$2" && bytes "$3" ||
    die 'se requieren los bytes de los artefactos, las imágenes y la reserva medida de QA'
required=$(( $1 + $2 + $3 ))
[[ $4 == /* && -d $4 && -x $4 ]] || die 'no se pudo comprobar la ruta base de staging'
qa_state=${7:-"$4/gemini-qa-data"}
[[ $# -lt 7 || ( -n $7 && $qa_state == /* && -d $qa_state && -x $qa_state ) ]] ||
    die 'no se pudo comprobar el montaje privado de QA'
if (( $# == 8 )); then
    bytes "$8" && (( $8 < $2 )) || die 'presupuesto temporal de QA inválido'
fi

if (( $# >= 6 )); then
    [[ $6 =~ ^[0-9a-f]{64}$ ]] || die 'el hash del navegador de QA no es válido'
    browser=$(docker --host unix:///var/run/docker.sock image inspect \
        --format '{{index .Config.Labels "everprop.qa.browser.dockerfile"}}|{{.Config.User}}' "everprop-staging-e2e-browser:${6:0:16}") ||
        die 'se requiere la imagen del navegador de QA ya cargada'
    [[ $browser == "$6|node" ]] || die 'la imagen del navegador de QA no corresponde al build verificado'
fi

docker_config=$(docker --host unix:///var/run/docker.sock info --format '{{.DockerRootDir}}|{{.Driver}}') ||
    die 'no se pudo identificar el almacenamiento de Docker con permisos de lectura'
IFS='|' read -r docker_root driver <<< "$docker_config"
[[ $docker_root == /* && -d $docker_root/volumes ]] || die 'no se pudo comprobar la ruta de Docker y sus volúmenes'

paths=(/tmp "$4" "$docker_root" "$docker_root/volumes")
if [[ -d $qa_state ]]; then paths+=("$qa_state"); fi
case "$driver" in
    overlay2)
        [[ -d $docker_root/overlay2 ]] || die 'no se pudo comprobar la ruta del almacenamiento overlay2'
        paths+=("$docker_root/overlay2")
        ;;
    overlayfs)
        [[ $5 == /* && -d $5 ]] || die 'falta la ruta de containerd verificada en el VPS'
        paths+=("$5")
        ;;
    *) die 'el controlador de almacenamiento requiere una medición específica' ;;
esac

# Se aplica el presupuesto entero a cada montaje como límite conservador.
declare -A measured=()
lowest=$required
for path in "${paths[@]}"; do
    [[ -d $path ]] || die "no se pudo comprobar el montaje de $path"
    if ! available=$(df --output=avail -B1 -- "$path" | awk 'NR == 2 {print $1}'); then
        die "no se pudo medir el espacio de $path"
    fi
    bytes "$available" || die "espacio libre desconocido o cero en $path"
    measured[$path]=$available
    if (( available < lowest )); then lowest=$available; fi
done

checkout=disk
if (( $# == 8 && lowest < required )) && widget_checkout_fits_memory "$8" "${paths[@]}"; then
    required=$((required - $8))
    checkout=tmpfs
fi
for path in "${paths[@]}"; do
    available=${measured[$path]}
    (( available >= required )) ||
        die "espacio insuficiente en $path (disponible=$available, requerido=$required bytes)"
    printf 'QA release: %s disponible=%s requerido=%s bytes\n' "$path" "$available" "$required"
done
if (( $# == 8 )); then printf 'QA widget checkout: %s\n' "$checkout"; fi
