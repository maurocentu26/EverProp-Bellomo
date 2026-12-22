#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [QA source reuse]: %s\n' "$*" >&2; exit 1; }
[[ ${DEPLOY_ENV:-} == staging && $# == 3 && $1 =~ ^[a-f0-9]{40}$ && $2 =~ ^[a-f0-9]{40}$ ]] ||
    die 'se requiere staging, dos revisiones completas y la ruta del archivo'
base=$1 revision=$2 archive=$3
[[ $revision == "$(git rev-parse HEAD)" && $base != "$revision" ]] ||
    die 'la candidata debe ser el checkout exacto y distinta de la base'
git merge-base --is-ancestor "$base" "$revision" || die 'la base debe ser un ancestro de la candidata'

runtime=everprop-api/app/Domain/AgentRuntime
files=("$runtime/Coordinator/AgentCoordinator.php" "$runtime/Coordinator/OutputGuard.php" "$runtime/Tools/ToolGateway.php")
# A change to the frontend, dependencies, helpers or evaluation fixtures requires a full release.
git diff --quiet --no-ext-diff "$base" "$revision" -- everprop-api everprop-public deploy/vps/panel.Dockerfile \
    ":(exclude)${files[0]}" ":(exclude)${files[1]}" ":(exclude)${files[2]}" \
    ':(exclude)everprop-api/tests/Feature/AgentRuntime/AgentTurnTest.php' \
    ':(exclude)everprop-api/tests/Unit/AgentRuntime/OutputGuardTest.php' ||
    die 'el árbol contiene cambios que requieren un release completo'

panel_recipe() {
    git show "$1:.github/workflows/deploy-vps.yml" | awk '
        /- name: Compilar imagen Panel en GitHub Actions/ { panel = 1 }
        panel && /^[[:space:]]+uses:/ { body = 1 }
        body && /^[[:space:]]+- name:/ { body = 0; panel = 0 }
        body || /^[[:space:]]+(PANEL_API_URL|WIDGET_FRAME_ANCESTORS)=/ { print }
    '
}
previous_recipe=$(panel_recipe "$base")
[[ $previous_recipe == *'PANEL_QA_BUILD='* && $previous_recipe == "$(panel_recipe "$revision")" ]] ||
    die 'cambió la configuración de compilación del panel'

for file in "${files[@]}"; do
    for commit in "$base" "$revision"; do
        [[ $(git ls-tree "$commit" -- "$file") == "100644 blob "* ]] ||
            die "se requiere un PHP regular en ambas revisiones: $file"
    done
done
git archive --format=tar -o "$archive" "$revision" -- "${files[@]}"
[[ $(stat -c %s -- "$archive") -le 1048576 ]] || die 'el parche supera el límite de 1 MiB'
