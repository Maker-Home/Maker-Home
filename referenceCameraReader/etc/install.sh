#!/bin/sh
# Installs the MakerHome camera reader on the server host, or updates it by hand. Run it as root from a
# folder that holds the built program and this folder's files:
#
#   cameraReader                     the program, built for the host (bin/cameraReader)
#   makerhome-camera-reader.service  the program's service
#   makerhome-camera-reader-reset    the command that resets the program on the host
#   settings.json                    optional: used only if the host has no settings yet
#
# It makes the program's user, with no login, installs ffmpeg, which reads the cameras' video, and
# espeak-ng, the speech command the settings name first, from the system's packages, and starts the
# service. It is safe to run again. It never overwrites a settings file or a key the host already has.
set -eu

user=makerhome-camera-reader
folder=/etc/makerhome-camera-reader
state=/var/lib/makerhome-camera-reader
here=$(cd "$(dirname "$0")" && pwd)

say() { echo "install: $*"; }
fail() { echo "install: $*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "run it as root, with sudo"
for file in cameraReader makerhome-camera-reader.service makerhome-camera-reader-reset; do
	[ -f "$here/$file" ] || fail "$file is not beside this script"
done

# The user: no login, no home.
if id "$user" >/dev/null 2>&1; then
	say "the user $user is already there"
else
	useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$user"
	say "made the user $user, with no login"
fi

# The programs it runs as children, from the system's packages.
apt-get update
apt-get install -y --no-install-recommends ffmpeg espeak-ng
say "installed $(command -v ffmpeg), $(command -v ffprobe) and $(command -v espeak-ng)"

# The program and the reset command, each replaced in one step. Both are root's, and the program's user
# can write neither.
install -m 0755 "$here/cameraReader" /usr/local/bin/makerhome-camera-reader.new
mv /usr/local/bin/makerhome-camera-reader.new /usr/local/bin/makerhome-camera-reader
install -m 0755 "$here/makerhome-camera-reader-reset" /usr/local/sbin/makerhome-camera-reader-reset.new
mv /usr/local/sbin/makerhome-camera-reader-reset.new /usr/local/sbin/makerhome-camera-reader-reset
say "installed /usr/local/bin/makerhome-camera-reader, version $(/usr/local/bin/makerhome-camera-reader -version), and /usr/local/sbin/makerhome-camera-reader-reset"

# The settings, root's, read by the program's group alone. The program's own folder, for the keys and
# the server, is its user's alone.
install -d -o root -g "$user" -m 0750 "$folder"
if [ -f "$folder/settings.json" ]; then
	say "kept the settings already in $folder/settings.json"
elif [ -f "$here/settings.json" ]; then
	install -o root -g "$user" -m 0640 "$here/settings.json" "$folder/settings.json"
	say "installed $folder/settings.json"
else
	echo '{}' >"$folder/settings.json"
	say "wrote empty settings in $folder/settings.json: the program takes the server named by the first key it is set up with"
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

# The service, started again so that an update takes effect.
install -m 0644 "$here/makerhome-camera-reader.service" /etc/systemd/system/makerhome-camera-reader.service
systemctl daemon-reload
systemctl enable makerhome-camera-reader >/dev/null 2>&1
systemctl restart makerhome-camera-reader
say "the service is enabled and started; see it with: journalctl -u makerhome-camera-reader -f"
if [ -n "$(ls -A "$state/keys" 2>/dev/null)" ]; then
	say "cameras are set up already: $(ls "$state/keys" | tr '\n' ' ')"
else
	say "no camera is set up: add one on the Hardware page as a camera reader, then run: sudo makerhome-camera-reader -setUp"
fi
