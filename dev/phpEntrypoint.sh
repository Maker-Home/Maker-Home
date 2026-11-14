#!/bin/bash
# The common start of every PHP service: prepares Laravel's storage folder, then runs the service's
# command (none: it only prepares).
#
# Why: FPM's account does not own the mounted checkout, so no PHP service writes into it. Each service has
# a storage volume of its own, named by LARAVEL_STORAGE_PATH, with Laravel's cache files inside it too
# (APP_*_CACHE in compose.yml). A new volume is empty and owned by root, so this makes Laravel's folders
# in it and opens them to every account that runs PHP there in development: PHP-FPM's, root (the
# scheduler and the worker) and the developer's own, which mh uses through docker compose exec.
# Depends on: LARAVEL_STORAGE_PATH set by compose.yml.
# Trips a newcomer: deleting the volume (docker compose down -v) only loses compiled views and caches;
# nothing that matters is kept there.
# Production: production/phpEntrypoint.sh, which gives the folder to the account that owns the checkout.
set -euo pipefail

storage="${LARAVEL_STORAGE_PATH:?LARAVEL_STORAGE_PATH is not set; compose.yml sets it for every PHP service}"
for folder in app/private framework/cache/data framework/sessions framework/views logs bootstrapCache; do
    mkdir -p "$storage/$folder"
done
chmod -R a+rwX "$storage"

if [ "$#" -gt 0 ]; then
    exec "$@"
fi
