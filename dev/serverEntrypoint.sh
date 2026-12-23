#!/bin/bash
# The entrypoint of mh-server in development.
#
# Why: a fresh checkout has no vendor/ folders, and nothing works without them, so the server container
# installs both, the server's and the frontend's (once it has a composer.json), from their lock files
# with the development stage's Composer, as the account that owns the checkout, so the files are the
# developer's and not root's. Then it becomes PHP-FPM.
# Depends on: the whole repository mounted at /opt/makerhome, and the storage volume (dev/phpEntrypoint.sh
# prepares it first, because Composer's last step runs artisan, which writes there).
# Trips a newcomer: the frontend's container mounts only referenceFrontend/ and installs nothing; it
# serves once this has finished. A vendor/ folder that is already there is never touched: after a change
# to a lock file, mh test and mh update install again.
# The backups volume (compose.yml) is the folder backup destination's folder, and a folder is used only
# when it holds the marker file .mh-backup-folder (OPS-34), so this places it on the development volume and
# opens the folder to every account that runs PHP here, as phpEntrypoint.sh does for storage. The files
# volume, the local disk storage plugin's folder, is opened the same way.
# Production: production/phpEntrypoint.sh, then PHP-FPM; the packages are installed by the mh-composer
# tool (mh update); the operator places the marker once, on the backup drive itself.
set -euo pipefail

root=/opt/makerhome
"$root/dev/phpEntrypoint.sh"

backups=/var/lib/makerhome/backups
if [ -d "$backups" ]; then
    touch "$backups/.mh-backup-folder"
    chmod a+rwX "$backups"
fi

files=/var/lib/makerhome/files
if [ -d "$files" ]; then
    chmod a+rwX "$files"
fi

for project in server referenceFrontend; do
    folder="$root/$project"
    if [ -f "$folder/composer.json" ] && [ ! -f "$folder/vendor/autoload.php" ]; then
        owner="$(stat -c %u:%g "$folder")"
        echo "Installing the packages of $project/ from its lock file."
        mkdir -p "$folder/vendor"
        chown "$owner" "$folder/vendor"
        setpriv --reuid="${owner%%:*}" --regid="${owner##*:}" --clear-groups \
            env HOME=/tmp COMPOSER_HOME=/tmp/composer composer install --no-interaction --working-dir="$folder"
    fi
done

exec "$root/dev/phpEntrypoint.sh" php-fpm
