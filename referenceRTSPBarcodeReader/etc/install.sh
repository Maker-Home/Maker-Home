#!/bin/sh
# Installs the MakerHome camera barcode reader on the server host as a user service of the service account,
# makerhome, or puts it in place again. Run it as that account, with no root, from the checkout:
#
#   sudo -iu makerhome sh /opt/makerhome/referenceRTSPBarcodeReader/etc/install.sh
#
# A system admin does two things as root once, before it: installs ffmpeg, which reads the cameras' video,
# and espeak-ng, the speech command the settings name first, and turns lingering on, so the account's
# services start at boot with no one signed in. It checks both and stops with those words where one is
# missing. It builds the program into the checkout's bin/ with go where bin/ holds none (mh update builds
# it again whenever its folder changes, and restarts the service), writes the service into the account's
# ~/.config/systemd/user/, and starts it. It is safe to run again. It never overwrites a settings file or a
# key the account already has.
set -eu

name=makerhome-rtsp-barcode-reader
here=$(cd "$(dirname "$0")" && pwd)
folder=$(cd "$here/.." && pwd)
program="$folder/bin/rtspBarcodeReader"
config="${XDG_CONFIG_HOME:-$HOME/.config}"
settings="$config/$name"
units="$config/systemd/user"
# A shell opened by sudo has no runtime folder, where the account's service manager listens.
XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
export XDG_RUNTIME_DIR

say() { echo "install: $*"; }
fail() { echo "install: $*" >&2; exit 1; }

[ "$(id -u)" != 0 ] || fail "run it as the service account, not as root: sudo -iu makerhome sh $here/install.sh"
[ "$(stat -c %u "$folder")" = "$(id -u)" ] || fail "run it as the account that owns the checkout, the service account: sudo -iu makerhome sh $here/install.sh"
[ -f "$here/$name.service" ] || fail "$name.service is not beside this script"

# The two steps root takes once.
for command in ffmpeg ffprobe espeak-ng; do
	command -v "$command" >/dev/null || fail "$command is not installed; as root, run once: apt-get install -y --no-install-recommends ffmpeg espeak-ng"
done
[ "$(loginctl show-user "$(id -un)" --property=Linger --value 2>/dev/null)" = yes ] || fail "lingering is off for $(id -un), so its services would not start at boot; as root, run once: loginctl enable-linger $(id -un)"
say "found $(command -v ffmpeg), $(command -v ffprobe) and $(command -v espeak-ng), and lingering on for $(id -un)"

# The program, built into the checkout's bin/ where it holds none, replaced in one step.
if [ -f "$program" ]; then
	say "kept the program already built, $program"
else
	command -v go >/dev/null || fail "go is not installed; as root, run once: apt-get install -y golang-go"
	mkdir -p "$folder/bin/.building"
	(cd "$folder" && GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -ldflags "-X main.version=$(git rev-parse --short=12 HEAD)" -o bin/.building/ ./cmd/...)
	mv "$folder/bin/.building/rtspBarcodeReader" "$program"
	rm -rf "$folder/bin/.building"
	say "built $program"
fi
say "the program is version $("$program" -version)"

# The settings, the account's alone. The program's own folder, for the keys and the server, is made by
# the service as ~/.local/state/makerhome-rtsp-barcode-reader.
install -d -m 0700 "$settings"
if [ -f "$settings/settings.json" ]; then
	say "kept the settings already in $settings/settings.json"
else
	echo '{}' >"$settings/settings.json"
	say "wrote empty settings in $settings/settings.json: the program takes the server named by the first key it is set up with"
fi
chmod 0600 "$settings/settings.json"

# The service, started again so that a change takes effect.
install -d -m 0755 "$units"
sed -e "s|@PROGRAM@|$program|g" "$here/$name.service" >"$units/$name.service.new"
chmod 0644 "$units/$name.service.new"
mv "$units/$name.service.new" "$units/$name.service"
systemctl --user daemon-reload
systemctl --user enable "$name" >/dev/null 2>&1
systemctl --user restart "$name"
say "the service is enabled and started; see it with: journalctl --user -u $name -f"
state="${XDG_STATE_HOME:-$HOME/.local/state}/$name"
if [ -n "$(ls -A "$state/keys" 2>/dev/null)" ]; then
	say "cameras are set up already: $(ls "$state/keys" | tr '\n' ' ')"
else
	say "no camera is set up: add one on the Hardware page as a camera barcode reader, then, as this account, run: $program -setUp"
fi
