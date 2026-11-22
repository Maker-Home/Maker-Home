# The reference wall display: standards

How the reference wall display is written. It is a Go program, as the reference reader is, and `referenceReader/standards.md` holds here section by section. This file names what does not apply and states only what differs. `docs/design.md` HW-14 says what the display must do.

## What holds as the reader's
- **What still comes from the project**, **Go**, **Logging** and the rules under **Tests** that are not about hardware hold as written, with "the display" for "the reader".
- **Setting up with the server's key** holds for the key the Hardware page shows, with these changes:
  - The key is typed on standard input by `makerhome-wall-display -setUp`, quietly, never scanned and never an argument. A command line with anything but the options is refused, and what was typed is never printed.
  - What is typed is the key alone, `mhk_`, 12 letters and digits, `_` and 32 letters and digits, or the key, one space and the server's address. The display tells a key from anything else by that form alone, in one function. Anything else is not a key and is sent nowhere.
  - A display with no key, or whose key the server refuses, checks the key typed with `GET /api/v1/integrationKeys/current` at its server and saves it only on a 200. A display whose key works says it is already set up, and one whose key cannot reach its server says so, and neither changes anything nor sends the key typed.
  - A 401, or a display revoked or retired, says the key is not good and to ask for it to be shown again on the Hardware page. A 403 `addressNotAllowed` says it is not on the building's network.
- **What is kept on the Pi** holds, with the program's own names: the user `makerhome-wall-display`, `/etc/makerhome-wall-display/settings.json`, and the key and the server set-up learned in `/var/lib/makerhome-wall-display`. There is no key loaded by hand.
- **The server's refusals** hold for the calls the display makes.

## What does not apply
Pins, latches, scanners and inputs, the e-paper panel and its layouts, plugins, demonstrations, the stand-in server, the health report, and updates from the server. The display is installed and updated by hand.

## Go
- One module, rooted at `referenceWallDisplay/`, with the standard library alone. It shares no code with the reader.
- It is built for Linux, where the device is.

## Layout

| Path | What it holds |
|---|---|
| `cmd/wallDisplay/` | The program: it reads the settings, opens the page's listener and runs the loop. `-setUp` takes the key from standard input, `-reset` clears what set-up saved |
| `internal/server/` | The one caller of the API: the heartbeat, which also checks a key at set-up, and each screen's read |
| `internal/screens/` | The layouts, one file and one template each, registered by the name the server sends; the program's own screens; the board that holds what is shown; and the loop |
| `internal/page/` | The listener, the Host check, the headers, `/version`, and the files built into the program |
| `internal/settings/` | Reads the settings |
| `internal/apitest/` | A stand-in for the API, for tests alone |
| `etc/` | The install script, the two services, the reset command and the example settings |

## The listener
- The program listens on `127.0.0.1` and the settings' port, and on nothing else. This replaces "the reader listens on no port".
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

## The kiosk browser
- The browser never holds the key and never calls the API. It opens only the program's own address.
- It runs as its own user, `makerhome-kiosk`, which can read none of the program's files, inside `cage` on the screen's console, with a profile made afresh at each start.
- The login prompt on that console is masked. SSH is the only way in.

## Tests
- `go test ./...` passes on any machine, with no Pi and no network, against the stand-in in `internal/apitest` over TLS.
- Each screen, each of the program's own screens, each refusal the loop meets, paging and its caps, the 300-second clear, set-up in each answer, the reset, and the listener's rules have a test.
