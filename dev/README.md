# dev

Entrypoints and service configuration for the development containers. How the services fit together is written in `compose.yml`, and the rules for everything in this folder are in `docs/codingStandards.md`.

| File | What it is |
|---|---|
| `Dockerfile` | The one PHP image, in two stages: `base`, used everywhere, and `development`, which adds the debugger and Composer |
| `phpFpm.conf` | PHP-FPM's pool settings, loaded after the image's own |
| `xdebug.ini` | The debugger's settings, in the development stage only. It starts on request and calls the host on port 9103 |
| `serverEntrypoint.sh` | `mh-server`: installs both `vendor/` folders on a fresh checkout, then runs PHP-FPM |
| `schedulerEntrypoint.sh` | `mh-scheduler`: runs Laravel's scheduler, `artisan schedule:work` |
| `workerEntrypoint.sh` | `mh-worker`, `mh-webhook-worker` and `mh-import-worker`: runs a queue worker, `artisan queue:work`, with the arguments it is given |
| `phpEntrypoint.sh` | Every PHP service: prepares Laravel's storage on the service's own volume, then runs its command |
| `waitForServer.sh` | The scheduler and the worker: wait, saying so once, for `server/vendor/` and the tables they need |
| `site.conf` | The web server's site file: each app on an HTTPS port of its own (and by name over HTTP), served from its app's `public/` folder, and the connector's own listeners |
| `clearTunnelSockets.sh` | `mh-web`: removes the connector's sockets an unclean stop left behind, before nginx starts |
| `phpIni.ini` | PHP's settings in the base stage, production's included: no call's arguments in a trace, no version in a header, errors logged and never shown |
| `webCertificate.sh`, `certificate.conf` | Make the development certificate in `certificates/` when there is none, or none that covers `MH_DEV_ADDRESS`. It is never committed |

Start everything with `docker compose up -d`. Each app has an HTTPS port of its own: the reference frontend is <https://frontend.localhost:8191> and the server (the API and the sign-in pages) is <https://server.localhost:8192>. The web server tells the two apart by the port a request arrives on, so each answers whatever name or address the browser used; the two names still differ, so the two apps' cookies stay apart as they do in production. Over plain HTTP the web server answers on 8190, by name. PostgreSQL is on port 8432 of the host. By default these ports are published on the host's loopback address only.

## Reaching the development site from another computer

One variable, `MH_DEV_ADDRESS`, unset by default, publishes the web ports (8190, 8191 and 8192) on an address of this machine on its network in place of loopback. Docker Compose reads it when it reads `compose.override.yml`, from the shell or from Compose's own `.env` file beside `compose.yml`. That file is Compose's, ignored by git, and read only for this one name: neither app ever reads it, and both still take their settings from the environment the containers are given, with no `.env` of their own.

Unset, everything is as described above. Set, the two apps are <https://ADDRESS:8191> and <https://ADDRESS:8192>, from this machine and from any other that can reach the address, and every place that carries the site's address follows it: where the ports are published, the server's own address, the sign-in address the frontend is given, the development certificate (a new one is made, covering the address as well as the localhost names, when the one in `certificates/` does not, and the browser warns about it once more), the return addresses the sample data registers for the development frontend (its localhost ones as well), and `mh dev check-sign-in`. It is an IPv4 address; a loopback one is not registered as a return address, because the server refuses a loopback return address, and the commands say it cannot be used for signing in. PostgreSQL's port stays on loopback whatever is set, because the development database account is the cluster's superuser with a committed password. Inside the stack nothing changes: the frontend still reaches the API as `http://mh-web`.

With an address set, other machines can reach the site, and the sample admin signs in with the password `admin`, which everyone knows. `mh db load-samples` and `mh dev check-sign-in` say so in one line each time they run, and run all the same. Use it only on a network you trust, and only for as long as you need it.

Two things differ from the site by its names:

- Both apps share one host. A browser keeps cookies by host, whatever the port, so it sends each app's cookies to both ports. The two apps' cookies have different names, so nothing breaks, but the separation production has between the two is not there.
- A passkey cannot be made for a bare address, so try a second factor there with an authenticator app.

An example, with the machine at the made-up private address 192.0.2.1. Put one line in `.env` beside `compose.yml`:

```
MH_DEV_ADDRESS=192.0.2.1
```

then make the containers again (`docker compose up -d`) and load the samples again (`./mh db load-samples`) so the frontend's new return addresses are registered. The site is then <https://192.0.2.1:8191> (the frontend) and <https://192.0.2.1:8192> (the server). The ports listen on that address alone, so on this machine too the site is reached by the address, not by the localhost names. Delete the line and run `docker compose up -d` again to go back to loopback.

## Signing in on the development site

The development frontend signs people in as a registered client with its own integration key. The values are the ones `compose.override.yml` gives the `mh-frontend` container, and the sample data registers them on the server.

The development key passes on sign-ins: it is a first-party frontend's key, for the development client alone, so the frontend can sign people in on its own pages with no step by hand. Its text is in the repository, so anyone who can reach the server can call those operations with it, and try passwords through it: with `MH_DEV_ADDRESS` set, that is every machine on the network. `mh db load-samples` says so each time it runs. A development database made before the key could pass on sign-ins still holds the earlier development key: loading the samples revokes it, says so, and makes the new one, and `docker compose up -d mh-frontend` gives the frontend's container the new text from `compose.override.yml`.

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

`mh` runs as your own account and PHP-FPM as the web server's, and the signing pair is sealed in a folder only its maker can read; the server's entrypoint opens Laravel's storage folder to both when the container starts, which is why the restart is needed. The quickest way in is the sample admin: open <https://frontend.localhost:8191/>, press Sign in, and on the sign-in page type `admin` as the address and `admin` as the password, which that page takes on a development machine only. For an admin of your own, open the link `mh admin add` printed and choose a password, open <https://frontend.localhost:8191/>, press Sign in, sign in on <https://server.localhost:8192/signIn> with that address and password, and you are sent back to the frontend signed in. The browser warns about the development certificate on each of the two apps the first time.
