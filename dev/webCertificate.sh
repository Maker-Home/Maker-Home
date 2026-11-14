#!/bin/sh
# Run by the nginx image's own entrypoint before nginx starts (mounted into /docker-entrypoint.d/).
#
# Why: the web server serves HTTPS with a development certificate, and a certificate is never committed.
# So when dev/certificates/ holds none, or one that does not cover what is in use, this makes a
# self-signed one for the development host names in dev/certificate.conf, valid for ten years, owned by
# whoever owns that folder in the checkout. What is in use: the localhost names always, and the address
# in MH_DEV_ADDRESS when one is set (dev/README.md), which is added to the request's names as an IP
# address name.
# Trips a newcomer: a browser warns about the certificate until it is trusted by hand, once per machine,
# and again after a new address made a new one.
# Delete the two files and restart mh-web to make a new one.
# Production: the certificates of the real host names, from the host's /etc/makerhome/certificates.
set -eu

folder=/etc/nginx/certificates
request=/etc/nginx/certificate.conf
address="${MH_DEV_ADDRESS:-}"

# An IPv4 address of this machine in its dotted form: four numbers of 0 to 255, and not every address.
if [ -n "$address" ]; then
    valid=yes
    case "$address" in
        *[!0-9.]* | .* | *. | *..*) valid=no ;;
    esac
    if [ "$valid" = yes ]; then
        parts=$(printf '%s' "$address" | tr '.' ' ')
        count=0
        for part in $parts; do
            count=$((count + 1))
            if [ "${#part}" -gt 3 ] || [ "$part" -gt 255 ]; then
                valid=no
            fi
        done
        [ "$count" -eq 4 ] || valid=no
    fi
    if [ "$valid" = no ] || [ "$address" = 0.0.0.0 ]; then
        echo "MH_DEV_ADDRESS is an IPv4 address of this machine, such as 192.0.2.1, not \"$address\"." >&2
        exit 1
    fi
fi

# Whether the certificate on disk covers the localhost names and the address in use.
covered() {
    [ -f "$folder/development.crt" ] && [ -f "$folder/development.key" ] || return 1
    names=$(openssl x509 -in "$folder/development.crt" -noout -ext subjectAltName 2>/dev/null | tr -d ' ' | tr ',' '\n') || return 1
    for name in DNS:server.localhost DNS:frontend.localhost ${address:+IPAddress:$address}; do
        printf '%s\n' "$names" | grep -qxF "$name" || return 1
    done
}

if covered; then
    exit 0
fi

if [ -n "$address" ]; then
    extended=$(mktemp)
    trap 'rm -f "$extended"' EXIT
    cat "$request" > "$extended"
    printf 'IP.address = %s\n' "$address" >> "$extended"
    request="$extended"
fi

echo "Making the development certificate for server.localhost and frontend.localhost${address:+ and $address}."
openssl req -x509 -nodes -newkey rsa:3072 -days 3650 \
    -config "$request" \
    -keyout "$folder/development.key" -out "$folder/development.crt"
chown "$(stat -c %u:%g "$folder")" "$folder/development.key" "$folder/development.crt"
chmod 0644 "$folder/development.crt"
chmod 0640 "$folder/development.key"
