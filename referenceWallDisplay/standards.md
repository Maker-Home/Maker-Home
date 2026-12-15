# The reference wall display: standards

How the reference wall display is written. It is a Go program, as the reference reader is, and `referenceReader/standards.md` holds here section by section. This file names what does not apply and states only what differs. `docs/design.md` HW-14 says what the display must do.

## What holds as the reader's
- **What still comes from the project**, **Go**, **Logging** and the rules under **Tests** that are not about hardware hold as written, with "the display" for "the reader".
- **Setting up with the server's key** holds for the key the Hardware page shows, with these changes:
  - The key is typed on standard input by `makerhome-wall-display -setUp`, quietly, never scanned and never an argument. A command line with anything but the options is refused, and what was typed is never printed.
  - What is typed is the key alone, `mhk_`, 12 letters and digits, `_` and 32 letters and digits, or the key, one space and the server's address, and where the server's certificate is self-signed one more space and its SHA-256 fingerprint, 64 hexadecimal characters. The display tells a key from anything else by that form alone, in one function. Anything else, a fingerprint that is not 64 hexadecimal characters included, is not a key and is sent nowhere.
  - A key typed with a fingerprint is checked pinning it, as the reader pins, by `server.Transport`, and the fingerprint is kept with the server, so every later call pins it. The same address with another fingerprint is another server. A key with no fingerprint is checked against the device's trust store. The settings, where they fix the server, may fix its fingerprint beside it as `serverCertificateFingerprint`.
  - A display with no key, or whose key the server refuses, checks the key typed with `GET /api/v1/integrationKeys/current` at its server and saves it only on a 200. A display whose key works says it is already set up, and one whose key cannot reach its server says so, and neither changes anything nor sends the key typed.
  - A 401, or a display revoked or retired, says the key is not good and to ask for it to be shown again on the Hardware page. A 403 `addressNotAllowed` says it is not on the building's network.
- **What is kept on the Pi** holds, with the program's own names: the user `makerhome-wall-display`, `/etc/makerhome-wall-display/settings.json`, and the key and the server set-up learned in `/var/lib/makerhome-wall-display`, the server's file holding the address and, after one space, the fingerprint it is pinned by where there is one. There is no key loaded by hand.
- **The server's refusals** hold for the calls the display makes.
- **Hearing the server's hook** holds whole, with "the display" for "the reader" and these changes:
  - The display reads its state at once for a hook that passes: the key's own state, the screen's read and the health report, as at any step of the loop. One read at a time, one more after it where a hook came meanwhile, and no read sooner than a second after the last began. A hook never cuts short a wait the server's rate limit asked for.
  - The display sends the health report after each state read, to name its port and to say what its browser shows, `showing`, the address and since when. Its faults are `hookAddressRefused` of the part `hooks` while the server refuses the port, `pageNotAnswering` of the part `page` while the address has not answered for longer than the key's pace, `browserNotRunning` of the part `browser` while the kiosk service is not active, and `browserRestarted` of the part `browser` while it has restarted on its own since it was last started. The Hardware page shows them, and the display's own screen does not, since that screen is for the room. A failed report is logged once and changes nothing on the screen.
  - The heartbeat brings a change whose hook was lost within half the key's pace.
  - `internal/hooks` is a copy of the reader's, with the display's words. The two modules share no code, so a change to how a hook is checked is made in both.
  - The stand-in in `internal/apitest` keeps the port of the last health report at the address it came from, and `Tell` posts a signed `hardware.changed` there, as the server does.

## What does not apply
Pins, latches, scanners and inputs, the e-paper panel and its layouts, plugins, the stand-in server, faults in the health report but the hook's and the kiosk's, and updates from the server. The display is installed and updated by hand.

## Go
- One module, rooted at `referenceWallDisplay/`, with the standard library alone. It shares no code with the reader.
- It is built for Linux, where the device is.

## Layout

| Path | What it holds |
|---|---|
| `cmd/wallDisplay/` | The program: it reads the settings, opens the page's listener and runs the loop. `-setUp` takes the key from standard input, `-reset` clears what set-up saved |
| `internal/server/` | The one caller of the API: the heartbeat, which also checks a key at set-up, each screen's read, and the health report that names the hook's port |
| `internal/hooks/` | The server's hook: the secret worked out from the key, the check of a signature and its time, and the port it is taken at |
| `internal/screens/` | The layouts, one file and one template each, registered by the name the server sends; the program's own screens; the board that holds what is shown; and the loop, which resolves the screen to the browser's address |
| `internal/kiosk/` | The browser beside the program: the run file and the policy file it writes, the check of an address, and the kiosk service's state |
| `internal/page/` | The listener, the Host check, the headers, `/version`, and the files built into the program |
| `internal/settings/` | Reads the settings: `server`, `serverCertificateFingerprint`, `port`, `hookPort` and `site` |
| `internal/apitest/` | A stand-in for the API, for tests alone |
| `etc/` | The install script, the two services, the browser's start and stop scripts, the path unit that restarts it and the restart it runs, the reset command and the example settings |

## The listener
- The program serves the page on `127.0.0.1` and the settings' `port`, and takes the server's hook on every address and the settings' `hookPort` (Hearing the server's hook), and listens on nothing else. This replaces "the reader takes calls on one port".
- It answers only a request whose `Host` is `127.0.0.1:<port>` or `localhost:<port>`, and 421 to any other.
- It serves `/`, `/version` and the files under `/assets/`, and 404 for any other path. It serves only `GET` and `HEAD`, and 405 for any other method.
- Every answer, a refusal included, carries the content security policy, `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff` and `Cache-Control: no-store`.
- It reads no input: no form, no field, no query.

