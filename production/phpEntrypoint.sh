#!/bin/bash
# The entrypoint of every PHP service in production (production/compose.yml): the server, the frontend,
# the scheduler, the workers and the Composer tool. It prepares Laravel's storage folder, then runs the
# service's command as the account that owns the checkout.
#
# Why: mh runs every artisan command through docker compose exec as that account, so the files a command
# writes into storage (the token signing pair among them, which only its maker may read) and the files
# the services read must belong to one account. The services therefore run as the checkout's owner, read
# from the folder of the app they serve, and never as root or as the image's web account.
# Depends on: LARAVEL_STORAGE_PATH (compose.yml, or the tool's own in production/compose.yml), and
# server/ or referenceFrontend/ mounted under /opt/makerhome, and MH_SERVER_WORKERS for the server's PHP-FPM.
# setpriv is util-linux's, in the base image.
# Trips a newcomer: a checkout owned by root is refused, since everything would then run as root. PHP-FPM
# started as an ordinary account says once that it ignores its pool's user setting; that is expected.
# The container's standard output and error are pipes Docker made as root, and PHP-FPM writes its own log
# by opening /proc/self/fd/2 again (the image's error_log), which the pipe's owner alone may do: so the
# two streams are given to the account before root is dropped, as the official images' entrypoints do,
# and the service's log still reaches the container's log, the host's journal. Where a stream is not one
# that can change hands the chown is refused, which is said and let pass for every service but one that
# opens a stream by name for its work: the scheduler appends each minute's run to /proc/1/fd/2
# (--run-output-file), and where the account cannot, no run starts, the nightly backup among them. So a
# file a command is to append its runs to is tried as the account, after root is dropped, and a service
# that cannot write it stops at start, saying why, where it would otherwise stay up running nothing. The
# trial goes through the child's own file table, since the account may not look inside root's.
# Development: dev/phpEntrypoint.sh, which opens the storage folder to every account instead.
set -euo pipefail

owner=""
for folder in /opt/makerhome/server /opt/makerhome/referenceFrontend; do
    if [ -d "$folder" ]; then
        owner="$(stat -c %u:%g "$folder")"
        break
    fi
done
if [ -z "$owner" ]; then
    echo "Neither server/ nor referenceFrontend/ is mounted under /opt/makerhome; production/compose.yml mounts them." >&2
    exit 1
fi
if [ "${owner%%:*}" = 0 ]; then
    echo "The checkout belongs to root. It belongs to the service account that runs mh (production/README.md)." >&2
    exit 1
fi

storage="${LARAVEL_STORAGE_PATH:?LARAVEL_STORAGE_PATH is not set; compose.yml sets it for every PHP service}"
# The server's services, every copy of the worker among them, share one volume and start together, and a
# running one may write or remove a file in it meanwhile (Laravel writes a cache file under a temporary
# name and renames it). mkdir -p takes a folder another has just made. A walk that meets a file removed
# under it fails, so it is made once more, quietly the first time, and only a second failure stops the
# service.
for folder in app/private framework/cache/data framework/sessions framework/views logs bootstrapCache; do
    mkdir -p "$storage/$folder"
done
chown -R "$owner" "$storage" 2>/dev/null || chown -R "$owner" "$storage"
chmod 0700 "$storage"

# The files volume of the server's services (production/compose.yml): the stored files, which the account
# that owns the checkout writes; a new volume is owned by root.
files=/var/lib/makerhome/files
if [ -d "$files" ]; then
    chown "$owner" "$files"
    chmod 0700 "$files"
fi

# The server's PHP-FPM socket's folder (the serverSocket volume, compose.yml), where PHP-FPM, run as the
# account, makes its socket; a new volume is owned by root. mh-web's nginx reaches it through the folder.
socket=/run/mhServer
if [ -d "$socket" ]; then
    chown "$owner" "$socket"
    chmod 0755 "$socket"
fi

# The server's number of workers, the host's own (MH_SERVER_WORKERS, production/serverWorkers.sh): a pool
# file reads no environment variable, so it is written here, into a pool file read after
# dev/phpFpmServer.conf, whose ten it replaces. The image's php-fpm.conf ends with
# include=etc/php-fpm.d/*.conf, which reads the files in the sorted order of glob, and a later file's
# setting of the same pool wins, as the image's own zz-docker.conf relies on for its listen. Only the
# server's PHP-FPM needs it, and a value that is not a whole number above nought stops it here, naming
# the variable; the frontend has no server/ folder and is never handed it.
if [ "${1:-}" = php-fpm ] && [ -d /opt/makerhome/server ]; then
    if ! [[ "${MH_SERVER_WORKERS:-}" =~ ^[1-9][0-9]*$ ]]; then
        echo "MH_SERVER_WORKERS is \"${MH_SERVER_WORKERS:-}\", not a whole number above nought: the server's number of workers is the host's (production/README.md, step 6). Nothing was started." >&2
        exit 1
    fi
    printf '[www]\npm.max_children = %s\n' "$MH_SERVER_WORKERS" > /usr/local/etc/php-fpm.d/zz-makerhome-workers.conf
fi

chown --dereference "$owner" "/proc/$$/fd/1" "/proc/$$/fd/2" || true

for argument in "$@"; do
    case "$argument" in
        --run-output-file=*)
            runOutput="${argument#--run-output-file=}"
            # This script is the container's process 1 and the child inherits its streams, so the child tries
            # the stream through its own file table: a process that is not root may not look inside root's,
            # and process 1 is root until the exec below.
            tried="$runOutput"
            case "$runOutput" in
                /proc/1/fd/*) tried="/proc/self/fd/${runOutput#/proc/1/fd/}" ;;
            esac
            if ! setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups sh -c ': >> "$1"' sh "$tried"; then
                echo "The account $owner cannot append to $runOutput, where each of this service's runs writes its output, so no run could start; the container's standard error could not be given to it. Nothing was started." >&2
                exit 1
            fi
            ;;
    esac
done

exec setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups env HOME=/tmp "$@"
