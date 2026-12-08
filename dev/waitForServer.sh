#!/bin/bash
# Waits, for the scheduler and the worker, until the server's code and the tables a service needs exist;
# sourced by their entrypoints, which then run artisan.
#
# Why: on a fresh checkout server/vendor/ is installed by mh-server, and Laravel's own tables (the job
# queue's, the cache's) are made by the migrations of the parts that own them, run by mh db install. A
# service that started before either would fail and restart over and over; this waits instead, saying so
# once, and the service starts by itself as soon as everything is there.
# Depends on: the repository mounted at /opt/makerhome and the MH_DB_* variables.
# Production: not used; production/README.md starts these services after the install.

# Wait for server/vendor/ and for each table named.
# Arguments: the service's name for the message, then the tables.
waitForServer() {
    local service="$1"
    shift
    local announced=no
    until [ -f /opt/makerhome/server/vendor/autoload.php ] && tablesExist "$@"; do
        if [ "$announced" = no ]; then
            echo "The $service waits for server/vendor/ and the tables $* (mh db install makes them)."
            announced=yes
        fi
        sleep 30
    done
}

# Whether every table named exists in the database.
tablesExist() {
    local table found
    for table in "$@"; do
        found="$(PGPASSWORD="$MH_DB_PASSWORD" psql -h "$MH_DB_HOSTNAME" -p "$MH_DB_PORT" -U "$MH_DB_USERNAME" -d "$MH_DB" \
            -tAc "SELECT to_regclass('public.$table') IS NOT NULL" 2>/dev/null || true)"
        [ "$found" = t ] || return 1
    done
}
