#!/usr/bin/env bash
# EVP-300 / EVP-324: despliegue de EverProp en el VPS Hostinger (producción /opt/everprop y staging /opt/everprop-staging).
# Corre en el VPS como root; lo invocan deploy.ps1, deploy.sh o GitHub Actions (.github/workflows/deploy-vps.yml).
#
#   DEPLOY_ENV=production|staging remote-deploy.sh plan     <code.tar> <sha> <api|panel|all>
#   DEPLOY_ENV=production|staging remote-deploy.sh deploy   <code.tar> <sha> <api|panel|all>
#   DEPLOY_ENV=production|staging remote-deploy.sh rollback <api|panel|all>
#   DEPLOY_ENV=production|staging remote-deploy.sh status
#
# Nunca aplica forwards ni enciende el scheduler. Si el release trae forwards que la base no tiene, el deploy
# de la API se frena: se aplican aparte, con autorización y backup, y se vuelve a correr.
set -euo pipefail

DEPLOY_ENV=${DEPLOY_ENV:-production}
case "$DEPLOY_ENV" in
  production)
    BASE=${BASE:-/opt/everprop}
    IMAGE_PREFIX=${IMAGE_PREFIX:-everprop}
    MYSQL_CONTAINER=${MYSQL_CONTAINER:-everprop-mysql}
    API_CONTAINER=${API_CONTAINER:-everprop-api}
    PANEL_CONTAINER=${PANEL_CONTAINER:-everprop-panel}
    PANEL_API_URL=${PANEL_API_URL:-https://api.everprop.app}
    API_HOST=${API_HOST:-api.everprop.app}
    PANEL_HOST=${PANEL_HOST:-everprop.app}
    HEALTHCHECK_MODE=${HEALTHCHECK_MODE:-edge}
    REQUIRE_BACKUP=${REQUIRE_BACKUP:-1}
    ;;
  staging)
    BASE=${BASE:-/opt/everprop-staging}
    IMAGE_PREFIX=${IMAGE_PREFIX:-everprop-staging}
    MYSQL_CONTAINER=${MYSQL_CONTAINER:-everprop-staging-mysql}
    API_CONTAINER=${API_CONTAINER:-everprop-staging-api}
    PANEL_CONTAINER=${PANEL_CONTAINER:-everprop-staging-panel}
    PANEL_API_URL=${PANEL_API_URL:-https://api-staging.everprop.app}
    API_HOST=${API_HOST:-api-staging.everprop.app}
    PANEL_HOST=${PANEL_HOST:-staging.everprop.app}
    HEALTHCHECK_MODE=${HEALTHCHECK_MODE:-internal}
    REQUIRE_BACKUP=${REQUIRE_BACKUP:-0}
    ;;
  *)
    printf '\nERROR: DEPLOY_ENV inválido: %s (production|staging)\n' "$DEPLOY_ENV" >&2
    exit 1
    ;;
esac

RELEASES=$BASE/releases
KIT_DIR="$(cd "$(dirname "$0")" && pwd)"
MIN_MEM_MB=${MIN_MEM_MB:-1500}
KEEP_RELEASES=${KEEP_RELEASES:-3}
SKIP_BUILD=${SKIP_BUILD:-0}

say() { printf '\n== [%s] %s\n' "$DEPLOY_ENV" "$*"; }
die() { printf '\nERROR [%s]: %s\n' "$DEPLOY_ENV" "$*" >&2; exit 1; }
dc() { docker compose --project-directory "$BASE" --profile backend "$@"; }
log_deploy() { printf '%s %s %s %s\n' "$(date -u +%FT%TZ)" "$1" "$2" "$3" >> "$BASE/deploys.log"; }

[ "$(id -u)" = 0 ] || die "correr con sudo"
[ -d "$BASE" ] || die "no existe el directorio base $BASE"
cd "$BASE"
exec 9>"$BASE/.deploy.lock"
flock -n 9 || die "hay otro deploy en curso en $BASE"

targets() { case "$1" in api) echo api ;; panel) echo panel ;; all) echo "api panel" ;; *) die "destino inválido: $1 (api|panel|all)" ;; esac; }

