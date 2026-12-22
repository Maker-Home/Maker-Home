#!/bin/sh
# Run by the nginx image's own entrypoint before nginx starts (mounted into /docker-entrypoint.d/).
#
# Why: the web server serves HTTPS with a development certificate, and a certificate is never committed.
# So when dev/certificates/ holds none, or one that does not cover what is in use, this makes a
# self-signed one for the development host names in dev/certificate.conf, valid for ten years, owned by
# whoever owns that folder in the checkout. What is in use: the localhost names always, and the addresses
# in MH_DEV_ADDRESS and MH_DEV_SECOND_ADDRESS when they are set (dev/README.md), each added to the
# request's names as an IP address name. The second is used only beside the first: set alone, Compose
# still publishes the ports on it, so this refuses it and the web server does not start.
# Trips a newcomer: a browser warns about the certificate until it is trusted by hand, once per machine,
# and again after a new address made a new one.
# Delete the two files and restart mh-web to make a new one.
# The folder and the request may be given as the two arguments, for a test; nginx gives none.
# Production: the certificates of the real host names, from the host's /etc/makerhome/certificates.
set -eu

folder="${1:-/etc/nginx/certificates}"
request="${2:-/etc/nginx/certificate.conf}"
address="${MH_DEV_ADDRESS:-}"
second="${MH_DEV_SECOND_ADDRESS:-}"

# Stop unless a variable's value is an IPv4 address of this machine in its dotted form: four numbers of
# 0 to 255, and not every address.
checkAddress() {
    name=$1
    value=$2
    valid=yes
    case "$value" in
        *[!0-9.]* | .* | *. | *..*) valid=no ;;
    esac
    if [ "$valid" = yes ]; then
        parts=$(printf '%s' "$value" | tr '.' ' ')
        count=0
        for part in $parts; do
            count=$((count + 1))
            if [ "${#part}" -gt 3 ] || [ "$part" -gt 255 ]; then
                valid=no
            fi
        done
        [ "$count" -eq 4 ] || valid=no
    fi
    if [ "$valid" = no ] || [ "$value" = 0.0.0.0 ]; then
        echo "$name is an IPv4 address of this machine, such as 198.51.100.2, not \"$value\"." >&2
        exit 1
    fi
}

if [ -n "$second" ] && [ -z "$address" ]; then
    echo "MH_DEV_SECOND_ADDRESS is used only beside MH_DEV_ADDRESS, which is not set: set MH_DEV_ADDRESS too, or take MH_DEV_SECOND_ADDRESS out." >&2
    exit 1
fi
if [ -n "$address" ]; then
    checkAddress MH_DEV_ADDRESS "$address"
fi
if [ -n "$second" ]; then
    checkAddress MH_DEV_SECOND_ADDRESS "$second"
fi
if [ "$second" = "$address" ]; then
    second=""
fi

# Whether the certificate on disk covers the localhost names and each address in use.
covered() {
    [ -f "$folder/development.crt" ] && [ -f "$folder/development.key" ] || return 1
    names=$(openssl x509 -in "$folder/development.crt" -noout -ext subjectAltName 2>/dev/null | tr -d ' ' | tr ',' '\n') || return 1
    for name in DNS:server.localhost DNS:frontend.localhost ${address:+IPAddress:$address} ${second:+IPAddress:$second}; do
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
    # Each name has a label of its own: a label given twice keeps only the last.
    printf 'IP.address = %s\n' "$address" >> "$extended"
    if [ -n "$second" ]; then
        printf 'IP.secondAddress = %s\n' "$second" >> "$extended"
    fi
    request="$extended"
fi

echo "Making the development certificate for server.localhost and frontend.localhost${address:+ and $address}${second:+ and $second}."
openssl req -x509 -nodes -newkey rsa:3072 -days 3650 \
    -config "$request" \
    -keyout "$folder/development.key" -out "$folder/development.crt"
chown "$(stat -c %u:%g "$folder")" "$folder/development.key" "$folder/development.crt"
chmod 0644 "$folder/development.crt"
chmod 0640 "$folder/development.key"
