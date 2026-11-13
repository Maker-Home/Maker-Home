#!/bin/sh
# Run by the nginx image's own entrypoint before nginx starts (mounted into /docker-entrypoint.d/).
#
# Why: the web server's listeners for the tunnel's connector are unix sockets in the tunnelSockets
# volume, which outlives the container. After an unclean stop (a killed container, a power cut) the
# socket files are still there, nginx cannot bind them and exits, and the restart policy only loops.
# So the stale files are removed here, each time before nginx starts; nginx makes them again.
# Trips a newcomer: a tmpfs in place of the volume would not do, since it stays mounted while mh-tunnel
# runs, and a killed nginx would still find the old files.
# Production: the same, for the same volume.
set -eu

rm -f /run/mhTunnel/*.sock
