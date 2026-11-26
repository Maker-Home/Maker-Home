#!/bin/sh
# Installs the MakerHome reader on a Raspberry Pi, or updates it by hand. Run it as root from a folder
# that holds the built programs and this folder's files:
#
#   reader                      the reader, built for the Pi (bin/reader)
#   update                      the step that swaps the program on an update (bin/update)
#   makerhome-reader.service    the reader's service
#   makerhome-update.service    the check of a program on trial, and its timer:
#   makerhome-update.timer
#   makerhome-reader-reset      the command that resets the reader at the device
#   wifi                        the step that joins a Wi-Fi network a scanned key carried (bin/wifi)
#   makerhome-wifi.service      that step's service, and the path unit that starts it:
#   makerhome-wifi.path
#   settings.json              optional: used only if the Pi has no settings yet
#   key                         optional: used only if the Pi has no key yet
#   release.pub                 optional: the release key's public half, so the reader can be updated
#                               from the server; it replaces the one the Pi has
#
# With --standin it also installs the bench's stand-in server, which needs standInServer,
# makerhome-standin.service and standin.env beside it. Never use --standin at a real door or machine.
#
# It is safe to run again. It never overwrites a settings file or a key the Pi already has.
set -eu

user=makerhome-reader
folder=/etc/makerhome-reader
here=$(cd "$(dirname "$0")" && pwd)
standin=no
[ "${1:-}" = "--standin" ] && standin=yes

