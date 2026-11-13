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
