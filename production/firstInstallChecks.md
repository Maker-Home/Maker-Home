# First install checks

Nothing in this folder has been run on a real host yet. Tests read the files, and a test checks `mh update`'s steps without running them. On the first real install, walk [README.md](README.md) on a scratch host and see each of these.

| Check | What must be seen |
|---|---|
| The services stay up | After install step 7, `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps` shows every service running and none restarting, a minute later as well |
| A line reaches the journal | `journalctl -t makerhome/makerhome-production-mh-server-1` shows the server's lines, PHP-FPM's among them, and the scheduler's and a worker's tags show theirs. A line logged at `info` reads `info` in the line |
| The request log keeps no query | A sign-in link opened through the web server leaves a line in `mh-web`'s log with the path and no query string |
| The connector logs nothing of a request | With `mh-web` stopped, a page opened through the tunnel leaves no line in `journalctl -t makerhome/makerhome-production-mh-tunnel-1`, and the connector still starts at level `fatal` |
| The Composer tool | `mh update` installs both apps' packages with the checkout read only to the tool, and `docker compose ... run --rm mh-composer php -r 'var_dump(@fsockopen("mh-db", 5432));'` prints `bool(false)` |
| PHP-FPM listens on no port | `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-server php -r 'var_dump(@fsockopen("127.0.0.1", 9000));'` prints `bool(false)`, and so does `exec mh-scheduler php -r 'var_dump(@fsockopen("mh-server", 9000));'`; the server's pages still answer through mh-web |
| A restore | Install step 11's `mh backup restore-test` passes; the steps of [lostServer.md](lostServer.md) restore a backup into a new database the server then runs on; `mh backup restore-files` puts the stored files back into an emptied files volume, and a file kept before the backup opens |
| Going back | An update made to fail at its migrations is gone back from by [goingBack.md](goingBack.md), and the next `mh update` closes its line as abandoned and takes a backup of its own |
| mh switches to the service account | Run from a system admin's own login, `/opt/makerhome/mh db status` goes through sudo and runs as the service account; `mh update` chosen from the menu asks for no person and its line in `production/updateHistory` names `<admin> as makerhome` and the host; an account without the sudo rule sees sudo's own refusal |
| One update at a time | A second `mh update` started while one runs says an update is running, and stops and starts nothing |
| Plain HTTP is turned away | `http://<the server's host name>/signIn` and `http://<the frontend's host name>/`, opened from outside, get a redirect to https from the front itself (install step 10); with the front's redirect off for a moment, from the server and the frontend, with the status 308. No page is answered 200 over plain HTTP |
| An update resumed with no container | An update made to fail where mh-server is made again, then mended, is finished by `mh update` run again, with mh-server down when it starts |
| The scheduler's stream | With `/proc/1/fd/2` made unwritable to the service account, mh-scheduler stops at start, saying why, and is shown restarting |
| The plain port serves three calls and no page | From the building's network, `http://<the server's host name>/signIn` and `http://<the server's host name>/api/v1/people` are answered 404 by the web server, and a GET of `/api/v1/access/check` 403. A HEAD of `/api/v1/integrationKeys/current` is answered 403 `httpsRequired` by the server |
| Plain HTTP is off until it is turned on | With the setting off, a legacy reader's state read on port 80 is answered 403 `httpsRequired`, and the refusal alerts |
| Only legacy hardware is taken | With the setting on, a reader's key sent to port 80 is answered 403 `httpsRequired` and alerts, and a legacy reader's is answered |
| An HTTP/1.0 call is answered whole | A legacy reader's state read sent as HTTP/1.0 is answered in one piece, with a `Date` line, and the connection closes |
| The server sees a legacy reader's own address | Its state read on port 80 leaves the reader's own address in `mh-web`'s log, and its hook subscription on the hardware's page names that address |
| The plain port is not on the internet | No request through the tunnel reaches it: the three paths asked over `http://` from outside get the front's redirect |
| Go programs built by the update | With a change in `referenceRTSPBarcodeReader/` pulled, `mh update` run from a system admin's login builds it into its `bin/` and restarts the account's user service; with Go removed, it refuses before it stops anything, saying to install it |
| The camera barcode reader's unit | As the service account, `systemctl --user show makerhome-rtsp-barcode-reader -p ActiveState` reads `active`. From inside the service (a shell started with its rules, `systemd-run --user --pty -p <each line of its unit's hardening>`), `/run/docker.sock` cannot be opened, `/etc/makerhome/makerhome.env` cannot be read, and `systemctl --user status` fails. On the bench a camera's ffmpeg reads its video and espeak-ng speaks under the unit's system call filter |
