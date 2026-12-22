#!/usr/bin/env bash

qa_case_marker() {
    if [[ $1 == WIDGET-01 ]]; then
        printf 'paid-attempt-%s\n' "$2"
    else
        printf 'case-attempt-%s-%s\n' "$1" "$2"
    fi
}

qa_widget_selection() {
    local selector=$1 revision=$2 csv checksum
    qa_batch=false
    case "$selector" in
        FAIL-011|FAIL-020|WIDGET-01|WIDGET-02)
            qa_cases=("$selector")
            qa_marker=$(qa_case_marker "$selector" "$revision")
            ;;
        batch:*)
            csv=${selector#batch:}
            [[ $csv =~ ^[A-Z]+-[0-9]+(,[A-Z]+-[0-9]+){0,5}$ ]] || return 1
            [[ ! $csv =~ (^|,)(FAIL-011|FAIL-020)(,|$) ]] || return 1
            IFS=, read -r -a qa_cases <<< "$csv"
            checksum=$(printf '%s\n' "${qa_cases[@]}" | LC_ALL=C sort | sha256sum)
            qa_marker="batch-attempt-${checksum%% *}-$revision"
            qa_batch=true
            ;;
        *) return 1 ;;
    esac
}

qa_case_reserved() {
    local root=$1 revision=$2 case_id=$3 directory marker attempt
    for directory in "$root" "$root/$revision"; do
        marker="$directory/$(qa_case_marker "$case_id" "$revision")"
        [[ ! -e $marker && ! -L $marker ]] || return 0
        for marker in "$directory"/batch-attempt-*-"$revision"; do
            [[ -e $marker || -L $marker ]] || continue
            [[ -f $marker && ! -L $marker && -O $marker ]] || return 0
            attempt=$(cat "$marker") || return 0
            [[ $attempt == "$directory"/attempt.* && ${attempt#"$directory"/} =~ ^attempt\.[A-Za-z0-9]{8}$ &&
                -d $attempt && ! -L $attempt && -O $attempt ]] || return 0
            [[ -f $attempt/selected-cases && ! -L $attempt/selected-cases && -O $attempt/selected-cases ]] || return 0
            if grep -Fxq -- "$case_id" "$attempt/selected-cases"; then
                if [[ -f $attempt/unstarted-cases && ! -L $attempt/unstarted-cases && -O $attempt/unstarted-cases ]] &&
                    grep -Fxq -- "$case_id" "$attempt/unstarted-cases"; then
                    continue
                fi
                return 0
            fi
        done
    done
    return 1
}
