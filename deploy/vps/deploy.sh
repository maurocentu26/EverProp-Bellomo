#!/usr/bin/env bash
# EVP-300: despliega EverProp en el VPS Hostinger desde Linux/macOS. Ver deploy/vps/README.md.
#   VPS=everprop-vps bash deploy/vps/deploy.sh plan all [origin/main]
#   bash deploy/vps/deploy.sh deploy api origin/main
#   bash deploy/vps/deploy.sh rollback panel
#   bash deploy/vps/deploy.sh status
set -euo pipefail
ACTION="${1:?plan|deploy|rollback|status}"; TARGET="${2:-all}"; REF="${3:-origin/main}"
DEPLOY_ENV="${DEPLOY_ENV:-production}"
VPS="${VPS:-everprop-vps}"; WORK="/tmp/everprop-deploy-${DEPLOY_ENV}"
ROOT="$(git rev-parse --show-toplevel)"; TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

git -C "$ROOT" archive -o "$TMP/kit.tar" HEAD deploy/vps
ssh -o BatchMode=yes "$VPS" "rm -rf $WORK && mkdir -p $WORK"
scp -q "$TMP/kit.tar" "$VPS:$WORK/kit.tar"
case "$ACTION" in
  plan|deploy)
    git -C "$ROOT" fetch -q origin
    SHA="$(git -C "$ROOT" rev-parse --short=7 "$REF^{commit}")"; echo "código: $REF = $SHA"
    git -C "$ROOT" archive -o "$TMP/code.tar" "$SHA" everprop-api everprop-public
    scp -q "$TMP/code.tar" "$VPS:$WORK/code-$SHA.tar"
    ARGS="$ACTION $WORK/code-$SHA.tar $SHA $TARGET" ;;
  rollback) ARGS="rollback $TARGET" ;;
  status) ARGS=status ;;
  *) echo "acción inválida: $ACTION" >&2; exit 1 ;;
esac
# Desacoplado de la sesión SSH (setsid): si se corta la conexión, el deploy termina igual. Se sigue el log.
ssh -o BatchMode=yes "$VPS" "cd $WORK && tar -xf kit.tar && (sudo setsid env DEPLOY_ENV='$DEPLOY_ENV' bash -c 'bash deploy/vps/remote-deploy.sh $ARGS; echo EXIT=\$?' > run.log 2>&1 < /dev/null & echo \$! > run.pid)"
ssh -o BatchMode=yes "$VPS" "cd $WORK && tail -n +1 -f --pid=\$(cat run.pid) run.log && grep -qx EXIT=0 run.log"
