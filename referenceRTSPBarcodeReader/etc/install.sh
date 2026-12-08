#!/bin/sh
# Installs the MakerHome camera barcode reader on the server host, or updates it by hand. Run it as root from a
# folder that holds the built program and this folder's files:
#
#   rtspBarcodeReader                       the program, built for the host: beside this script, or in the
#                                           checkout's bin/ folder next to etc/ (bin/rtspBarcodeReader), so the
#                                           script runs from the checkout as it is
#   makerhome-rtsp-barcode-reader.service  the program's service
#   makerhome-rtsp-barcode-reader-reset    the command that resets the program on the host
#   settings.json                    optional: used only if the host has no settings yet
#
# It makes the program's user, with no login, installs ffmpeg, which reads the cameras' video, and
# espeak-ng, the speech command the settings name first, from the system's packages, and starts the
# service. It is safe to run again. It never overwrites a settings file or a key the host already has.
set -eu

user=makerhome-rtsp-barcode-reader
folder=/etc/makerhome-rtsp-barcode-reader
state=/var/lib/makerhome-rtsp-barcode-reader
here=$(cd "$(dirname "$0")" && pwd)

say() { echo "install: $*"; }
fail() { echo "install: $*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || fail "run it as root, with sudo"
for file in makerhome-rtsp-barcode-reader.service makerhome-rtsp-barcode-reader-reset; do
	[ -f "$here/$file" ] || fail "$file is not beside this script"
done
# The program: beside the script, or built into the checkout's bin/ folder next to etc/.
program="$here/rtspBarcodeReader"
[ -f "$program" ] || program="$here/../bin/rtspBarcodeReader"
[ -f "$program" ] || fail "rtspBarcodeReader is neither beside this script nor in ../bin/"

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
install -m 0755 "$program" /usr/local/bin/makerhome-rtsp-barcode-reader.new
mv /usr/local/bin/makerhome-rtsp-barcode-reader.new /usr/local/bin/makerhome-rtsp-barcode-reader
install -m 0755 "$here/makerhome-rtsp-barcode-reader-reset" /usr/local/sbin/makerhome-rtsp-barcode-reader-reset.new
mv /usr/local/sbin/makerhome-rtsp-barcode-reader-reset.new /usr/local/sbin/makerhome-rtsp-barcode-reader-reset
say "installed /usr/local/bin/makerhome-rtsp-barcode-reader, version $(/usr/local/bin/makerhome-rtsp-barcode-reader -version), and /usr/local/sbin/makerhome-rtsp-barcode-reader-reset"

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
install -m 0644 "$here/makerhome-rtsp-barcode-reader.service" /etc/systemd/system/makerhome-rtsp-barcode-reader.service
systemctl daemon-reload
systemctl enable makerhome-rtsp-barcode-reader >/dev/null 2>&1
systemctl restart makerhome-rtsp-barcode-reader
say "the service is enabled and started; see it with: journalctl -u makerhome-rtsp-barcode-reader -f"
if [ -n "$(ls -A "$state/keys" 2>/dev/null)" ]; then
	say "cameras are set up already: $(ls "$state/keys" | tr '\n' ' ')"
else
	say "no camera is set up: add one on the Hardware page as a camera barcode reader, then run: sudo makerhome-rtsp-barcode-reader -setUp"
fi
