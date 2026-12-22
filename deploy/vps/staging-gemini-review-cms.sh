#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 || ! -f $1 || -L $1 ]]; then
    printf '%s\n' 'ERROR [staging QA report]: se requiere el certificado público del revisor' >&2
    exit 1
fi

openssl x509 -in "$1" -checkend 0 -noout >/dev/null
exec openssl cms -encrypt -binary -stream -aes-256-gcm -outform DER \
    -recip "$1" -keyopt rsa_padding_mode:oaep -keyopt rsa_oaep_md:sha256 -keyopt rsa_mgf1_md:sha256
