#!/bin/sh
# Installs the MakerHome wall display on a fresh Raspberry Pi OS Lite, or updates it by hand. Run it as
# root, over SSH, from a folder that holds the built program and this folder's files:
#
#   wallDisplay                     the program, built for the Pi (bin/wallDisplay)
#   makerhome-wall-display.service  the program's service
#   makerhome-kiosk.service         the kiosk browser's service
#   makerhome-kiosk-start           the script that starts the browser on the address the program wrote
#   makerhome-kiosk-stop            the script that stops the browser once it has written its cookies
#   makerhome-kiosk-page.path       restarts the browser when that address changes
#   makerhome-kiosk-page.service    the restart it runs
#   makerhome-wall-display-reset    the command that resets the display at the device
#   settings.json                   optional: used only if the Pi has no settings yet
#
# It makes two users with no login: makerhome-wall-display, the program's, which holds the key, and
# makerhome-kiosk, the browser's, which can read none of the program's files. It installs cage and
# Chromium from the system's packages, writes the browser's policy in two files, root's and the
# program's, turns screen blanking off, masks the login prompt on the screen's console, and starts both
# services and the path unit that restarts the browser when its screen changes. It is safe to run again.
# It never overwrites a settings file, a key or the browser's profile the Pi already has.
set -eu

user=makerhome-wall-display
kiosk=makerhome-kiosk
folder=/etc/makerhome-wall-display
state=/var/lib/makerhome-wall-display
here=$(cd "$(dirname "$0")" && pwd)

