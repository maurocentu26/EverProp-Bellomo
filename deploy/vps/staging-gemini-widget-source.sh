#!/usr/bin/env bash
set -euo pipefail

die() { printf 'ERROR [staging QA source]: %s\n' "$*" >&2; exit 1; }
[[ $# -ge 3 && $2 =~ ^[0-9a-f]{40}$ ]] || die 'se requiere acción, SHA completo y pack'
revision=$2
pack=$3
paths=(everprop-api/tests/e2e evals/cases .gitattributes .gitignore everprop-api/.gitattributes everprop-api/.gitignore)
export LC_ALL=C GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=

case $1 in
    pack)
        [[ $# -eq 3 ]] || die 'argumentos inválidos para empaquetar'
        {
            git rev-list --max-count=1 --objects --filter=blob:none --no-object-names "$revision"
            git ls-tree -r "$revision" -- "${paths[@]}" | awk '$2=="blob" {print $3}'
            # Git fsck also checks attribute and control files in tracked directories outside the checkout.
            git ls-tree -r "$revision" | awk '$2=="blob" && $0~/[\/\t]\.git(attributes|ignore|modules)$/ {print $3}'
        } | sort -u | git pack-objects --stdout > "$pack"
        ;;
    checkout)
        [[ $# -eq 4 && -f $pack && ! -L $pack && ! -e $4 && ! -L $4 ]] || die 'pack o destino inválido'
        checkout=$4
        git init --quiet "$checkout"
        printf '%s\n' "$revision" > "$checkout/.git/shallow"
        git -C "$checkout" index-pack --stdin --promisor --fsck-objects < "$pack" >/dev/null
        git -C "$checkout" config core.repositoryformatversion 1
        git -C "$checkout" config extensions.partialClone staging-source
        patterns=()
        for path in "${paths[@]}"; do patterns+=("/$path"); done
        git -C "$checkout" sparse-checkout set --no-cone "${patterns[@]}"
        git -C "$checkout" checkout --quiet --detach "$revision"
        actual=$(git -C "$checkout" rev-parse HEAD)
        changes=$(git -C "$checkout" status --porcelain)
        [[ $actual == "$revision" && -z $changes ]] || die 'el código no corresponde al SHA acreditado'
        ;;
    *) die 'acción no admitida' ;;
esac