## The page
- The program draws the whole page with `html/template`, and every value goes through its escaping.
- The page has no link, form, field or picture, and no inline script or style. Its one stylesheet and one script are built into the program with `embed`.
- A layout is added by its file, its template and one `register` line. Nothing else changes.
- What a layout reads about people is dropped once its last good read is 300 seconds old by the monotonic clock. The page's script empties the elements marked `data-names` when no `/version` has answered for 300 seconds.
- `/version` rises whenever what `/` would draw changes, and never otherwise.

## Kept alive
- The service is `Type=notify`. The display tells the service manager it is ready once, when its loop runs and the page's own address answers, over the socket `NOTIFY_SOCKET` names.
- The display's own watchdog acts first. Every 10 seconds it looks at the loop's progress: each step, the state read, the screen's read and the health report, begins and ends as progress, whether or not the server answers. A loop that has made none within twice its pace, the heartbeat's or a longer wait the server's rate limit asked for, is restarted: its context ends, it has 10 seconds to end, and a new loop starts. A loop that ends by itself is started again too. Each restart is logged.
- The service manager's watchdog is second. The display tells it that it is alive every third of the watchdog's time, from `WATCHDOG_USEC`, 30 seconds in the unit, while a loop is restarted too, and withholds it only while it is not well: the page's own address not answering `/version`, the hook's listener, where it was opened, stopped, or a loop that did not end in time when it was restarted, which is left as it is and not started again. Becoming unwell and well again is logged once each.
- A display that says nothing for 30 seconds is killed, at once where it does not die within 10 seconds, and started again 5 seconds later, however often. Where nothing names a socket, as in a test, nothing is sent. `cmd/wallDisplay/watchdog.go` is a copy of the camera barcode reader's, with the display's words.

## The kiosk browser
- The browser never holds the key and never calls the API.
- The screen resolves to one address, in the loop alone: a layout the program registers to its own page; any other layout, Sign an agreement among them, to `<site>/hardware`; a web page to itself, checked again as an absolute `https` address with a host and no user; none, or a state of the program's own, to its own page. A screen of the site with no `site` set shows No site set for this display.
- The program writes the address to `/run/makerhome-wall-display/page`, world-readable and holding no secret, in one step, and first the allow-list to the policy file it owns: its own page and the address's origin, with the camera for that origin. Root's own policy file blocks every other address and turns off the developer tools and file dialogs. Both are written only when the address changes.
- A missing policy file does not stop the program. The unit names it with `-` in `ReadWritePaths`, and the program logs it once, never makes it, and writes the address all the same.
- A path unit restarts the browser when the address changes. The start script opens the program's page where the file holds anything but an `https` address or that page.
- An address other than the program's page is asked with `HEAD` at each step, any HTTP answer counting, a redirect included. After two checks in a row go unanswered the browser goes back to the program's page, which says it cannot reach the page, and to the address again at its first answer. Each way is logged once. The program's own screens and a fault's line name an address with no query. Where the server does not answer, the browser stays where it is while its page answers.
- It runs as its own user, `makerhome-kiosk`, which can read none of the program's files, inside `cage` on the screen's console. Its profile is kept in `/var/lib/makerhome-kiosk`, readable by that user alone, so a page of the site it was set up on stays set up.
- Chromium writes a change to its cookies within 30 seconds, and none at a stop or at SIGTERM. So the stop script, the kiosk service's `ExecStop`, waits for a browser on the site's hardware page until its cookie store is written, 31 seconds at most, then sends SIGTERM to the browser's own process. A browser on any other address is stopped at once.
- A time the display says, on its screens and in a fault's line, is in the organization's time zone, read with `readOrganization` at every screen, and the device's until it is read.
- The login prompt on that console is masked. SSH is the only way in.

## Tests
- The watchdog has tests: ready sent once and then the pet; the pet withheld while not well; a stuck loop restarted with the pet going on; a loop whose restart hangs stopping the pet; a page that does not answer and a stopped hook listener not well; a step as progress; and the unit's lines.
- `go test ./...` passes on any machine, with no Pi and no network, against the stand-in in `internal/apitest` over TLS.
- Each screen, each of the program's own screens, each refusal the loop meets, paging and its caps, the 300-second clear, set-up in each answer, the reset, and the listener's rules have a test.
- The kiosk has tests: the address each screen and state resolves to; the run file and the policy holding the address and its origin, written only on a change; a missing policy file logged once with the address still written; a page not answering after the pace, the browser sent back after two misses and to the page again at one answer, each way logged once; a fault's time in the organization's time zone; the browser's faults; the report carrying `showing` and each fault; and a `site` that is not an address refused.
- The hook has tests, in `internal/hooks`, in the loop and against the stand-in: the secret and a signature checked against the server's own fixture, byte for byte; a wrong signature, a time too old and too far ahead, another path, another method and a body too large each refused with nothing heard; a display with no key refusing every hook; a hook's read waiting a second after the last and out a rate limit's wait; the port reported, and a refused one sent again without it, with the fault, and offered after the hour; a port that cannot be taken; and a change at the stand-in reaching the display by its hook, with a heartbeat of ten minutes.
