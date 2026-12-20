#!/bin/bash
# The entrypoint of mh-worker.
#
# Why: the worker drains the job queue, `artisan queue:work` on the database queue; compose.yml runs
# several copies of it. It exits on purpose after 500 jobs or an hour, or when told to by `queue:restart`
# (mh update), and the container's restart policy brings it straight back on the code as it is then
# (OPS-23).
# Depends on: the repository mounted at /opt/makerhome, server/vendor installed, and the jobs and cache
# tables, since `queue:work` reads the cache to know whether it is paused (dev/waitForServer.sh waits
# for all three).
# Production: the same command, with the same limits, started by production/phpEntrypoint.sh; more
# workers drain the queue faster.
# Arguments given to it are passed on to `queue:work`: mh-worker gives the queues of the default
# connection in their order, `--queue=pluginCalls,default,webhookDeliveries`, and mh-long-worker the
# connection and queue of long jobs, `long --queue=long`.
set -euo pipefail

source /opt/makerhome/dev/waitForServer.sh
/opt/makerhome/dev/phpEntrypoint.sh
waitForServer worker jobs cache

echo "The worker is running."
# The long worker's PHP may take 1 GB, since one import run reads a whole account's documents; every
# other worker may take 512 MB, since a nightly job reads a whole answer from an outside system, where a
# request keeps 128 MB; and each stops itself to be restarted short of its limit.
if [ "${1:-}" = long ]; then limit=1G; restart=900; else limit=512M; restart=450; fi
exec php -d memory_limit="$limit" /opt/makerhome/server/artisan queue:work --max-jobs=500 --max-time=3600 --memory="$restart" --sleep=3 "$@"
