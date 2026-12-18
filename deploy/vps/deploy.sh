#!/usr/bin/env bash
# EVP-300: despliega EverProp en el VPS Hostinger desde Linux/macOS. Ver deploy/vps/README.md.
#   VPS=everprop-vps bash deploy/vps/deploy.sh plan all [origin/main]
#   bash deploy/vps/deploy.sh deploy api origin/main
#   bash deploy/vps/deploy.sh rollback panel
#   bash deploy/vps/deploy.sh status
set -euo pipefail
ACTION="${1:?plan|deploy|rollback|status}"; TARGET="${2:-all}"; REF="${3:-origin/main}"
VPS="${VPS:-everprop-vps}"; WORK=/tmp/everprop-deploy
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
ssh -o BatchMode=yes "$VPS" "cd $WORK && tar -xf kit.tar && sudo bash deploy/vps/remote-deploy.sh $ARGS < /dev/null"
