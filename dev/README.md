# dev

Entrypoints and service configuration for the development containers. How the services fit together is written in `compose.yml`, and the rules for everything in this folder are in `docs/codingStandards.md`.

| File | What it is |
|---|---|
| `Dockerfile` | The one PHP image, in two stages: `base`, used everywhere, and `development`, which adds the debugger and Composer |
| `phpFpm.conf` | PHP-FPM's pool settings, loaded after the image's own |
| `xdebug.ini` | The debugger's settings, in the development stage only. It starts on request and calls the host on port 9103 |
| `serverEntrypoint.sh` | `mh-server`: installs both `vendor/` folders on a fresh checkout, then runs PHP-FPM |
| `schedulerEntrypoint.sh` | `mh-scheduler`: runs Laravel's scheduler, `artisan schedule:work` |
| `workerEntrypoint.sh` | `mh-worker` and `mh-webhook-worker`: runs a queue worker, `artisan queue:work`, with the arguments it is given |
| `phpEntrypoint.sh` | Every PHP service: prepares Laravel's storage on the service's own volume, then runs its command |
| `waitForServer.sh` | The scheduler and the worker: wait, saying so once, for `server/vendor/` and the tables they need |
| `site.conf` | The web server's site file: the two host names, each served from its app's `public/` folder, and the connector's own listeners |
| `clearTunnelSockets.sh` | `mh-web`: removes the connector's sockets an unclean stop left behind, before nginx starts |
| `phpIni.ini` | PHP's settings in the base stage, production's included: no call's arguments in a trace, no version in a header, errors logged and never shown |
| `webCertificate.sh`, `certificate.conf` | Make the development certificate in `certificates/` when there is none. It is never committed |

Start everything with `docker compose up -d`. The web server answers on <https://server.localhost:8191> (the API and the sign-in pages) and <https://frontend.localhost:8191> (the reference frontend), and on 8190 over HTTP. PostgreSQL is on port 8432 of the host. These ports are published on the host's loopback address only.

## Signing in on the development site

The development frontend signs people in as a registered client with its own integration key. The values are the ones `compose.override.yml` gives the `mh-frontend` container, and the sample data registers them on the server.

```
docker compose up -d
./mh db install --load-samples        A new, empty database: every migration, the token signing pair and the samples
./mh db load-samples                  A database that is already installed: the samples alone; loading them again changes nothing
                                      The samples include a system admin, admin@example.org, with the password admin
./mh signIn make-signing-key          A database installed before the signing pair was made at install; it makes none where one is in place
docker compose restart mh-server      After either of the two above that made the signing pair, so PHP-FPM can read it
./mh dev check-sign-in                Walk the sign-in round trip on this site as the sample admin, from the frontend to the
                                      portal and out again, and say whether each step worked. It checks from inside the
                                      stack, so it does not prove what a browser on the host sees of the certificate
./mh admin add <email> --name="<name>"   A system admin, with a one-time link that sets their password
```

`mh` runs as your own account and PHP-FPM as the web server's, and the signing pair is sealed in a folder only its maker can read; the server's entrypoint opens Laravel's storage folder to both when the container starts, which is why the restart is needed. The quickest way in is the sample admin: open <https://frontend.localhost:8191/>, press Sign in, and on the sign-in page type `admin` as the address and `admin` as the password, which that page takes on a development machine only. For an admin of your own, open the link `mh admin add` printed and choose a password, open <https://frontend.localhost:8191/>, press Sign in, sign in on <https://server.localhost:8191/signIn> with that address and password, and you are sent back to the frontend signed in. The browser warns about the development certificate on each of the two host names the first time.
