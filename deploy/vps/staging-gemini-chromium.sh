# shellcheck shell=bash

# Shared browser configuration for the HTTPS check and widget run.
configure_staging_qa_chromium() {
    local browser_kit=$1 network=$2 certificate=$3 cached_only=${4:-false} digest image_identity
    digest=$(sha256sum "$browser_kit/staging-gemini-browser.Dockerfile")
    digest=${digest%% *}
    qa_browser_image="everprop-staging-e2e-browser:${digest:0:16}"
    if ! docker_local image inspect "$qa_browser_image" >/dev/null 2>&1; then
        [[ $cached_only != true ]] || die 'no está cargada la imagen del navegador que aprobó el chequeo de capacidad'
        timeout 300s docker --host unix:///var/run/docker.sock build \
            --label "everprop.qa.browser.dockerfile=$digest" -t "$qa_browser_image" - \
            < "$browser_kit/staging-gemini-browser.Dockerfile"
    fi
    image_identity=$(docker_local image inspect --format '{{.Id}}|{{index .Config.Labels "everprop.qa.browser.dockerfile"}}|{{.Config.User}}' "$qa_browser_image") ||
        die 'no se pudo acreditar la imagen del navegador de QA'
    qa_browser_image_id=${image_identity%%|*}
    [[ $qa_browser_image_id =~ ^sha256:[a-f0-9]{64}$ && $image_identity == "$qa_browser_image_id|$digest|node" ]] ||
        die 'la imagen del navegador no coincide con la configuración de QA'

    qa_browser_options=(--rm --init --pull never --network "$network" --read-only --cap-drop ALL
        --security-opt no-new-privileges --memory 448m --pids-limit 160 --shm-size 128m
        --tmpfs /tmp:rw,nosuid,nodev,mode=1777
        --tmpfs /home/node:rw,nosuid,nodev,noexec,uid=1000,gid=1000,mode=0700
        --mount "type=bind,source=$certificate,target=/qa/ca.pem,readonly")
    qa_browser_entry='
        db="$HOME/.pki/nssdb"
        mkdir -p "$db"
        certutil -N --empty-password -d "sql:$db"
        certutil -A -d "sql:$db" -n "EverProp QA" -t "C,," -i /qa/ca.pem
        # Chromium uses NSS. Playwright APIRequestContext uses the trust store in Node.
        export NODE_EXTRA_CA_CERTS=/qa/ca.pem
        if [ -r /qa/fixture-ca.pem ]; then
            certutil -A -d "sql:$db" -n "EverProp QA fixture" -t "C,," -i /qa/fixture-ca.pem
        fi
        exec "$@"
    '
}