mysql_q() {
  docker exec "$MYSQL_CONTAINER" sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N -B "$MYSQL_DATABASE" -e "$0"' "$1"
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
  mkdir -p "$RELEASES"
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
  local t=$1 sha=$2 rel=$RELEASES/$2 img="${IMAGE_PREFIX}-${t}:${sha}"
  if docker image inspect "$img" >/dev/null 2>&1; then echo "$img ya existe (precompilada), no se recompila"; return; fi
  [ "$SKIP_BUILD" != "1" ] || die "SKIP_BUILD=1 pero falta la imagen precompilada $img"
  check_memory
  say "compilando $img"
  local labels=(--label "org.opencontainers.image.revision=$sha" --label "everprop.deploy=vps")
  if [ "$t" = api ]; then
    nice -n 10 docker build "${labels[@]}" --target production -t "$img" "$rel/everprop-api"
  else
    nice -n 10 docker build "${labels[@]}" -f "$KIT_DIR/panel.Dockerfile" \
      --build-arg "NEXT_PUBLIC_EVERPROP_API_URL=$PANEL_API_URL" \
      --build-arg NEXT_PUBLIC_EVERPROP_TENANT=bellomo \
      --build-arg NEXT_PUBLIC_DATA_MODE=api \
      -t "$img" "$rel/everprop-public"
  fi
}

# Pide /readyz o /healthz por el nginx de borde local (producción) o directo al contenedor (staging con Basic Auth).
wait_healthy_edge() {
  local host=$1 path=$2 i
  for i in $(seq 1 40); do
    if curl -fsS -o /dev/null --max-time 5 --resolve "$host:443:127.0.0.1" "https://$host$path"; then echo "https://$host$path OK"; return 0; fi
    sleep 3
  done
  echo "https://$host$path no responde"; return 1
}

wait_healthy_internal_api() {
  local i
  for i in $(seq 1 40); do
    if docker exec "$API_CONTAINER" curl -fsS -o /dev/null --max-time 5 -H "Host: $API_HOST" http://127.0.0.1:8080/readyz; then
      echo "$API_CONTAINER /readyz OK"; return 0
    fi
    sleep 3
  done
  echo "$API_CONTAINER /readyz no responde"; return 1
}

wait_healthy_internal_panel() {
  local i
  for i in $(seq 1 40); do
    # En staging /healthz reenvía por rewrite de Next.js a api-staging (protegido por Basic Auth -> 401); /login es ruta local 200.
    if docker exec "$PANEL_CONTAINER" node -e 'fetch("http://127.0.0.1:3000/login",{signal:AbortSignal.timeout(5000)}).then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))'; then
      echo "$PANEL_CONTAINER /login OK"; return 0
    fi
    sleep 3
  done
  echo "$PANEL_CONTAINER /login no responde"; return 1
}

up() {
  if [ "$1" = api ]; then dc up -d --no-build --no-deps api worker; else dc up -d --no-build --no-deps panel; fi
}

verify() {
  if [ "$1" = api ]; then
    if [ "$HEALTHCHECK_MODE" = internal ]; then wait_healthy_internal_api || return 1; else wait_healthy_edge "$API_HOST" /readyz || return 1; fi
    docker exec "$API_CONTAINER" php artisan everprop:schema:verify || return 1
    docker exec "$API_CONTAINER" php artisan everprop:production-check --connections --webpush || return 1
  else
    if [ "$HEALTHCHECK_MODE" = internal ]; then wait_healthy_internal_panel || return 1; else wait_healthy_edge "$PANEL_HOST" /healthz || return 1; fi
  fi
}

