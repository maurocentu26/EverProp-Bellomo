#!/usr/bin/env bash
# EVP-300: despliegue de EverProp en el VPS Hostinger (stack /opt/everprop, nginx de borde compartido).
# Corre en el VPS como root; lo invocan deploy.ps1 o deploy.sh desde una máquina local, que suben el código.
#
#   remote-deploy.sh plan     <code.tar> <sha> <api|panel|all>   revisa sin tocar nada: forwards, memoria, disco
#   remote-deploy.sh deploy   <code.tar> <sha> <api|panel|all>   compila, backup, cambia y verifica; si falla, vuelve atrás
#   remote-deploy.sh rollback <api|panel|all>                    vuelve a la imagen anterior (tag :rollback)
#   remote-deploy.sh status                                      qué versión corre y qué forwards tiene la base
#
# Nunca aplica forwards ni enciende el scheduler. Si el release trae forwards que la base no tiene, el deploy
# de la API se frena: se aplican aparte, con autorización y backup, y se vuelve a correr.
set -euo pipefail

BASE=/opt/everprop
RELEASES=$BASE/releases
KIT_DIR="$(cd "$(dirname "$0")" && pwd)"
MIN_MEM_MB=${MIN_MEM_MB:-1500}
KEEP_RELEASES=${KEEP_RELEASES:-3}
PANEL_API_URL=${PANEL_API_URL:-https://api.everprop.app}
API_HOST=${API_HOST:-api.everprop.app}
PANEL_HOST=${PANEL_HOST:-everprop.app}

say() { printf '\n== %s\n' "$*"; }
die() { printf '\nERROR: %s\n' "$*" >&2; exit 1; }
dc() { docker compose --project-directory "$BASE" --profile backend "$@"; }
log_deploy() { printf '%s %s %s %s\n' "$(date -u +%FT%TZ)" "$1" "$2" "$3" >> "$BASE/deploys.log"; }

[ "$(id -u)" = 0 ] || die "correr con sudo"
cd "$BASE"
exec 9>"$BASE/.deploy.lock"
flock -n 9 || die "hay otro deploy en curso"

targets() { case "$1" in api) echo api ;; panel) echo panel ;; all) echo "api panel" ;; *) die "destino inválido: $1 (api|panel|all)" ;; esac; }

mysql_q() {
  docker exec everprop-mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N -B "$MYSQL_DATABASE" -e "$0"' "$1"
}

# Versiones de forwards del release (las que se registran en schema_versions) que la base todavía no tiene.
pending_forwards() {
  local dir=$1/everprop-api/database/schema/forward applied f v
  applied=$(mysql_q 'SELECT version FROM schema_versions')
  for f in "$dir"/*.sql; do
    grep -q 'INTO schema_versions' "$f" || continue
    v=$(basename "$f"); v=${v%%_*}
    grep -qxF "$v" <<<"$applied" || echo "$v  $(basename "$f")"
  done
}

mem_available_mb() { awk '/MemAvailable/ {print int($2/1024)}' /proc/meminfo; }

check_memory() {
  local m; m=$(mem_available_mb)
  [ "$m" -ge "$MIN_MEM_MB" ] || die "solo hay ${m} MB libres (mínimo ${MIN_MEM_MB}); el VPS es compartido y no tiene swap"
  echo "memoria libre: ${m} MB"
}

# Revisión de una imagen: su label, o si no tiene (imágenes armadas a mano), otro tag de la misma imagen.
image_rev() {
  local r id
  r=$(docker image inspect -f '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$1" 2>/dev/null) || { echo "-"; return; }
  [ -n "$r" ] && [ "$r" != "<no value>" ] && { echo "$r"; return; }
  id=$(docker image inspect -f '{{.Id}}' "$1")
  docker image ls --no-trunc --format '{{.ID}} {{.Tag}}' "${1%%:*}" | awk -v id="$id" '$1==id && $2!="current" && $2!="rollback" && $2!="rollforward" {print "tag " $2; exit}'
}

unpack() {
  local tar=$1 sha=$2 rel=$RELEASES/$2
  [[ "$sha" =~ ^[0-9a-f]{7,40}$ ]] || die "sha inválido: $sha"
  [ -f "$tar" ] || die "no existe $tar"
  if [ ! -d "$rel" ]; then
    mkdir -p "$rel.tmp" && tar -xf "$tar" -C "$rel.tmp" && echo "$sha" > "$rel.tmp/REVISION" && mv "$rel.tmp" "$rel"
  fi
  rm -f "$tar"
  echo "$rel"
}

gate_forwards() {
  local rel=$1 p
  p=$(pending_forwards "$rel")
  if [ -n "$p" ]; then
    printf 'forwards del release que la base no tiene:\n%s\n' "$p"
    return 1
  fi
  echo "forwards: la base tiene todos los del release"
}

build() {
  local t=$1 sha=$2 rel=$RELEASES/$2
  if docker image inspect "everprop-$t:$sha" >/dev/null 2>&1; then echo "everprop-$t:$sha ya existe, no se recompila"; return; fi
  check_memory
  say "compilando everprop-$t:$sha"
  local labels=(--label "org.opencontainers.image.revision=$sha" --label "everprop.deploy=vps")
  if [ "$t" = api ]; then
    nice -n 10 docker build "${labels[@]}" --target production -t "everprop-api:$sha" "$rel/everprop-api"
  else
    nice -n 10 docker build "${labels[@]}" -f "$KIT_DIR/panel.Dockerfile" \
      --build-arg "NEXT_PUBLIC_EVERPROP_API_URL=$PANEL_API_URL" \
      --build-arg NEXT_PUBLIC_EVERPROP_TENANT=bellomo \
      --build-arg NEXT_PUBLIC_DATA_MODE=api \
      -t "everprop-panel:$sha" "$rel/everprop-public"
  fi
}

# Pide /readyz o /healthz por el nginx de borde local, igual que lo ve un usuario.
wait_healthy() {
  local host=$1 path=$2 i
  for i in $(seq 1 40); do
    if curl -fsS -o /dev/null --max-time 5 --resolve "$host:443:127.0.0.1" "https://$host$path"; then echo "https://$host$path OK"; return 0; fi
    sleep 3
  done
  echo "https://$host$path no responde"; return 1
}

up() {
  if [ "$1" = api ]; then dc up -d --no-build --no-deps api worker; else dc up -d --no-build --no-deps panel; fi
}

verify() {
  if [ "$1" = api ]; then
    wait_healthy "$API_HOST" /readyz || return 1
    docker exec everprop-api php artisan everprop:schema:verify || return 1
    docker exec everprop-api php artisan everprop:production-check --connections --webpush || return 1
  else
    wait_healthy "$PANEL_HOST" /healthz || return 1
  fi
}

switch_to() {
  local t=$1 sha=$2
  docker tag "everprop-$t:current" "everprop-$t:rollback"
  docker tag "everprop-$t:$sha" "everprop-$t:current"
  say "activando $t ($sha; anterior: $(image_rev "everprop-$t:rollback"))"
  up "$t"
  if verify "$t"; then
    echo "$sha" > "$BASE/REVISION.$t"
    log_deploy deploy "$t" "$sha ok"
    return 0
  fi
  say "$t falló la verificación: vuelvo a la imagen anterior"
  docker tag "everprop-$t:rollback" "everprop-$t:current"
  up "$t"
  verify "$t" || echo "ATENCIÓN: la versión anterior tampoco pasa la verificación"
  log_deploy deploy "$t" "$sha FALLO-rollback"
  return 1
}

prune_releases() {
  ls -1dt "$RELEASES"/*/ 2>/dev/null | tail -n +"$((KEEP_RELEASES + 1))" | xargs -r rm -rf
}