say() { echo "install: $*"; }
fail() { echo "install: $*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "run it as root, with sudo"
for file in wallDisplay makerhome-wall-display.service makerhome-kiosk.service makerhome-kiosk-start makerhome-kiosk-stop makerhome-kiosk-page.path makerhome-kiosk-page.service makerhome-wall-display-reset; do
	[ -f "$here/$file" ] || fail "$file is not beside this script"
done

# The two users: no login, no home.
for name in "$user" "$kiosk"; do
	if id "$name" >/dev/null 2>&1; then
		say "the user $name is already there"
	else
		useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$name"
		say "made the user $name, with no login"
	fi
done
# The browser's user opens the screen and the input devices through its session on the console; these
# groups are the fallback where the session does not grant them.
for group in video render input; do
	if getent group "$group" >/dev/null; then
		usermod -a -G "$group" "$kiosk"
	fi
done

# The kiosk browser and a font for the page, from the system's packages.
apt-get update
apt-get install -y --no-install-recommends cage fonts-dejavu-core
if apt-cache show chromium >/dev/null 2>&1; then
	apt-get install -y --no-install-recommends chromium
	policies=/etc/chromium/policies/managed
else
	apt-get install -y --no-install-recommends chromium-browser
	policies=/etc/chromium-browser/policies/managed
fi
chromium=$(command -v chromium || command -v chromium-browser || true)
[ -n "$chromium" ] || fail "Chromium was not installed"
say "installed cage and $chromium"

# The program and the reset command, each replaced in one step. Both are root's, and neither user can
# write them.
install -m 0755 "$here/wallDisplay" /usr/local/bin/makerhome-wall-display.new
mv /usr/local/bin/makerhome-wall-display.new /usr/local/bin/makerhome-wall-display
install -m 0755 "$here/makerhome-wall-display-reset" /usr/local/sbin/makerhome-wall-display-reset.new
mv /usr/local/sbin/makerhome-wall-display-reset.new /usr/local/sbin/makerhome-wall-display-reset
say "installed /usr/local/bin/makerhome-wall-display, version $(/usr/local/bin/makerhome-wall-display -version), and /usr/local/sbin/makerhome-wall-display-reset"

# The settings, root's, read by the program's group alone. The program's own folder, for the key and the
# server, is its user's alone.
install -d -o root -g "$user" -m 0750 "$folder"
if [ -f "$folder/settings.json" ]; then
	say "kept the settings already in $folder/settings.json"
elif [ -f "$here/settings.json" ]; then
	install -o root -g "$user" -m 0640 "$here/settings.json" "$folder/settings.json"
	say "installed $folder/settings.json"
else
	echo '{}' >"$folder/settings.json"
	say "wrote empty settings in $folder/settings.json: the display takes the server named by the first key it is set up with, on port 8480"
fi
chown root:"$user" "$folder/settings.json"
chmod 0640 "$folder/settings.json"
if [ -d "$state" ]; then
	say "kept the program's folder $state and what is in it"
else
	install -d -o "$user" -g "$user" -m 0700 "$state"
	say "made the program's folder $state"
fi
chown "$user":"$user" "$state"
chmod 0700 "$state"

# The page's port, as the settings give it.
port=$(sed -n 's/.*"port"[[:space:]]*:[[:space:]]*\([0-9][0-9]*\).*/\1/p' "$folder/settings.json" | head -n 1)
[ -n "$port" ] || port=8480

# The browser's managed policy, in two files. Root's: it blocks every address, with no developer tools and
# no file dialogs. The program's, which it writes when the screen changes: the addresses it may open,
# the program's page and the origin of the one address the screen names, and the origin given the camera.
# The program's starts with the program's page alone, and the address the browser starts on is cleared
# with it, so the two agree until the program writes both.
# Chromium reads the folder's files in the order of their names, and a later file overrides an earlier one
# for the same policy. Root's makerhome-wall-display.json sorts after the program's
# makerhome-wall-display-page.json, since '-' comes before '.', so nothing the program writes can lift
# root's blocklist or turn the developer tools or file dialogs back on. Keep that order if either is renamed.
install -d -m 0755 "$policies"
cat >"$policies/makerhome-wall-display.json" <<POLICY
{
  "URLBlocklist": ["*"],
  "DeveloperToolsAvailability": 2,
  "AllowFileSelectionDialogs": false
}
POLICY
chmod 0644 "$policies/makerhome-wall-display.json"
policy="$policies/makerhome-wall-display-page.json"
cat >"$policy" <<POLICY
{
  "URLAllowlist": ["http://127.0.0.1:$port"],
  "VideoCaptureAllowedUrls": []
}
POLICY
chown "$user":"$user" "$policy"
chmod 0644 "$policy"
rm -f /run/makerhome-wall-display/page
say "wrote the browser's policy in $policies: root's blocks every address, and the program's, $policy, opens http://127.0.0.1:$port until the screen names another page"

# Screen blanking off: on the console, by the kernel's command line, and for the desktop's own setting
# where raspi-config is there.
for cmdline in /boot/firmware/cmdline.txt /boot/cmdline.txt; do
	if [ -f "$cmdline" ]; then
		if grep -q 'consoleblank=0' "$cmdline"; then
			say "console blanking is already off in $cmdline"
		else
			sed -i '1 s/$/ consoleblank=0/' "$cmdline"
			say "turned console blanking off in $cmdline, from the next boot"
		fi
		break
	fi
done
if command -v raspi-config >/dev/null; then
	raspi-config nonint do_blanking 1 || say "raspi-config could not turn screen blanking off"
fi

# The login prompt on the screen's console is masked, so the screen shows only the browser.
systemctl mask getty@tty1.service >/dev/null 2>&1
systemctl stop getty@tty1.service >/dev/null 2>&1 || true
say "masked the login prompt on the screen's console; SSH is the way in"

# The scripts that start and stop the browser, root's.
install -d -m 0755 /usr/local/libexec
sed -e "s|@CHROMIUM@|$chromium|" -e "s|@PORT@|$port|" "$here/makerhome-kiosk-start" >/usr/local/libexec/makerhome-kiosk-start
chmod 0755 /usr/local/libexec/makerhome-kiosk-start
install -m 0755 "$here/makerhome-kiosk-stop" /usr/local/libexec/makerhome-kiosk-stop

# The services and the path unit, started again so that an update takes effect. The browser's profile in
# /var/lib/makerhome-kiosk is kept.
sed -e "s|@POLICY@|$policy|g" "$here/makerhome-wall-display.service" >/etc/systemd/system/makerhome-wall-display.service
install -m 0644 "$here/makerhome-kiosk.service" /etc/systemd/system/makerhome-kiosk.service
install -m 0644 "$here/makerhome-kiosk-page.path" /etc/systemd/system/makerhome-kiosk-page.path
install -m 0644 "$here/makerhome-kiosk-page.service" /etc/systemd/system/makerhome-kiosk-page.service
chmod 0644 /etc/systemd/system/makerhome-wall-display.service
systemctl daemon-reload
systemctl enable makerhome-wall-display makerhome-kiosk makerhome-kiosk-page.path >/dev/null 2>&1
systemctl restart makerhome-wall-display
systemctl restart makerhome-kiosk-page.path
systemctl restart makerhome-kiosk
say "both services and the path unit are enabled and started; see them with: journalctl -u makerhome-wall-display -u makerhome-kiosk -f"
if [ -f "$state/key" ]; then
	say "the display is set up already"
else
	say "the display is not set up: add it on the Hardware page as a wall display, then run: sudo makerhome-wall-display -setUp"
fi
