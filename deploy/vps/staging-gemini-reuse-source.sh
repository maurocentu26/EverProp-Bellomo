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
knowledge="$runtime/Knowledge/KnowledgeService.php"
if ! git diff --quiet --no-ext-diff "$base" "$revision" -- "$knowledge"; then
    case "$(git show "$revision:$knowledge" | sha256sum | cut -d ' ' -f 1)" in
        3bf50d30323d9e39a0fd193628ce937e60e5914795c77f84328f9f53505b5953|8dc9f61b1e50e59a277c2fbc6c052641b05ccab35d3b5e907f98e2a9c3291028) ;;
        *) die 'el servicio de conocimiento difiere de las revisiones de expensas aprobadas para QA' ;;
    esac
    files+=("$knowledge")
fi
# QA tests are excluded from the API build. The workflow ships the exact worker and probe separately.
api_ignore=$(git show "$base:everprop-api/.dockerignore") || die 'falta la exclusión de tests de la imagen base'
grep -Fqx 'tests' <<< "$api_ignore" && ! grep -qE '^[[:space:]]*!' <<< "$(grep -Fvx '!.env.example' <<< "$api_ignore")" ||
    die 'la imagen base no acredita la exclusión de tests'
if git cat-file -e "$base:everprop-api/Dockerfile.dockerignore" 2>/dev/null; then
    die 'la imagen base tiene reglas de exclusión específicas del Dockerfile'
fi
# Changed application paths still require a full release unless included in the verified patch.
allowed=()
for file in "${files[@]}"; do allowed+=(":(exclude,top,literal)$file"); done
git diff --quiet --no-ext-diff "$base" "$revision" -- everprop-api everprop-public deploy/vps/panel.Dockerfile \
    "${allowed[@]}" \
    ':(exclude)everprop-api/tests' ||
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
