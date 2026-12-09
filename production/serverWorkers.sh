#!/bin/bash
# The server's number of PHP-FPM workers for this host, worked out from the host's own facts at install
# (production/README.md, step 6), with the frontend's concurrency that follows from it, written into the
# host's environment file in place of the values the template gives. How each number was reached is
# printed, for the person installing to check.
#
#   production/serverWorkers.sh <vCPUs> <memory in kB> <PostgreSQL's max_connections> <environment file>
#
# W = min(1.5 x vCPUs rounded down, (memory - reserved) / per worker, (max_connections - 19) / 3):
# - One and a half workers for each vCPU: a request's floor is CPU, and PostgreSQL and the search engine
#   share the same cores, so workers past that only stretch each other.
# - Memory: what the rest of the host takes is reserved first, then each worker takes its own share.
# - Connections: each worker keeps up to three, after ten left free and the nine of the scheduler and
#   two queue workers.
# The frontend's concurrency is (W - 2) / 2: two people loading a page at once leave two workers free for
# the readers' checks.
# Trips a newcomer: mh update does not run it. A host whose CPUs, memory or database change gets it run
# again by hand, and the services started again. It writes the file as it stands, so it is run as root.
set -euo pipefail

# The two figures below are estimates: the first week of docker stats on the host replaces them.
# What the rest of the host takes, in MB: PostgreSQL's shared buffers and 10 MB a connection, the search
# engine's 512 MB cap, the frontend's five workers, the queue workers' 100 MB each and the long worker's
# 1 GB, the scheduler, the web server, the tunnel's connector and the system itself; PHP's code cache,
# 384 MB shared by every worker, is counted here once.
readonly RESERVED_MB=3300
# What one server worker takes, in MB: the peak memory of a request as Server-Timing's mem reports it,
# with PHP-FPM's own resident size.
readonly PER_WORKER_MB=80
# Connections left free: the superuser's reserved ones, a backup's and an admin's session.
readonly FREE_CONNECTIONS=10
# Connections of the scheduler and two queue workers, three each.
readonly OTHER_CONNECTIONS=9
# Connections one server worker may keep.
readonly CONNECTIONS_PER_WORKER=3

if [ "$#" -ne 4 ]; then
    echo "Usage: production/serverWorkers.sh <vCPUs> <memory in kB> <PostgreSQL's max_connections> <environment file>" >&2
    exit 2
fi
for fact in "$1" "$2" "$3"; do
    if ! [[ "$fact" =~ ^[1-9][0-9]*$ ]]; then
        echo "Each of the host's facts is a whole number above nought; \"$fact\" is not." >&2
        exit 2
    fi
done
cpus="$1"
memoryMb=$(($2 / 1024))
connections="$3"
file="$4"
if [ ! -w "$file" ]; then
    echo "The environment file $file cannot be written; run this as root." >&2
    exit 1
fi

byCpu=$((cpus * 3 / 2))
byMemory=$(((memoryMb - RESERVED_MB) / PER_WORKER_MB))
byConnections=$(((connections - FREE_CONNECTIONS - OTHER_CONNECTIONS) / CONNECTIONS_PER_WORKER))
workers=$byCpu
[ "$byMemory" -lt "$workers" ] && workers=$byMemory
[ "$byConnections" -lt "$workers" ] && workers=$byConnections
if [ "$workers" -lt 4 ]; then
    echo "This host gives the server $workers workers (CPUs $byCpu, memory $byMemory, connections $byConnections), fewer than the four it needs. Nothing was written." >&2
    exit 1
fi
concurrency=$(((workers - 2) / 2))

# Each line is replaced where the file has it, commented out or not, and added where it has none.
for line in "MH_SERVER_WORKERS=$workers" "MH_FRONTEND_CONCURRENCY=$concurrency"; do
    name="${line%%=*}"
    if grep -q "^#\?$name=" "$file"; then
        sed -i "s/^#\?$name=.*/$line/" "$file"
    else
        printf '%s\n' "$line" >> "$file"
    fi
done

echo "Workers: the least of $byCpu by CPUs ($cpus x 1.5), $byMemory by memory ($memoryMb MB less $RESERVED_MB, $PER_WORKER_MB each) and $byConnections by connections ($connections less $FREE_CONNECTIONS and $OTHER_CONNECTIONS, $CONNECTIONS_PER_WORKER each): $workers."
echo "The frontend's concurrency: ($workers - 2) / 2 = $concurrency."
echo "Written to $file: MH_SERVER_WORKERS=$workers, MH_FRONTEND_CONCURRENCY=$concurrency."
