#!/bin/sh
# Run by the nginx image's own entrypoint before nginx starts (mounted into /docker-entrypoint.d/).
#
# Why: the web server serves HTTPS with a development certificate, and a certificate is never committed.
# So when dev/certificates/ holds none, this makes a self-signed one for the development host names in
# dev/certificate.conf, valid for ten years, owned by whoever owns that folder in the checkout.
# Trips a newcomer: a browser warns about the certificate until it is trusted by hand, once per machine.
# Delete the two files and restart mh-web to make a new one.
# Production: the certificates of the real host names, from the host's /etc/makerhome/certificates.
set -eu

folder=/etc/nginx/certificates
if [ -f "$folder/development.crt" ] && [ -f "$folder/development.key" ]; then
    exit 0
fi

echo "Making the development certificate."
openssl req -x509 -nodes -newkey rsa:3072 -days 3650 \
    -config /etc/nginx/certificate.conf \
    -keyout "$folder/development.key" -out "$folder/development.crt"
chown "$(stat -c %u:%g "$folder")" "$folder/development.key" "$folder/development.crt"
chmod 0644 "$folder/development.crt"
chmod 0640 "$folder/development.key"
