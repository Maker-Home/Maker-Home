#!/bin/bash
# The entrypoint of every PHP service in production (production/compose.yml): the server, the frontend,
# the scheduler, both workers and the Composer tool. It prepares Laravel's storage folder, then runs the
# service's command as the account that owns the checkout.
#
# Why: mh runs every artisan command through docker compose exec as that account, so the files a command
# writes into storage (the token signing pair among them, which only its maker may read) and the files
# the services read must belong to one account. The services therefore run as the checkout's owner, read
# from the folder of the app they serve, and never as root or as the image's web account.
# Depends on: LARAVEL_STORAGE_PATH (compose.yml, or the tool's own in production/compose.yml), and
# server/ or referenceFrontend/ mounted under /srv/makerhome. setpriv is util-linux's, in the base image.
# Trips a newcomer: a checkout owned by root is refused, since everything would then run as root. PHP-FPM
# started as an ordinary account says once that it ignores its pool's user setting; that is expected.
# The container's standard output and error are pipes Docker made as root, and PHP-FPM writes its own log
# by opening /proc/self/fd/2 again (the image's error_log), which the pipe's owner alone may do: so the
# two streams are given to the account before root is dropped, as the official images' entrypoints do,
# and the service's log still reaches the container's log, the host's journal. Where a stream is not one
# that can change hands, nothing opens it again by name, so a refusal there is said and let pass.
# Development: dev/phpEntrypoint.sh, which opens the storage folder to every account instead.
set -euo pipefail

owner=""
for folder in /srv/makerhome/server /srv/makerhome/referenceFrontend; do
    if [ -d "$folder" ]; then
        owner="$(stat -c %u:%g "$folder")"
        break
    fi
done
if [ -z "$owner" ]; then
    echo "Neither server/ nor referenceFrontend/ is mounted under /srv/makerhome; production/compose.yml mounts them." >&2
    exit 1
fi
if [ "${owner%%:*}" = 0 ]; then
    echo "The checkout belongs to root. It belongs to the service account that runs mh (production/README.md)." >&2
    exit 1
fi

storage="${LARAVEL_STORAGE_PATH:?LARAVEL_STORAGE_PATH is not set; compose.yml sets it for every PHP service}"
for folder in app/private framework/cache/data framework/sessions framework/views logs bootstrapCache; do
    mkdir -p "$storage/$folder"
done
chown -R "$owner" "$storage"
chmod 0700 "$storage"

chown --dereference "$owner" "/proc/$$/fd/1" "/proc/$$/fd/2" || true

exec setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups env HOME=/tmp "$@"
