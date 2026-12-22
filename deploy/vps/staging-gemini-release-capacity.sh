#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [QA release]: %s\n' "$*" >&2; exit 1; }
bytes() { [[ ${1:-} =~ ^[1-9][0-9]{0,14}$ ]]; }

[[ ${DEPLOY_ENV:-} == staging && ( $# == 5 || $# == 6 || $# == 7 ) ]] || die 'se requiere el entorno staging'
bytes "$1" && bytes "$2" && bytes "$3" ||
    die 'se requieren los bytes de los artefactos, las imágenes y la reserva medida de QA'
required=$(( $1 + $2 + $3 ))
[[ $4 == /* && -d $4 && -x $4 ]] || die 'no se pudo comprobar la ruta base de staging'
qa_state=${7:-"$4/gemini-qa-data"}
[[ $# != 7 || ( -n $7 && $qa_state == /* && -d $qa_state && -x $qa_state ) ]] ||
    die 'no se pudo comprobar el montaje privado de QA'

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
for path in "${paths[@]}"; do
    [[ -d $path ]] || die "no se pudo comprobar el montaje de $path"
    if ! available=$(df --output=avail -B1 -- "$path" | awk 'NR == 2 {print $1}'); then
        die "no se pudo medir el espacio de $path"
    fi
    bytes "$available" || die "espacio libre desconocido o cero en $path"
    (( available >= required )) ||
        die "espacio insuficiente en $path (disponible=$available, requerido=$required bytes)"
    printf 'QA release: %s disponible=%s requerido=%s bytes\n' "$path" "$available" "$required"
done