switch_to() {
  local t=$1 sha=$2 cur="${IMAGE_PREFIX}-${t}:current" rb="${IMAGE_PREFIX}-${t}:rollback" next="${IMAGE_PREFIX}-${t}:${sha}"
  if docker image inspect "$cur" >/dev/null 2>&1; then
    docker tag "$cur" "$rb"
  fi
  docker tag "$next" "$cur"
  say "activando $t ($sha; anterior: $(image_rev "$rb"))"
  up "$t"
  if verify "$t"; then
    echo "$sha" > "$BASE/REVISION.$t"
    log_deploy deploy "$t" "$sha ok"
    return 0
  fi
  say "$t falló la verificación: vuelvo a la imagen anterior"
  if docker image inspect "$rb" >/dev/null 2>&1; then
    docker tag "$rb" "$cur"
    up "$t"
    verify "$t" || echo "ATENCIÓN: la versión anterior tampoco pasa la verificación"
  fi
  log_deploy deploy "$t" "$sha FALLO-rollback"
  return 1
}

staging_group_matches() {
  local api_image=$1 panel_image=$2 service identity image
  for service in "$API_CONTAINER" "${IMAGE_PREFIX}-worker" "$PANEL_CONTAINER"; do
    image=$api_image
    if [[ $service == "$PANEL_CONTAINER" ]]; then image=$panel_image; fi
    identity=$(docker inspect --type container --format '{{.State.Running}}|{{.Image}}' "$service") || return 1
    [[ $identity == "true|$image" ]] || return 1
  done
}

switch_staging_group() {
  local sha=$1 api="${IMAGE_PREFIX}-api" panel="${IMAGE_PREFIX}-panel" t
  local previous_api previous_panel next_api next_panel previous_api_rev previous_panel_rev previous_api_rollback previous_panel_rollback
  local metadata_started=false recovered=true
  previous_api=$(docker image ls --no-trunc --format '{{.ID}}' "$api:current") || return 1
  previous_panel=$(docker image ls --no-trunc --format '{{.ID}}' "$panel:current") || return 1
  # Initial setup still uses the individual service path when a previous group does not exist.
  if [[ -z $previous_api || -z $previous_panel ]]; then
    for t in api panel; do switch_to "$t" "$sha" || return 1; done
    return 0
  fi
  next_api=$(docker image inspect --format '{{.Id}}' "$api:$sha") || return 1
  next_panel=$(docker image inspect --format '{{.Id}}' "$panel:$sha") || return 1
  staging_group_matches "$previous_api" "$previous_panel" || { say 'la revisión anterior de staging no coincide con los contenedores activos'; return 1; }
  previous_api_rev=$(image_rev "$api:current") || return 1
  previous_panel_rev=$(image_rev "$panel:current") || return 1
  previous_api_rollback=$(docker image ls --no-trunc --format '{{.ID}}' "$api:rollback") || return 1
  previous_panel_rollback=$(docker image ls --no-trunc --format '{{.ID}}' "$panel:rollback") || return 1
  if [[ -f $BASE/REVISION.api ]]; then previous_api_rev=$(<"$BASE/REVISION.api") || return 1; fi
  if [[ -f $BASE/REVISION.panel ]]; then previous_panel_rev=$(<"$BASE/REVISION.panel") || return 1; fi

  say "activando API, worker y panel de staging ($sha)"
  if docker tag "$previous_api" "$api:rollback" && docker tag "$previous_panel" "$panel:rollback" &&
     docker tag "$next_api" "$api:current" && docker tag "$next_panel" "$panel:current" &&
     dc up -d --no-build --no-deps api worker panel && staging_group_matches "$next_api" "$next_panel" &&
     verify api && verify panel; then
    metadata_started=true
    if printf '%s\n' "$sha" > "$BASE/REVISION.api" && printf '%s\n' "$sha" > "$BASE/REVISION.panel" &&
       log_deploy deploy all "$sha ok"; then return 0; fi
  fi

  say 'falló el despliegue de staging: restaurando API, worker y panel'
  docker tag "$previous_api" "$api:current" && up api && verify api || recovered=false
  docker tag "$previous_panel" "$panel:current" && up panel && verify panel || recovered=false
  staging_group_matches "$previous_api" "$previous_panel" || recovered=false
  if [[ $metadata_started == true ]]; then
    printf '%s\n' "$previous_api_rev" > "$BASE/REVISION.api" || recovered=false
    printf '%s\n' "$previous_panel_rev" > "$BASE/REVISION.panel" || recovered=false
  fi
  if [[ $recovered == true ]]; then
    if [[ -n $previous_api_rollback ]]; then docker tag "$previous_api_rollback" "$api:rollback" || recovered=false; fi
    if [[ -n $previous_panel_rollback ]]; then docker tag "$previous_panel_rollback" "$panel:rollback" || recovered=false; fi
  fi
  if [[ $recovered == true ]]; then
    say 'API, worker y panel anteriores verificados'
    log_deploy deploy all "$sha FALLO-rollback"
  else
    say 'ATENCIÓN: no se pudo verificar la recuperación conjunta de staging'
    log_deploy deploy all "$sha FALLO-recuperacion-incompleta"
  fi
  return 1
}

