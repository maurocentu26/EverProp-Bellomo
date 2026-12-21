#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA ingress]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && $# -eq 0 ]] || die 'se requiere DEPLOY_ENV=staging, sin argumentos'
kit=$(cd "$(dirname "$0")" && pwd)
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
project=everprop-staging-e2e-runtime
web_network=everprop-staging-e2e-web
ingress_dir="$state/ingress"

[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] || die 'se requiere el directorio privado de QA'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$web_network") == "true|$project" ]] || die 'la red privada del runtime no está disponible'

for service in api panel; do
    info=$(docker_local inspect --type container --format '{{.State.Health.Status}}|{{index .Config.Labels "com.docker.compose.project"}}|{{if index .NetworkSettings.Networks "everprop-staging-e2e-web"}}true{{else}}false{{end}}|{{len .HostConfig.PortBindings}}' "$project-$service-1") ||
        die "no se encontró el servicio privado $service"
    IFS='|' read -r health owner network ports <<< "$info"
    [[ $health == healthy && $owner == "$project" && $network == true && $ports == 0 ]] || die "el servicio $service no está listo en la red privada"
done

mkdir -p -m 0700 -- "$ingress_dir"
[[ ! -L $ingress_dir && -O $ingress_dir && $(stat -c %a -- "$ingress_dir") == 700 ]] || die 'el directorio TLS de QA debe ser privado'
certs=""
compose_attempted=false
verified=false
cleanup() {
    if [[ -n $certs ]]; then rm -rf -- "$certs"; fi
    if [[ $compose_attempted == true && $verified != true ]]; then compose stop >/dev/null 2>&1 || true; fi
}
trap cleanup EXIT
for file in ca.pem server.pem server-key.pem; do
    [[ ! -L $ingress_dir/$file ]] || die 'se encontró un enlace en la configuración TLS de QA'
done
if [[ ! -f $ingress_dir/ca.pem && ! -f $ingress_dir/server.pem && ! -f $ingress_dir/server-key.pem ]]; then
    certs=$(mktemp -d "$ingress_dir/.tls.XXXXXXXX")
    openssl req -x509 -newkey rsa:2048 -nodes -days 14 -sha256 -subj '/CN=EverProp Staging QA Local CA' \
        -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' \
        -keyout "$certs/ca.key" -out "$certs/ca.pem" > /dev/null 2>&1
    openssl req -new -newkey rsa:2048 -nodes -subj '/CN=staging.everprop.app' \
        -keyout "$certs/server-key.pem" -out "$certs/server.csr" > /dev/null 2>&1
    cat > "$certs/server.ext" <<'EXT'
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=DNS:staging.everprop.app,DNS:api-staging.everprop.app
EXT
    openssl x509 -req -days 14 -sha256 -in "$certs/server.csr" -CA "$certs/ca.pem" -CAkey "$certs/ca.key" \
        -CAcreateserial -extfile "$certs/server.ext" -out "$certs/server.pem" > /dev/null 2>&1
    # The container reads individual bind-mounted files. The host directory remains mode 0700.
    install -m 0644 -- "$certs/ca.pem" "$certs/server.pem" "$certs/server-key.pem" "$ingress_dir/"
fi
for file in ca.pem server.pem server-key.pem; do
    [[ -f $ingress_dir/$file && -O $ingress_dir/$file ]] || die 'el conjunto TLS de QA está incompleto'
done
openssl verify -CAfile "$ingress_dir/ca.pem" "$ingress_dir/server.pem" >/dev/null || die 'el certificado privado de QA no es válido'

compose_file="$ingress_dir/staging-gemini-ingress.compose.yaml"
install -m 0600 -- "$kit/staging-gemini-ingress.compose.yaml" "$compose_file"
install -m 0644 -- "$kit/staging-gemini-ingress.conf" "$ingress_dir/nginx.conf"
export E2E_GEMINI_INGRESS_CONFIG
E2E_GEMINI_INGRESS_CONFIG=$(sha256sum "$ingress_dir/nginx.conf" "$ingress_dir/server.pem" | sha256sum | cut -d' ' -f1)
compose() { docker_local compose -f "$compose_file" "$@"; }
compose_attempted=true
compose up -d --pull missing --wait --wait-timeout 60
gateway=$(compose ps -q ingress)
[[ $(docker_local inspect --type container --format '{{len .HostConfig.PortBindings}}|{{len .NetworkSettings.Networks}}' "$gateway") == '0|1' ]] ||
    die 'el ingreso de QA no está limitado a la red privada'

smoke_image=$(docker_local inspect --type container --format '{{.Image}}' "$project-api-1")
for endpoint in https://staging.everprop.app/login https://api-staging.everprop.app/readyz; do
    status=$(docker_local run --rm --pull never --network "$web_network" --read-only --cap-drop ALL \
        --volume "$ingress_dir/ca.pem:/qa/ca.pem:ro" --entrypoint curl "$smoke_image" \
        -fsS --max-time 12 --cacert /qa/ca.pem --output /dev/null --write-out '%{http_code}' "$endpoint") ||
        die "falló la conexión privada a $endpoint"
    [[ $status == 200 ]] || die "respuesta inesperada en $endpoint"
done
verified=true
printf 'staging-qa-ingress ready panel_https=200 api_https=200 network=%s published_ports=0\n' "$web_network"
