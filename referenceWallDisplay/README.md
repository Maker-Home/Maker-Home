# referenceWallDisplay

A wall display for MakerHome: a TV on the wall that shows who's in the building, the sessions coming up, the entrance's Sign an agreement, or any web page. It's a Raspberry Pi with a screen, running one small Go program that holds the display's key and asks the member system what to show, and a full-screen browser that the program points at its own page, the site's hardware page or the web page. What it shows is picked on the server's Hardware page, not on the device.

[`docs/design.md`](../docs/design.md) HW-14 says what it must do, and [`standards.md`](standards.md) how it's written.

## Parts

- A Raspberry Pi 4 or 5 with Raspberry Pi OS Lite
- A 4K TV on HDMI, hung landscape or portrait; the page fits either way

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.1.0" -o bin/ ./cmd/...
```

On the server host `mh update` builds it again into the checkout's `bin/` whenever this folder changes.

Copy `bin/wallDisplay` and everything in `etc/` into one folder on the Pi, add your `settings.json` if you have one, and run:

```sh
sudo sh install.sh
```

Read it first; it's short. It makes two users with no login, one for the program and one for the browser, installs the program, the reset command, `cage` and Chromium, writes the browser's policy, turns screen blanking off, and starts both services and the path unit that restarts the browser when its screen changes.

Run it again to update by hand: it never overwrites the settings or a key already there. `journalctl -u makerhome-wall-display -f` shows what the program is doing.

The program restarts its own loop if it gets stuck, and systemd restarts the program if it stops, or stops telling systemd it's well for 30 seconds.

## Settings

`/etc/makerhome-wall-display/settings.json`, from [`etc/settings.example.json`](etc/settings.example.json). Every field is optional, and `{}` works.

| Field | What it does |
|---|---|
| `server` | The display's server, for good. Left out, it takes the server named by the first key it's set up with |
| `port` | The page's port on `127.0.0.1`, 8480 if left out |
| `hookPort` | The port the server tells it of a change on, on every address of the Pi, 8437 if left out. 0 turns it off |
| `site` | The website's address, such as `https://www.example.org`, where Sign an agreement is shown. Left out, that screen says no site is set |

## Hearing about changes

The display asks the server what to show every half minute or so. When something changes, the server also sends it a small signed message on `hookPort`, and the display checks it and asks straight away, so the TV follows in a second or two. The message decides nothing; the screen still only shows what the display read. The display tells the server the port, and the server sends to whatever address the display called from, so nobody types an address. The server has to be able to reach the Pi on that port, and the Pi has to be inside the building network set on the server. If it isn't, the Hardware page says so and the display just waits for its next read. [`standards.md`](standards.md) has the details.

## Setting it up

An admin adds it on the Hardware page as a wall display, and the page shows its key once. Then, over SSH:

```sh
sudo makerhome-wall-display -setUp
```

At "Key:", type the key, or the line the Hardware page shows: the key, the server's address and, where there is one, the server certificate fingerprint, which the display pins. It isn't shown as you type, and it's never taken from the command line. The display checks the key with the server, saves it where only the program can read it, says "Set up as Lobby display.", and the screen changes within ten seconds.

A display whose key still works won't take another; one whose key was revoked or replaced on its page in Hardware will. To move it to another server, or set it up from scratch:

```sh
sudo makerhome-wall-display-reset
```

It clears the key and the server the key named, and nothing else.

## What it shows

The display's page, reached from the Hardware page, picks one:

- **Who's here**: the count, and a tile for everyone with the photo they gave, or their initials where they gave none or are under 18 (the server only hands over adults' photos). A very long roster becomes names in columns. If the program hasn't had a good read for five minutes, the names and photos go and it says when it last updated.
- **Upcoming sessions**: the next two weeks, day by day, with "Members" beside sessions for members. A day that doesn't fit whole is left off.
- **Who's here and upcoming sessions**: both, split in half: side by side in landscape, one above the other in portrait.
- **Sign an agreement**: the entrance's signing page, drawn by the website at `<site>/hardware`. People scan their badge or pass with a camera or a desk scanner and type their name, so plug in a keyboard until an on-screen one is confirmed.
- **Web page**: any page by its `https://` address. Links and frames to other sites are blocked; the page's own pictures and scripts load.

The heading bar always shows the organization's logo and name from the server, and any current announcements shown to everyone sit in a band under it. It's dark only, in Manrope, sized to the screen so it looks the same on any TV.

