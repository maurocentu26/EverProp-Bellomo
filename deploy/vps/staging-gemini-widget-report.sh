#!/usr/bin/env bash
set -euo pipefail
umask 077
shopt -s nullglob

die() { printf 'ERROR [staging QA report]: %s\n' "$*" >&2; exit 1; }

[[ ${DEPLOY_ENV:-} == staging && ( $# -eq 2 || $# -eq 3 ) && $1 =~ ^[0-9a-f]{40}$ ]] ||
    die 'se requiere staging y la revisión completa de la corrida'
revision=$1
destination=$2
case_id=${3:-WIDGET-01}
kit=$(cd "$(dirname "$0")" && pwd)
source "$kit/staging-gemini-widget-selection.sh"
qa_widget_selection "$case_id" "$revision" || die 'caso o lote no admitido'
marker_name=$qa_marker
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
work="$state/widget-runs"
[[ $destination == /tmp/everprop-staging-qa-widget-report && -d $destination && ! -L $destination ]] ||
    die 'el destino no corresponde al workflow de revisión'
[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] ||
    die 'el estado de QA debe ser privado'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
if [[ -f $work/$revision/$marker_name ]]; then
    work="$work/$revision"
fi
marker="$work/$marker_name"
[[ -f $marker && ! -L $marker && -O $marker && $(stat -c %a -- "$marker") == 600 ]] ||
    die 'no se encontró el intento de este caso'
attempt=$(cat "$marker")
[[ $attempt == "$work"/attempt.* && ${attempt#"$work"/} =~ ^attempt\.[A-Za-z0-9]{8}$ && -d $attempt &&
    ! -L $attempt && -O $attempt && $(stat -c %a -- "$attempt") == 700 ]] || die 'el intento no corresponde a QA privado'
if [[ -e $attempt/selected-cases || $qa_batch == true ]]; then
    [[ -f $attempt/selected-cases && ! -L $attempt/selected-cases && -O $attempt/selected-cases ]] ||
        die 'falta la selección acreditada del lote'
    [[ $(printf '%s\n' "${qa_cases[@]}" | LC_ALL=C sort) == "$(cat "$attempt/selected-cases")" ]] ||
        die 'solicitar el informe con la misma selección del lote'
fi
reports=("$attempt"/everprop-widget-eval-*/private-report.json)
[[ ${#reports[@]} == 1 ]] || die 'no se encontró exactamente un informe'
report=${reports[0]}
report_dir=$(dirname "$report")
[[ -f $report && ! -L $report && -O $report && ! -L $report_dir ]] || die 'el informe no corresponde al directorio privado'
files=(private-report.json)
for selected in "${qa_cases[@]}"; do
    for screenshot in "$selected-desktop.png" "$selected-mobile390.png" "$selected-desktop-takeover.png" "$selected-mobile390-takeover.png" "$selected-desktop-agenda.png" "$selected-mobile390-agenda.png"; do
        if [[ -f $report_dir/$screenshot && ! -L $report_dir/$screenshot && -O $report_dir/$screenshot ]]; then
            files+=("$screenshot")
        fi
    done
done

archive=$(mktemp "$work/.review.XXXXXXXX")
trap 'rm -f -- "$archive"' EXIT
tar -C "$report_dir" -czf - -- "${files[@]}" |
    bash "$kit/staging-gemini-review-cms.sh" "$destination/review-recipient.pem" >"$archive"
owner=$(stat -c %u -- "$destination")
group=$(stat -c %g -- "$destination")
[[ ! -e $destination/review.tar.gz.cms && ! -L $destination/review.tar.gz.cms ]] ||
    die 'ya existe un archivo en el destino'
install -o "$owner" -g "$group" -m 0600 -- "$archive" "$destination/review.tar.gz.cms"
printf 'staging-qa-review ready revision=%s files=%s case=%s\n' "$revision" "${#files[@]}" "$case_id"