prune_releases() {
  ls -1dt "$RELEASES"/*/ 2>/dev/null | tail -n +"$((KEEP_RELEASES + 1))" | xargs -r rm -rf
}

run_backup() {
  if [ -f "$BASE/scripts/backup-mysql.sh" ]; then
    say "backup previo"
    bash "$BASE/scripts/backup-mysql.sh"
  elif [ "$REQUIRE_BACKUP" = "1" ]; then
    die "falta $BASE/scripts/backup-mysql.sh en $DEPLOY_ENV"
  else
    echo "backup: omitido en $DEPLOY_ENV (no existe $BASE/scripts/backup-mysql.sh)"
  fi
}

cmd_plan() {
  local rel; rel=$(unpack "$1" "$2" | tail -1)
  say "plan $2 ($3)"
  for t in $(targets "$3"); do echo "$t: corre $(image_rev "${IMAGE_PREFIX}-$t:current") → pasaría a $2"; done
  [[ " $(targets "$3") " == *" api "* ]] && { gate_forwards "$rel" || true; }
  echo "memoria libre: $(mem_available_mb) MB (mínimo para compilar en VPS ${MIN_MEM_MB})"
  df -h / | awk 'NR==2 {print "disco libre: " $4}'
  [ "$DEPLOY_ENV" = production ] && [ -f "$BASE/compose.yaml" ] && ! cmp -s "$KIT_DIR/compose.yaml" "$BASE/compose.yaml" && echo "aviso: compose.yaml del VPS difiere del repo (no se toca)"
  true
}

cmd_deploy() {
  local sha=$2 rel t; rel=$(unpack "$1" "$2" | tail -1)
  local ts; ts=$(targets "$3")
  [[ " $ts " == *" api "* ]] && { gate_forwards "$rel" || die "aplicar esos forwards antes (con backup y autorización) y volver a correr"; }
  for t in $ts; do build "$t" "$sha"; done
  if [[ " $ts " == *" api "* ]]; then run_backup; fi
  if [[ $DEPLOY_ENV == staging && $3 == all ]]; then
    switch_staging_group "$sha" || die 'falló el despliegue conjunto de staging'
  else
    for t in $ts; do switch_to "$t" "$sha" || die "deploy de $t falló; quedó la versión anterior"; done
  fi
  prune_releases
  say "listo: $ts en $sha"
}

cmd_rollback() {
  local t
  for t in $(targets "$1"); do
    local cur="${IMAGE_PREFIX}-${t}:current" rb="${IMAGE_PREFIX}-${t}:rollback" rf="${IMAGE_PREFIX}-${t}:rollforward"
    docker image inspect "$rb" >/dev/null 2>&1 || die "no hay $rb"
    local prev; prev=$(image_rev "$cur")
    docker tag "$cur" "$rf"
    docker tag "$rb" "$cur"
    say "rollback $t: $prev → $(image_rev "$cur")"
    up "$t"; verify "$t" || echo "ATENCIÓN: $t no pasa la verificación después del rollback"
    log_deploy rollback "$t" "$prev"
  done
}

cmd_status() {
  local t
  for t in api panel; do
    printf '%-6s current=%s rollback=%s\n' "$t" "$(image_rev "${IMAGE_PREFIX}-$t:current")" "$(image_rev "${IMAGE_PREFIX}-$t:rollback")"
  done
  docker ps --filter "name=${IMAGE_PREFIX}-" --format '{{.Names}}\t{{.Status}}'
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