say() { echo "install: $*"; }
fail() { echo "install: $*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "run it as root, with sudo"
for file in reader update wifi makerhome-reader.service makerhome-update.service makerhome-update.timer makerhome-reader-reset makerhome-wifi.service makerhome-wifi.path; do
	[ -f "$here/$file" ] || fail "$file is not beside this script"
done

# The reader's own user: no login, no home, and in the groups that own the scanner, the pins, the
# panel's port and its bus.
if id "$user" >/dev/null 2>&1; then
	say "the user $user is already there"
else
	useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$user"
	say "made the user $user, with no login"
fi
for group in dialout input gpio spi i2c; do
	if getent group "$group" >/dev/null; then
		usermod -a -G "$group" "$user"
	else
		say "this Pi has no group $group, so the reader may not open what it owns"
	fi
done
say "$user is in the groups: $(id -nG "$user")"

# The programs, each replaced in one step so that a running one is not left with half a file. Both
# are root's, and the reader's user can write neither.
install -m 0755 "$here/reader" /usr/local/bin/makerhome-reader.new
mv /usr/local/bin/makerhome-reader.new /usr/local/bin/makerhome-reader
install -m 0755 "$here/update" /usr/local/bin/makerhome-update.new
mv /usr/local/bin/makerhome-update.new /usr/local/bin/makerhome-update
install -m 0755 "$here/makerhome-reader-reset" /usr/local/sbin/makerhome-reader-reset.new
mv /usr/local/sbin/makerhome-reader-reset.new /usr/local/sbin/makerhome-reader-reset
install -m 0755 "$here/wifi" /usr/local/bin/makerhome-wifi.new
mv /usr/local/bin/makerhome-wifi.new /usr/local/bin/makerhome-wifi
command -v nmcli >/dev/null 2>&1 || say "this Pi has no nmcli, so a Wi-Fi network a key carries cannot be joined: Raspberry Pi OS Bookworm or later has it"
version=$(/usr/local/bin/makerhome-reader -version)
say "installed /usr/local/bin/makerhome-reader, version $version, /usr/local/bin/makerhome-update, and /usr/local/sbin/makerhome-reader-reset, which resets the reader at the device: sudo makerhome-reader-reset"
# A program installed by hand is the one in place: any update on trial or put back is forgotten.
/usr/local/bin/makerhome-update record -version "$version"

# The settings, the key and the release key. The settings are root's and the reader's group reads
# them. Only the reader's user reads the key. The release key's public half is root's, and the reader
# reads it too.
install -d -o root -g "$user" -m 0750 "$folder"
if [ -f "$folder/settings.json" ]; then
	say "kept the settings already in $folder/settings.json"
elif [ -f "$here/settings.json" ]; then
	install -o root -g "$user" -m 0640 "$here/settings.json" "$folder/settings.json"
	say "installed $folder/settings.json"
else
	say "there are no settings yet: write $folder/settings.json, starting from settings.example.json"
fi
[ -f "$folder/settings.json" ] && chown root:"$user" "$folder/settings.json" && chmod 0640 "$folder/settings.json"
if [ -f "$folder/settings.json" ] && ! grep -q '"server"[[:space:]]*:[[:space:]]*"[^"]' "$folder/settings.json"; then
	say "the settings fix no server: the reader takes the server named by the first key it is shown, and keeps it until it is reset with: sudo makerhome-reader-reset"
fi
if [ -f "$folder/key" ]; then
	say "kept the key already in $folder/key"
elif [ -f "$here/key" ]; then
	install -o "$user" -g "$user" -m 0400 "$here/key" "$folder/key"
	say "installed $folder/key"
else
	say "there is no key in $folder/key: the reader is not set up until it has one: set it up on the server and scan the key its Hardware page shows"
fi
[ -f "$folder/key" ] && chown "$user":"$user" "$folder/key" && chmod 0400 "$folder/key"
if [ -f "$here/release.pub" ]; then
	install -o root -g "$user" -m 0640 "$here/release.pub" "$folder/release.pub"
	say "installed the release key in $folder/release.pub: the reader is updated from the server"
elif [ -f "$folder/release.pub" ]; then
	say "kept the release key already in $folder/release.pub"
else
	say "there is no release key: the reader is updated by hand only, until $folder/release.pub is there"
fi

# The panel's port and the bus its identity chip is on.
if command -v raspi-config >/dev/null; then
	for bus in spi i2c; do
		if [ "$(raspi-config nonint get_$bus)" = 0 ]; then
			say "$bus is already on"
		else
			raspi-config nonint do_$bus 0
			say "turned $bus on"
		fi
	done
else
	say "this Pi has no raspi-config: turn SPI and I2C on by hand if a panel is fitted"
fi

# The Pi's own hardware watchdog, kept fed by the service manager: a Pi that hangs whole, so that
# neither the reader nor the service manager runs, is restarted by the chip within 15 seconds, the
# longest the Pi's watchdog allows, and the reader's start puts the latch off.
watchdog=/etc/systemd/system.conf.d/makerhome-reader.conf
watchdogSettings='# Written by the MakerHome reader'"'"'s install.sh: the service manager feeds the Pi'"'"'s hardware watchdog.
[Manager]
RuntimeWatchdogSec=15'
if [ -f "$watchdog" ] && [ "$(cat "$watchdog")" = "$watchdogSettings" ]; then
	say "the Pi's hardware watchdog is already on"
else
	install -d -m 0755 /etc/systemd/system.conf.d
	printf '%s\n' "$watchdogSettings" > "$watchdog.new"
	chmod 0644 "$watchdog.new"
	mv "$watchdog.new" "$watchdog"
	systemctl daemon-reexec
	say "turned the Pi's hardware watchdog on, in $watchdog: see it with: systemctl show --property RuntimeWatchdogUSec"
fi

# The bench's stand-in server, only when asked for.
if [ "$standin" = yes ]; then
	for file in standInServer makerhome-standin.service standin.env; do
		[ -f "$here/$file" ] || fail "$file is not beside this script"
	done
	install -m 0755 "$here/standInServer" /usr/local/bin/makerhome-standin.new
	mv /usr/local/bin/makerhome-standin.new /usr/local/bin/makerhome-standin
	install -m 0644 "$here/makerhome-standin.service" /etc/systemd/system/makerhome-standin.service
	if [ -f /etc/default/makerhome-standin ]; then
		say "kept the stand-in's flags in /etc/default/makerhome-standin"
	else
		install -m 0644 "$here/standin.env" /etc/default/makerhome-standin
		say "installed the stand-in's flags in /etc/default/makerhome-standin"
	fi
	systemctl daemon-reload
	systemctl enable makerhome-standin >/dev/null 2>&1
	systemctl restart makerhome-standin
	say "the bench's stand-in server is running; its authority is /var/lib/makerhome-standin/authority.pem, for the Pi's trust store"
fi

# The services, started again so that an update takes effect.
install -m 0644 "$here/makerhome-reader.service" /etc/systemd/system/makerhome-reader.service
install -m 0644 "$here/makerhome-update.service" /etc/systemd/system/makerhome-update.service
install -m 0644 "$here/makerhome-update.timer" /etc/systemd/system/makerhome-update.timer
install -m 0644 "$here/makerhome-wifi.service" /etc/systemd/system/makerhome-wifi.service
install -m 0644 "$here/makerhome-wifi.path" /etc/systemd/system/makerhome-wifi.path
systemctl daemon-reload
systemctl enable makerhome-reader >/dev/null 2>&1
systemctl enable --now makerhome-update.timer >/dev/null 2>&1
systemctl enable --now makerhome-wifi.path >/dev/null 2>&1
systemctl restart makerhome-reader
say "the reader's service is enabled and started; see it with: journalctl -u makerhome-reader -f"
