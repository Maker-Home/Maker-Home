# dev

The development containers: the one PHP image, and the entrypoints and settings of each service. How the services fit together is written in `compose.yml` and `compose.override.yml`, and each file here opens with a comment that says why it exists. The rules for this folder are in `docs/codingStandards.md`, Containers.

## Running it

```
docker compose up -d                  Start the containers. The first start installs both apps' packages
./mh db install --load-samples        A new database: every migration, the token signing pair and the sample data
docker compose restart mh-server      Once, after the signing pair was made, so that PHP-FPM can read it
./mh dev check-sign-in                Walk signing in as the sample admin, and say whether each step worked
```

| What | Where |
|---|---|
| The reference frontend | <https://frontend.localhost:8191> |
| The server: the API and its own sign-in pages | <https://server.localhost:8192> |
| Both, by name, over plain HTTP | Port 8190 |
| PostgreSQL | Port 8432 |
| The debugger | It calls the host on port 9103 |

The web server tells the two apps apart by the port, so each answers whatever name or address the browser used. The two names still differ, so the apps' cookies stay apart as they do in production. The certificate is made on this machine and is never committed, so the browser warns about it once for each app. These ports are published on the host's loopback address only, until `MH_DEV_ADDRESS` says otherwise (below).

Restart the web server last. It looks up the server and the frontend once, at its own start. When either is made again afterwards, as `docker compose up -d` does after a setting changed, the web server may not reach it until `docker compose restart mh-web`.

On a database that is already installed, `./mh db load-samples` loads the samples alone, and loading them again changes nothing. `./mh signIn make-signing-key` makes the signing pair where an install has none, and makes none where one is in place.

## Signing in

Open <https://frontend.localhost:8191/>, press Sign in, and type `admin` as the address and `admin` as the password. That is the sample admin, who exists on a development machine only (`docs/design.md` OPS-37).

The frontend signs a person in on its own form (D199). It passes what was typed to the server under its own key, is given a one-time code, and exchanges the code for the person's token. The browser never visits the server's address. A sign-in lands on the member's home unless a page asked for it, and the switch in the header leads to the admin pages.

`./mh dev check-sign-in` walks the same path as a browser does and prints one line for each step: the form shown, the password taken, a signed-in page, and signing out. It stops at the first step that fails and names it. It checks from inside the stack, so it does not prove what a browser on the host sees of the certificate.

The sample data registers what this needs: the development frontend's client and its key, with the values `compose.override.yml` gives the `mh-frontend` container. The key passes on sign-ins, and its text is in the repository, so anyone who can reach the server can try passwords through it.

For an admin of your own, `./mh admin add <email> --name="<name>"` prints a one-time link. It opens on the server's own pages, where the person sets a password and a second factor. They then sign in on the frontend with that address and password.

## Reaching the site from another machine

One variable, `MH_DEV_ADDRESS`, does it (a second address is below). Set it to an IPv4 address of this machine on its network. Docker Compose reads it from the shell or from its own `.env` file beside `compose.yml`, which git ignores and neither app reads. Here the machine is at the made-up address 192.0.2.1:

```
MH_DEV_ADDRESS=192.0.2.1              The one line in .env
docker compose up -d                  Makes again each container whose settings changed
docker compose restart mh-web         Last, after the apps
./mh db load-samples                  Registers the frontend's return address at the new address
```

What it changes:

- The site is <https://192.0.2.1:8191> and <https://192.0.2.1:8192>, from this machine and from every machine that can reach the address. The ports listen on that address alone and no longer on loopback, so the localhost names stop answering.
- **Everyone who can reach it can sign in as the sample admin,** whose password everyone knows, and can try passwords through the development key. It is a development site with sample data only. Keep it so, set the address only on a network you trust, and take it out when you are done. `mh db load-samples` and `mh dev check-sign-in` say so in one line each time they run.
- The web server makes the certificate again, so that it covers the address as well as the localhost names, and the browser warns once more.
- PostgreSQL stays on loopback whatever is set: its development account is the cluster's superuser, with a committed password.
- Both apps share one host. A browser keeps cookies by host, whatever the port, so it sends each app's cookies to both. Their names differ, so nothing breaks, but the separation production has is not there.
- A passkey cannot be made for a bare address. Try a second factor there with an authenticator app.
- A loopback address cannot be used: the server refuses a loopback return address, and the commands say so.