| | Landscape | Portrait |
|---|---|---|
| Who's here | ![Who's here, landscape](screenshots/whosHere-landscape.png) | ![Who's here, portrait](screenshots/whosHere-portrait.png) |
| Upcoming sessions | ![Upcoming sessions, landscape](screenshots/upcomingSessions-landscape.png) | ![Upcoming sessions, portrait](screenshots/upcomingSessions-portrait.png) |
| Both | ![Both, landscape](screenshots/whosHereAndUpcomingSessions-landscape.png) | ![Both, portrait](screenshots/whosHereAndUpcomingSessions-portrait.png) |

The names, photos, logo and sessions are made up.

With no screen chosen, it says so. It also has its own screens for not set up (with the Pi's address), waiting for the clock, the server out of reach, a network the server doesn't take calls from, no site set, and a page that hasn't answered twice in a row ("Cannot reach the page"), which goes back to the page at its first answer.

## How the browser is pointed

The program writes the address to `/run/makerhome-wall-display/page` and the browser's allow-list, its own page plus that address's site, to the policy file it owns. `makerhome-kiosk-page.path` sees the change and restarts the browser, so the screen goes dark for a few seconds. The program opens the policy file when it starts, so one put back by hand is written again only after `systemctl restart makerhome-wall-display`; the installer restarts it. The browser keeps its profile in `/var/lib/makerhome-kiosk`, so Sign an agreement stays set up across restarts.

Chromium only writes new cookies to its profile every 30 seconds or so, and not when it's stopped. So leaving Sign an agreement, by a screen change or a reboot, waits until Chromium has written them, up to half a minute, and a browser set up just before is still set up after. Leaving any other screen is immediate. A power cut in that half minute still means scanning the QR code again.

For Sign an agreement, set the screen first, then set the display up as usual. The browser restarts on the site's set-up page; scan the QR code still on the Hardware page into it, or paste the same key. Replace key works the same way.

Each health report says what the browser shows and since when, a page not answering for longer than the key's pace, and the browser not running or restarted on its own. The Hardware page shows them.

## On the bench

Open `http://127.0.0.1:8480/` on the Pi itself, or forward it over SSH with `ssh -L 8480:127.0.0.1:8480 pi`, and open the same address on your laptop. Any other address is refused. To check by hand:

- Change the screen on the Hardware page, and the TV follows within a couple of seconds, or within half a minute with `hookPort` set to 0 or when it leaves Sign an agreement.
- Revoke the display, and it shows "Not set up" at its next read.
- Pull the network, and it says it can't reach the server within about twenty seconds.
- Stop the program with `sudo systemctl stop makerhome-wall-display`, and after five minutes the page empties the names on its own.
- Close Chromium with Alt+F4, and the service starts it again, and the Hardware page shows it restarted.
- Choose Web page, and the TV opens it within a few seconds; unplug its site, and after two checks it says it can't reach the page.

## The kiosk, to confirm

The browser's setup follows the vendors' pages below. Each point is to confirm on a real Pi:

- `cage` runs one program full screen with no desktop, and exits when it does, so the service restarts both: [cage's README](https://github.com/cage-kiosk/cage) and [Starting Cage on boot with systemd](https://github.com/cage-kiosk/cage/wiki/Starting-Cage-on-boot-with-systemd).
  To confirm: that `PAMName=login` gives it a seat on Raspberry Pi OS, and that it shows no cursor (the page also hides it).
- Chromium's flags, from [the list of switches](https://peter.sh/experiments/chromium-command-line-switches/) and [the run-time flags](https://www.chromium.org/developers/how-tos/run-chromium-with-flags/), are in `etc/makerhome-kiosk.service`.
  To confirm: each one on the Pi's version, and whether it needs `--ozone-platform=wayland` under `cage`.
- The package is `chromium` on current Raspberry Pi OS, `chromium-browser` on older: [Raspberry Pi's documentation](https://www.raspberrypi.com/documentation/computers/os.html). To confirm.
- The browser's managed policy blocks every address but the page's and its screen's site, gives that site the camera, and turns off the developer tools and file dialogs: [Chromium's policy list](https://chromeenterprise.google/policies/) and [Linux quick start](https://www.chromium.org/administrators/linux-quick-start/).
  To confirm: the folder each package reads, `/etc/chromium/policies/managed/` or `/etc/chromium-browser/policies/managed/`; that both files are read at the browser's restart; that `https://.host` holds the list to that one host; that a web page's own pictures and scripts from other sites still load; and that `VideoCaptureAllowedUrls` opens the camera without asking.
- The path unit restarts the browser on the program's write, from [`systemd.path`](https://www.freedesktop.org/software/systemd/man/latest/systemd.path.html). To confirm: that `PathChanged=` fires on the rename the program writes with; `PathModified=` is the fallback.
- `makerhome-kiosk-stop` finds the browser and the address it was started on from `cage`'s command line, `MAINPID` in [`systemd.service`](https://www.freedesktop.org/software/systemd/man/latest/systemd.service.html). Proved on the bench with Xvfb in place of `cage`. To confirm under `cage` on the Pi.
- The browser's faults come from `systemctl show -p ActiveState,NRestarts makerhome-kiosk`. To confirm: that the program's user may ask it under its hardening, and that a restart the path unit asks for does not count in `NRestarts`.
- Touch under `cage`, and an on-screen keyboard for typing a name. To confirm.
- The kiosk service has no `ProtectHome` or `PrivateTmp`. Hardening it further is to confirm against Chromium's own sandbox.
- Screen blanking off with `consoleblank=0` on the kernel's command line ([the kernel's parameters](https://www.kernel.org/doc/html/latest/admin-guide/kernel-parameters.html)) and `raspi-config nonint do_blanking 1` ([raspi-config](https://www.raspberrypi.com/documentation/computers/configuration.html)). To confirm.
