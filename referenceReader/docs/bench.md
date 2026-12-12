# The bench

`standInServer` answers in the member system's place: the access check, the read of who is calling, ending a session, updates, health reports, hooks, and the classes the real server plays on its own. It holds one piece of hardware, the bench reader, and takes any key it hasn't refused as that reader's. On the Pi, `sudo sh install.sh --standin` installs it as a service. It's for a bench only and never belongs on a reader at a real door. Its flags live in `/etc/default/makerhome-standin`:

| Flag | What it does |
|---|---|
| `-address https://localhost:8443` | The address a reader reaches the stand-in at, put after the key on `/bench/hardware`. Left out, the page shows the key alone |
| `-pages :8080` | Serves the bench pages on a plain port, including the presenter's page at `/bench` |
| `-releases folder -offers 0.4.0` | Serves releases from a folder, one folder for each version with its `program` and `statement`, and orders every reader to run that version |

With `-pages`, three plain pages are open to anyone on the network: `/bench` is the presenter's page, `/bench/hardware` shows the key that "Set up" made as text and as a QR code, and `/bench/readers` lists each reader the stand-in has heard from with its version and health. A phone won't trust the stand-in's home-made certificate, which is why the pages are on a plain port too; the API itself never is.

To set the bench reader up: press "Set up" on `/bench`, which makes a new key and opens it, and hold the phone up to the reader's scanner. The stand-in refuses every key it had from then on. "Revoke" refuses every key until you press "Set up" again.

The reader checks the stand-in's certificate like any other, so its authority goes in the Pi's trust store once:

```sh
sudo cp /var/lib/makerhome-standin/authority.pem /usr/local/share/ca-certificates/makerhome-standin.crt
sudo update-ca-certificates
```

To try the reader with no hardware at all, use the `typedLines` input and the `standIn` latch. [`benchChecklist.md`](benchChecklist.md) is the list to work through at a real door or machine.

## Scenes and cards

A scene is the stand-in acting as a real server for one place, such as the front door or the laser cutter. It starts in `frontDoor`.

1. Put `-pages :8080` in the stand-in's flags and `sudo systemctl restart makerhome-standin`. Set `"showAnswers": true` in the screen's settings, or answers only show on the light and the buzzer.
2. Open `http://<the Pi's address>:8080/bench` on a phone or laptop.
3. Press a scene's button, or scan its card. The screen names the scene at once and the new waiting screen follows within about ten seconds.
4. Scan cards from [`../demoCards.pdf`](../demoCards.pdf): `member`, then `member2` at the laser, `refuse`, and so on. Each card says what the screen should then show, and [`screens`](screens/README.md) has a picture of each.

| Scene | What it shows |
|---|---|
| `frontDoor` | Front door. The waiting screen has a QR code for the classes, and anyone scanned is let in |
| `laserFree` | Laser cutter. A scan opens a session until a set time, and scanning again or pressing Done ends it |
| `laserNeedsClass` | Laser, class needed. Every scan is refused as not certified, except `allow` |
| `printer` | 3D printer. Scanning again gives more time |
| `classInSession` | Class in session. The classroom door during Laser Basics |
| `laserOutOfService` | Laser out of service. The reader's own out of service screen, with every scan refused |
| `laserShort` | The laser with a session of one minute, to see a session end by itself |
| `serverSilent` | A server that doesn't answer. A scene card still works |
| `doorUnlocked` | A door the server keeps unlocked for a class |
| `ownWords` | A server that sends no waiting screen, so the reader shows the words in its own settings |

What you scan decides the answer. `refuse` is refused as not certified, `refuse-membershipLapsed` (or any other reason in the design) is refused with the stand-in's words for it, and `bare-membershipLapsed` with no words, so the reader shows its own. `overdue` is allowed at a door with "Payment overdue", and `allow` is allowed even in a scene that refuses everyone else. `caller-overLimit`, `caller-permissionMissing`, `caller-addressBlocked`, `caller-addressNotAllowed`, `caller-invalidArgument` and `caller-requestTooLarge` get that one refusal of the caller. A phone badge is `mb.v1.<who>.<anything>`: allowed as any member, refused as already used if the same text comes again, and with `who` as `expired` or `revoked` refused as the server refuses those; `newPhone` is allowed with "New phone enrolled". `scene:laserFree` plays that scene. `sudo systemctl kill -s USR1 makerhome-standin` puts the stand-in out of service, and again brings it back. The bench page also has buttons for out of service and for refusing the reader itself.

To add a scene, add it to the list in [`../internal/standin/scenes.go`](../internal/standin/scenes.go); its card, button and pictures follow. Then make the card page and the pictures again:

```sh
go generate ./internal/standin
REMAKE_SCREENS=1 go test ./internal/endtoend -run TestTheGallery
```

## Switching between servers

[`../etc/bench.sh`](../etc/bench.sh) points a bench Pi's reader at the stand-in or at the real server. It keeps two pairs of settings and key under `/etc/makerhome-reader/bench`, readable by root only, puts one in place and restarts the reader. It never prints a key, and it refuses to run if a pair is missing a file.

```sh
sudo sh bench.sh save real       # once, while the reader works against the real server
sudo sh bench.sh use standIn     # the stand-in
sudo sh bench.sh use real        # and back
sudo sh bench.sh show
```

The stand-in's pair is made by hand: its settings, with `"server": "https://localhost:8443"`, and a key go in `/etc/makerhome-reader/bench/standIn/` as `settings.json` and `key`. Each pair's settings must name its server. A key scanned in the first hour after the Pi started stands over every pair, so the script refuses to switch until `sudo makerhome-reader-reset` has cleared it. Before it switches it saves the settings and key in use back into their own pair, so a change made in between stays with that pair.
