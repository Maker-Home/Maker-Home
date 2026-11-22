#!/bin/sh
# For a bench Pi only, never a reader at a real door or machine. It points the reader at the bench's
# stand-in server or at the real server, and back, by swapping its settings and its key between two
# saved pairs, then restarting the reader. Run it by hand, as root:
#
#   sudo sh bench.sh save real      once, while the reader works against the real server: saves its
#                                   settings and key as the pair "real", and marks that pair as in use
#   sudo sh bench.sh use standIn    puts the pair "standIn" in place and restarts the reader
#   sudo sh bench.sh use real       and back
#   sudo sh bench.sh show           says which pair is in use and where each points
#
# A pair is a folder under /etc/makerhome-reader/bench, holding settings.json and key, read by root
# only. The stand-in's pair is made by hand: copy its settings and key into
# /etc/makerhome-reader/bench/standIn as settings.json and key, mode 0600, owned by root. Before it puts a pair in place it saves the settings and key in use back into the pair they
# came from, so a change made to the settings meanwhile is kept with that pair. It never prints a key,
# and refuses to do anything if a pair it needs is not all there.
#
# A pair's settings must name its server. A reader whose settings name none takes the server of the
# first key it is shown and keeps it in /var/lib/makerhome-reader, which is no part of a pair,
# so a pair with no server would not say where the reader points. While the settings name a server, a
# server the reader learned is not used. A key scanned in the first hour after the Pi started, and the
# server it named, stand over the settings and the key of any pair, so a pair is put in place only once
# a reset has cleared them.
set -eu

folder=/etc/makerhome-reader
pairs=$folder/bench
user=makerhome-reader

say() { echo "bench: $*"; }
fail() { echo "bench: $*" >&2; exit 1; }

# server is the server address a settings file names.
server() { sed -n 's/.*"server"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$1" | head -n 1; }

# named checks that a pair's name is a plain word.
named() {
	case "$1" in
	'' | *[!A-Za-z0-9]*) fail "\"$1\" is not a pair's name: use letters and digits, such as standIn or real" ;;
	esac
}

# learned is the server the reader learned from a scanned key, where it learned one.
learned=/var/lib/makerhome-reader/server

# taken says whether the reader holds a key or a server taken in the first hour after the Pi started.
# It reads only the mark on the key's file, and never prints it.
taken() { grep -qs '^\(taken\|pending\) ' "$learned" /var/lib/makerhome-reader/key; }

# whole checks that a pair has both its files, and that its settings name its server.
whole() {
	[ -f "$pairs/$1/settings.json" ] || fail "the pair $1 has no settings: $pairs/$1/settings.json is not there"
	[ -s "$pairs/$1/key" ] || fail "the pair $1 has no key: $pairs/$1/key is not there or is empty"
	[ -n "$(server "$pairs/$1/settings.json")" ] || fail "the pair $1's settings name no server: give them \"server\", so the pair says where the reader points"
}

# keep copies the settings and key in use into a pair, readable by root only.
keep() {
	[ -f "$folder/settings.json" ] || fail "there are no settings in use at $folder/settings.json to save"
	[ -s "$folder/key" ] || fail "there is no key in use at $folder/key to save"
	[ -n "$(server "$folder/settings.json")" ] || fail "the settings in use name no server: give them \"server\" before saving them as a pair"
	install -d -o root -g root -m 0700 "$pairs" "$pairs/$1"
	install -o root -g root -m 0600 "$folder/settings.json" "$pairs/$1/settings.json"
	install -o root -g root -m 0600 "$folder/key" "$pairs/$1/key"
}

[ "$(id -u)" = 0 ] || fail "run it as root, with sudo"
[ -d "$folder" ] || fail "$folder is not there: install the reader first"
current=""
[ -f "$pairs/current" ] && current=$(cat "$pairs/current")

case "${1:-}" in
save)
	named "${2:-}"
	keep "$2"
	echo "$2" >"$pairs/current"
	say "saved the settings and key in use as the pair $2, which points at $(server "$pairs/$2/settings.json")"
	;;
use)
	named "${2:-}"
	whole "$2"
	if taken; then
		fail "the reader holds a key scanned in the first hour after the Pi started, which stands over any pair: clear it first with: sudo makerhome-reader-reset"
	fi
	if [ "$current" = "$2" ]; then
		say "the pair $2 is already in use, pointing at $(server "$folder/settings.json"); nothing changed"
		exit 0
	fi
	[ -n "$current" ] || fail "no pair is marked in use, so the settings in use would be lost: save them first with: sh bench.sh save <name>"
	whole "$current"
	keep "$current"
	say "saved the settings and key in use back into the pair $current"
	install -o root -g "$user" -m 0640 "$pairs/$2/settings.json" "$folder/settings.json.new"
	mv "$folder/settings.json.new" "$folder/settings.json"
	install -o "$user" -g "$user" -m 0400 "$pairs/$2/key" "$folder/key.new"
	mv "$folder/key.new" "$folder/key"
	echo "$2" >"$pairs/current"
	say "put the pair $2 in place: the reader now points at $(server "$folder/settings.json")"
	if [ -f /etc/systemd/system/makerhome-standin.service ] && ! systemctl is-active --quiet makerhome-standin; then
		say "the stand-in server is not running; start it if this pair points at it: sudo systemctl start makerhome-standin"
	fi
	systemctl restart makerhome-reader
	say "restarted the reader; watch it with: journalctl -u makerhome-reader -f"
	;;
show)
	if [ -n "$current" ]; then
		say "in use: the pair $current, pointing at $(server "$folder/settings.json")"
	else
		say "no pair is marked in use; the reader points at $(server "$folder/settings.json")"
	fi
	for pair in "$pairs"/*/; do
		[ -d "$pair" ] || continue
		name=$(basename "$pair")
		if [ -f "$pair/settings.json" ] && [ -s "$pair/key" ]; then
			say "the pair $name points at $(server "$pair/settings.json")"
		else
			say "the pair $name is missing its settings or its key"
		fi
	done
	if taken; then
		say "the reader holds a key scanned in the first hour after the Pi started, which stands over every pair until: sudo makerhome-reader-reset"
	elif [ -f "$learned" ]; then
		say "the reader also learned the server $(head -n 1 "$learned") from a scanned key; it is used only while the settings name none"
	fi
	;;
*)
	fail "say what to do: save <name>, use <name> or show"
	;;
esac
