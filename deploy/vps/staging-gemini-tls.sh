# shellcheck shell=bash

prepare_staging_qa_tls() (
    local ingress_dir=$1 certs="" file primary=staging.everprop.app
    local alternative_names=DNS:staging.everprop.app,DNS:api-staging.everprop.app
    if [[ ${2:-} == fixture ]]; then
        primary=bellomito-qa.invalid
        alternative_names=DNS:bellomito-qa.invalid
    fi
    mkdir -p -m 0700 -- "$ingress_dir"
    [[ ! -L $ingress_dir && -O $ingress_dir && $(stat -c %a -- "$ingress_dir") == 700 ]] || die 'el directorio TLS de QA debe ser privado'
    trap 'if [[ -n $certs ]]; then rm -rf -- "$certs"; fi' EXIT
    for file in ca.pem server.pem server-key.pem; do
        [[ ! -L $ingress_dir/$file ]] || die 'se encontró un enlace en la configuración TLS de QA'
    done
    if [[ ! -f $ingress_dir/ca.pem && ! -f $ingress_dir/server.pem && ! -f $ingress_dir/server-key.pem ]]; then
        certs=$(mktemp -d "$ingress_dir/.tls.XXXXXXXX")
        openssl req -x509 -newkey rsa:2048 -nodes -days 14 -sha256 -subj "/CN=EverProp QA CA for $primary" \
            -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' \
            -keyout "$certs/ca.key" -out "$certs/ca.pem" > /dev/null 2>&1
        openssl req -new -newkey rsa:2048 -nodes -subj "/CN=$primary" \
            -keyout "$certs/server-key.pem" -out "$certs/server.csr" > /dev/null 2>&1
        cat > "$certs/server.ext" <<EXT
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
subjectAltName=$alternative_names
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
)
