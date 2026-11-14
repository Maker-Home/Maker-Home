#!/bin/bash
# The entrypoint of mh-scheduler.
#
# Why: Laravel's scheduler, `artisan schedule:work`, which runs `schedule:run` as a new process at the top
# of every minute, so each minute's run reads the code as it is then. Each part adds its jobs in its own
# service provider.
# Depends on: the repository mounted at /srv/makerhome, server/vendor installed, and the cache table,
# which the scheduler reads each minute to know whether it is paused (dev/waitForServer.sh waits for
# both).
# Trips a newcomer: it runs as root inside the container, with the container's environment; there is no
# cron and no environment file. Each minute's run writes straight to the container's own standard error
# (--run-output-file), where schedule:work would otherwise copy it, log and all, to its standard output:
# a process's log goes to standard error (docs/design.md LOG-7).
# Production: the same `artisan schedule:work`, with the same option, started by
# production/phpEntrypoint.sh.
set -euo pipefail

source /srv/makerhome/dev/waitForServer.sh
/srv/makerhome/dev/phpEntrypoint.sh
waitForServer scheduler cache

echo "The scheduler is running."
exec php /srv/makerhome/server/artisan schedule:work --run-output-file=/proc/1/fd/2
