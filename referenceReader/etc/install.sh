#!/bin/sh
# Installs the MakerHome reader on a Raspberry Pi, or updates it. Run it as root from a folder that
# holds the built program and this folder's files:
#
#   reader                      the reader, built for the Pi (bin/reader)
#   makerhome-reader.service    the reader's service
#   settings.json               optional: used only if the Pi has no settings yet
#   key                         optional: used only if the Pi has no key yet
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
for file in reader makerhome-reader.service; do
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

# The program, replaced in one step so that a running reader is not left with half a file.
install -m 0755 "$here/reader" /usr/local/bin/makerhome-reader.new
mv /usr/local/bin/makerhome-reader.new /usr/local/bin/makerhome-reader
say "installed /usr/local/bin/makerhome-reader"

# The settings and the key. The settings are root's and the reader's group reads them. Only the
# reader's user reads the key.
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
if [ -f "$folder/key" ]; then
	say "kept the key already in $folder/key"
elif [ -f "$here/key" ]; then
	install -o "$user" -g "$user" -m 0400 "$here/key" "$folder/key"
	say "installed $folder/key"
else
	say "there is no key yet: the reader shows that it is not set up until $folder/key is there"
fi
[ -f "$folder/key" ] && chown "$user":"$user" "$folder/key" && chmod 0400 "$folder/key"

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

# The service, started again so that an update takes effect.
install -m 0644 "$here/makerhome-reader.service" /etc/systemd/system/makerhome-reader.service
systemctl daemon-reload
systemctl enable makerhome-reader >/dev/null 2>&1
systemctl restart makerhome-reader
say "the reader's service is enabled and started; see it with: journalctl -u makerhome-reader -f"