Inside the stack nothing changes: the frontend still reaches the API as `http://mh-web`. To go back to loopback, delete the line, run `docker compose up -d` again, and restart the web server last.

### A second address

A machine on two networks can publish the site on both. Say it sits on the building's network at 192.0.2.1, where a reader on a bench reaches it, and on a private network at 192.0.2.1, where you reach it from elsewhere. Add a second line to `.env` and run the same four commands:

```
MH_DEV_ADDRESS=192.0.2.1
MH_DEV_SECOND_ADDRESS=192.0.2.1
```

The site then answers at both addresses, the certificate covers both, and you can sign in at either. Links to the server's own pages use the first. `MH_DEV_SECOND_ADDRESS` works only beside `MH_DEV_ADDRESS`: set alone, the web server does not start and the commands say why. Every address you publish makes the sample admin's known password reachable from that network.

## Plugins that reach the outside

A development site uses no plugin that reaches a real outside system. One that has a dev mode is the exception: here it reaches only its company's test account, such as a payment company's sandbox. Put the test account's keys in its settings, switch it on, and its page says "Dev mode". You cannot turn the mode off here, and a real server never uses it.

One machine can be allowed a plugin with no test account on purpose, such as the import of the real member records. Name it in `.env`, the same file as `MH_DEV_ADDRESS`, then run `docker compose up -d`:

```
MH_DEV_LIVE_PLUGINS=WildApricot        Plugin names, separated by commas
```

That plugin then reaches the real system from this machine, its page says "Allowed on this machine", and the log says so each time the site starts. A name that is no plugin is ignored, and the log says that too. `.env` is never committed, so no other machine gets the exception. A site with real records on it must not switch on any plugin that sends a message to a person. When you are done, delete the line and run `docker compose up -d` again.

## The files

| File | What it is |
|---|---|
| `Dockerfile` | The one PHP image, in three stages: `base`, used everywhere; `composer`, production's tool that installs packages; and `development`, which adds the debugger and Composer |
| `phpIni.ini` | PHP's settings in every stage: no call's arguments in a trace, no version in a header, errors logged and never shown |
| `phpFpm.conf` | PHP-FPM's pool settings for every PHP service |
| `phpFpmRequestTemp.conf` | The same for the two services that answer requests: a request's temporary files are kept in memory |
| `phpFpmServer.conf` | The same for the server alone: no body is read into files |
| `xdebug.ini` | The debugger, in the development stage only. It starts on request |
| `phpEntrypoint.sh` | Every PHP service: prepares Laravel's storage on the service's own volume, then runs its command |
| `serverEntrypoint.sh` | `mh-server`: installs both `vendor/` folders on a fresh checkout, then runs PHP-FPM |
| `schedulerEntrypoint.sh` | `mh-scheduler`: runs Laravel's scheduler, `artisan schedule:work` |
| `workerEntrypoint.sh` | The four workers, each on a queue of its own: runs `artisan queue:work` with the arguments it is given |
| `waitForServer.sh` | The scheduler and the workers: wait, saying so once, for `server/vendor/` and the tables they need |
| `site.conf` | The web server's site file: each app on an HTTPS port of its own, both by name over HTTP, and the listeners of the tunnel's connector |
| `clearTunnelSockets.sh` | `mh-web`: removes the connector's sockets that an unclean stop left behind, before nginx starts |
| `webCertificate.sh`, `certificate.conf` | Make the development certificate in `certificates/` when there is none, or none that covers `MH_DEV_ADDRESS` and `MH_DEV_SECOND_ADDRESS` |