cmd_plan() {
  local rel; rel=$(unpack "$1" "$2" | tail -1)
  say "plan $2 ($3)"
  for t in $(targets "$3"); do echo "$t: corre $(image_rev "everprop-$t:current") → pasaría a $2"; done
  [[ " $(targets "$3") " == *" api "* ]] && { gate_forwards "$rel" || true; }
  echo "memoria libre: $(mem_available_mb) MB (mínimo para compilar ${MIN_MEM_MB})"
  df -h / | awk 'NR==2 {print "disco libre: " $4}'
  [ -f "$BASE/compose.yaml" ] && ! cmp -s "$KIT_DIR/compose.yaml" "$BASE/compose.yaml" && echo "aviso: compose.yaml del VPS difiere del repo (no se toca)"
  true
}

cmd_deploy() {
  local sha=$2 rel t; rel=$(unpack "$1" "$2" | tail -1)
  local ts; ts=$(targets "$3")
  [[ " $ts " == *" api "* ]] && { gate_forwards "$rel" || die "aplicar esos forwards antes (con backup y autorización) y volver a correr"; }
  for t in $ts; do build "$t" "$sha"; done
  if [[ " $ts " == *" api "* ]]; then say "backup previo"; bash "$BASE/scripts/backup-mysql.sh"; fi
  for t in $ts; do switch_to "$t" "$sha" || die "deploy de $t falló; quedó la versión anterior"; done
  prune_releases
  say "listo: $ts en $sha"
}

cmd_rollback() {
  local t
  for t in $(targets "$1"); do
    docker image inspect "everprop-$t:rollback" >/dev/null 2>&1 || die "no hay everprop-$t:rollback"
    local cur; cur=$(image_rev "everprop-$t:current")
    docker tag "everprop-$t:current" "everprop-$t:rollforward"
    docker tag "everprop-$t:rollback" "everprop-$t:current"
    say "rollback $t: $cur → $(image_rev "everprop-$t:current")"
    up "$t"; verify "$t" || echo "ATENCIÓN: $t no pasa la verificación después del rollback"
    log_deploy rollback "$t" "$cur"
  done
}

cmd_status() {
  local t
  for t in api panel; do
    printf '%-6s current=%s rollback=%s\n' "$t" "$(image_rev "everprop-$t:current")" "$(image_rev "everprop-$t:rollback")"
  done
  docker ps --filter name=everprop --format '{{.Names}}\t{{.Status}}'
  echo "últimos forwards: $(mysql_q 'SELECT version FROM schema_versions ORDER BY version DESC LIMIT 3' | tr '\n' ' ')"
  [ -f "$BASE/deploys.log" ] && tail -5 "$BASE/deploys.log"
  true
}

case "${1:-}" in
  plan)     [ $# -eq 4 ] || die "uso: plan <code.tar> <sha> <api|panel|all>"; targets "$4" >/dev/null; cmd_plan "$2" "$3" "$4" ;;
  deploy)   [ $# -eq 4 ] || die "uso: deploy <code.tar> <sha> <api|panel|all>"; targets "$4" >/dev/null; cmd_deploy "$2" "$3" "$4" ;;
  rollback) [ $# -eq 2 ] || die "uso: rollback <api|panel|all>"; targets "$2" >/dev/null; cmd_rollback "$2" ;;
  status)   cmd_status ;;
  *) die "uso: remote-deploy.sh plan|deploy|rollback|status ..." ;;
esac
