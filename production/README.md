# production

How MakerHome runs on a real host. Production runs the same containers as development, from the same pinned images, under `compose.yml` with `production/compose.yml` merged on top (`docs/design.md` D196, OPS-19, OPS-20).
This file is the install, from a bare host to the first system admin signed in (`docs/workflows.md` W-113), then covers updating, backups and going back.
Before the first real install, also work through [firstInstallChecks.md](firstInstallChecks.md).

| File | What it is |
|---|---|
| `compose.yml` | Production's own compose file, merged on top of the shared one. Its comments say why each line differs from development |
| `phpEntrypoint.sh` | The entrypoint of every PHP service: prepares Laravel's storage, then runs the service as the account that owns the checkout |
| `opcache.ini` | PHP's code cache in the server's and the frontend's PHP-FPM, which looks for a changed file once a minute |
| `opcachePreload.ini`, `preload.php` | PHP's preloading in the server's PHP-FPM: at its start it compiles Laravel's framework once |
| `site.conf.template` | The web server's site file: the two host names, the server's the default on 443 so the host's address reaches it, HTTPS with the host's certificates, the connector's listeners |
| `environment/makerhome.env.template` | The template of the host's one environment file, a section for each service that reads it, with no secret in it |
| `.gitignore` | Keeps `updateHistory`, the record `mh update` writes, and its lock out of git |
| [`goingBack.md`](goingBack.md) | Going back to the version an update left |
| [`lostServer.md`](lostServer.md) | Making a new host from the backups when the old one is gone |
| [`replacingTheMasterKey.md`](replacingTheMasterKey.md) | Replacing `MH_ENCRYPTION_KEY` |
| [`frontendKey.md`](frontendKey.md) | Giving the frontend a new key, and what an alert about its key means |
| [`hostThatRanEarlierCode.md`](hostThatRanEarlierCode.md) | Manual steps for a host that ran code from before certain changes |
| [`movingTheCheckout.md`](movingTheCheckout.md) | Moving an installed host's checkout to `/opt/makerhome` |
| [`firstInstallChecks.md`](firstInstallChecks.md) | What to check on the first real host |

## The host

| Where | What |
|---|---|
| `/opt/makerhome` | The checkout, owned by the service account `makerhome`, which runs every container and every `mh` command. It holds the code, its packages and the record of updates, and no other datum, so it can be cloned again. Inside the containers it is at the same path |
| `/etc/makerhome/makerhome.env` | The environment, one file, from which `production/compose.yml` hands each service only its own variables, named one by one (OPS-21). Folder `0750`, file `0640`, owned by root with the service account's group |
| `/etc/makerhome/certificates` | `server.crt` and `server.key` for the server's host name, `frontend.crt` and `frontend.key` for the frontend's |
| `/var/lib/makerhome/backups` | The mount point of the backup drive: another disk or a network drive, not the server's own disk (OPS-34) |
| Docker's volumes | The database, the server's storage, the stored files (`files`), the frontend's storage, the connector's sockets and the search engine's copy (`searchData`), in the project `makerhome-production` |
| `production/updateHistory` | One line for each `mh update`: when, the version it left, the version it reached, and who ran it, as the account at the terminal and the host (`admin as makerhome on app1`) |
| `production/updateHistory.lock` | The lock an `mh update` holds while it runs |

Every `docker compose` command is run in `/opt/makerhome` as the service account, and names both files and the environment file:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env <command>
```

Without the files Compose merges the development file, with its development keys and ports. Without the environment file every command is refused, since `MH_SEARCH_KEY` is then unset. `mh` names all three itself on a host that has `/etc/makerhome`, and runs there only as the service account. Run as another account, it runs itself again as the service account, `sudo -u makerhome -H` with the same arguments in the same folder, and where sudo refuses, sudo's refusal is shown as it is. On a host that still keeps the environment in six files, `server.env` and the rest, and not in the one file, `mh` refuses and prints the command that joins them into it.

Each system admin has a login of their own on the host, with their own key, and a sudo rule to run commands as the service account and as root (OPS-31). They run `/opt/makerhome/mh` from their own login, which switches to the service account by itself, or work as the service account with `sudo -iu makerhome`. Either way `mh` records each write as `<admin> as makerhome`.

## What the host needs

- Linux, with Docker Engine started at boot and the Compose plugin at 2.24.4 or later.
- git and openssl.
- Go, from Debian's package, which `mh update` builds the Go programs with (step 14).
- PHP's command line program, at the release `server/composer.json` requires, with the posix extension. `mh` uses it to hand each command to the server's container. The shell that runs `mh` must not hold `MH_ENCRYPTION_KEY`.
- The backup drive.
- Two host names, the server's (the API and the sign-in pages) and the frontend's, with a certificate for each (SEC-19). The host resolves both to its own address in `/etc/hosts`, so nothing running on it looks its own names up by DNS. The host's address answers the server too, as does any name the site file does not know, so hardware in the building reaches the server by the address (SEC-57).
- The tunnel's credential from the front's account (SEC-52, OPS-32).

## The install

### 1. The service account and the checkout

```
sudo useradd --create-home --shell /bin/bash makerhome
sudo usermod --append --groups docker,systemd-journal makerhome
sudo install -d -o makerhome -g makerhome /opt/makerhome
sudo -iu makerhome git clone <the repository's address> /opt/makerhome
sudo -u makerhome -H sh -c 'cd && for f in .bash_profile .bash_login .profile; do [ -e "$f" ] && break; done; echo "export COMPOSE_FILE=compose.yml:production/compose.yml COMPOSE_ENV_FILES=/etc/makerhome/makerhome.env" >> "$f"'
sudo -iu makerhome printenv COMPOSE_FILE COMPOSE_ENV_FILES
```

The `systemd-journal` group lets the account read the services' logs in the host's journal. The fifth line puts `COMPOSE_FILE` and `COMPOSE_ENV_FILES` in the profile the account's login shell reads first, so a bare `docker compose` names both files and the environment file. The last line must print `compose.yml:production/compose.yml`, then `/etc/makerhome/makerhome.env`. A shell opened without `-i` does not read the profile, so the commands here still name all three.

The service account gets no password and no key. The `docker` group is as good as root, so it is reached only through sudo.

For each system admin's own login, give the narrowest rule `mh` needs: running `mh` as the service account, and nothing else, with the very PHP program `mh` runs itself again with:

```
sudo sh -c 'p=$(php -r "echo PHP_BINARY;"); echo "<admin> ALL=(makerhome) $p /opt/makerhome/mh, $p /opt/makerhome/mh *" > /etc/sudoers.d/makerhome-<admin> && chmod 0440 /etc/sudoers.d/makerhome-<admin> && visudo -c'
```

`visudo -c` must say every file parsed OK. The admin then runs `/opt/makerhome/mh` from their own login; sudo asks for their own password. The other commands of this file run as the service account or as root, by the admin's own rule for those (OPS-31).

### 2. The backup drive

Add the drive to `/etc/fstab` at `/var/lib/makerhome/backups` with `nofail`, then:

```
sudo install -d /var/lib/makerhome/backups
sudo mount /var/lib/makerhome/backups
sudo touch /var/lib/makerhome/backups/.mh-backup-folder
sudo chown makerhome:makerhome /var/lib/makerhome/backups /var/lib/makerhome/backups/.mh-backup-folder
```

The marker goes on the mounted drive. With the drive missing there is no marker, and every backup is refused.

### 3. The environment and the certificates

```
sudo install -d -m 0750 -o root -g makerhome /etc/makerhome /etc/makerhome/certificates
sudo install -m 0640 -o root -g makerhome /opt/makerhome/production/environment/makerhome.env.template /etc/makerhome/makerhome.env
```

Fill in each empty value with `sudoedit /etc/makerhome/makerhome.env`. The template says what each value is, under the services that read it. The secrets:

| Value | Made with |
|---|---|
| `MH_ENCRYPTION_KEY`, and `MH_BACKUP_KEY`, a different one | `printf '1:%s\n' "$(openssl rand -hex 32)"`. Send a sealed copy of each off the premises before anything is stored under it (OPS-30) |
| `MH_DB_PASSWORD`, and `POSTGRES_PASSWORD`, a different one | `openssl rand -hex 24` |
| `MH_SESSION_STORE_KEY` | `openssl rand -hex 32` |
| `TUNNEL_TOKEN` | The tunnel's page in the front's account |
| `MH_SEARCH_KEY`, which the search engine is given as `TYPESENSE_API_KEY` | `openssl rand -hex 32` |

Leave `MH_FRONTEND_KEY`, `MH_CLIENT_ID` and `MH_CLIENT_SECRET` empty until step 8. Set `MH_FRONTEND_ORIGINS` to `https://<the frontend's host name>`, with more names separated by commas where the frontend has more than one.

The certificate is self-signed, made for fifty years, and names the server's host name, the frontend's, the public name where one is in front, and the host's address. One certificate may be both pairs, or each pair has its own. For one certificate:

```
sudo openssl req -x509 -nodes -newkey rsa:3072 -days 18262 -subj "/CN=<the server's host name>" -addext "subjectAltName=DNS:<the server's host name>,DNS:<the frontend's host name>,DNS:<the public name>,IP:<the host's address>" -keyout /etc/makerhome/certificates/server.key -out /etc/makerhome/certificates/server.crt
sudo cp /etc/makerhome/certificates/server.crt /etc/makerhome/certificates/frontend.crt
sudo cp /etc/makerhome/certificates/server.key /etc/makerhome/certificates/frontend.key
sudo chown root:makerhome /etc/makerhome/certificates/*
sudo chmod 0640 /etc/makerhome/certificates/*
```

Leave out the public name where none is in front. The four files are owned by root and read by the service account's group. The server reads `server.crt`, which `MH_SERVER_CERTIFICATE` names as `production/compose.yml` mounts it, and a key made for a device carries its fingerprint. A device set up by a scan or a typed line with the fingerprint pins this certificate (HW-4): when it is replaced, every such device is set up again, by a scan in the first hour or a reset and a scan.

### 4. The images, the packages and the server

As the service account (`sudo -iu makerhome`, then `cd /opt/makerhome`):

```
mkdir -p server/vendor referenceFrontend/vendor
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env build mh-server mh-composer
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer run-script pre-autoload-dump
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d mh-db mh-server mh-frontend
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan route:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan view:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan mh:catalogues:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan route:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan view:cache
```

The Composer tool writes only the two `vendor/` folders, which must exist before it first runs.

The last five build each app's routes and compiled views, and the server's compiled catalogue, into its storage, and `mh update` builds them again at every update. PHP's code cache here looks for a changed file once a minute ([`opcache.ini`](opcache.ini)), so a change to the checkout is served within a minute with no restart. The server preloads the framework when its PHP-FPM starts ([`preload.php`](preload.php)), and writes one line to its log with the number of files compiled and skipped; a preloaded file is read again only when PHP-FPM starts or reloads.

The configuration is never cached: once cached, Laravel's `env()` answers null, so a restart would no longer take a changed environment, which the key procedures rely on, and every secret of the environment would be written into a file.

`optimize:clear` is never run here, since it also empties the cache that holds sign-in waits and used codes: `route:clear` and `view:clear` remove the two caches alone, and `mh catalogues clear` the compiled catalogue.

### 5. The server's database account

Make the account the server connects as: it may create databases and is not a superuser. Type `MH_DB_PASSWORD` from the environment file at the prompt:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres
postgres=# CREATE ROLE makerhome LOGIN CREATEDB NOSUPERUSER;
postgres=# \password makerhome
postgres=# \q
```

### 6. The database and the disk probe

```
./mh db create makerhome
./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T mh-db psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction
./mh db status
```

`mh db create` makes the database `MH_DB` names and installs every migration and the token signing pair. If it stops at a migration, mend the cause and finish with `./mh db upgrade` and then `./mh signIn make-signing-key`, since the pair is made only at the end of a create that ran whole; without it every sign-in page answers an error. The disk probe needs the superuser, so `mh db disk-probe` prints its statements for `psql` to run (OPS-11). `mh db status` then ends with the database host's free disk. Until the probe is in, deferred steps and the restore test refuse.

Then work out the server's number of workers from this host's CPUs, memory and database:

```
sudo production/serverWorkers.sh "$(nproc)" "$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)" "$(docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T mh-db psql -U postgres -tAc 'SHOW max_connections')" /etc/makerhome/makerhome.env
```

`MH_SERVER_WORKERS` is the least of one and a half times the CPUs, the memory left after 3.3 GB for the rest of the host at 80 MB a worker, and PostgreSQL's connections less nineteen at three a worker. `MH_FRONTEND_CONCURRENCY` is that number less two, halved, so two pages loading at once leave two workers for the readers' checks. The script writes both into the environment file in place of the template's and prints how each was reached; step 7 starts the services with them. `mh update` does not work them out again: on a host whose CPUs, memory or database change, run the script again and start the services again with `up -d`.

### 7. Every service

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps
```

This starts everything but the tunnel's connector, which waits for step 10.

### 8. The first system admin and the frontend's client

```
./mh admin add <their email address> --name="<their name>"
./mh client add --for=<the new admin's person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/sign-in/return --frontend-key --own-sign-in-pages
```

The first prints the person's id and a one-time link (OPS-31). Printed before any frontend is registered, that link opens the server's own sign-in pages. The second prints the client's id, its secret and the frontend's key, once (API-13, API-17). Keep the key as you keep the server's secrets: it can try passwords. Put the three in the environment file as `MH_CLIENT_ID`, `MH_CLIENT_SECRET` and `MH_FRONTEND_KEY`, then:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-frontend
```

Now that the frontend is registered and up, run the first command again for the same admin. It prints a new link that opens on the website. Nothing is reset while they have no second factor, and the first link goes on working:

```
./mh admin add <their email address> --for=<the new admin's person id>
```

### 9. Signing in and the first settings

From the building's network, where both host names lead to this host, the new admin opens the second link, chooses a password on the website and is signed in; the home asks them to set up an authenticator app or a passkey there (W-113, W-107, W-109). Opened from the first link instead, it is the server's sign-in pages, where they set a password and an authenticator app, and Done on the recovery codes sends them to the frontend's home, `https://<the frontend's host name>/`, where they sign in. So the server's pages are reached only where no frontend is registered: a later admin's link, and a restored admin's, open on the website. Signed in, they switch to the admin pages, whose home lists what is still to be set (OPS-9). Set:

- the front's address header, the header the tunnel puts a person's address in (SEC-54);
- `frontSchemeHeader`, where the tunnel states the scheme in a header other than `X-Forwarded-Proto`; the frontend reads its own, `MH_FRONT_SCHEME_HEADER` in the environment file (SEC-18);
- the folder backup destination, on, with the folder `/var/lib/makerhome/backups` (OPS-34);
- the local disk storage plugin, on, with the folder `/var/lib/makerhome/files` (SEC-17);
- `alertTransport` and `alertDestination`, a message transport and a channel the system admins read. Until both are set no error alerts anybody (LOG-5);
- `buildingNetworkRanges`, the building's own address ranges, such as `192.0.2.0/24`, at most 32. No reader works until it names one (SEC-60);
- the Payment settings page: which payment plugin is offered at each checkout and which refunds each import source's payments (PAY-4, ADM-18). Nobody can pay at a checkout until it offers a plugin;
- each payment plugin's sandbox setting, which starts off. Leave it off on a site that takes real payments (OPS-6);
- the security events list's places, if it should post somewhere other than the alert place (SEC-28, QUE-4).

### 10. The tunnel

In the front's account, send the server's host name to `unix:/run/mhTunnel/server.sock` and the frontend's to `unix:/run/mhTunnel/frontend.sock` (OPS-28), and have the front itself turn every request over plain HTTP to both names into a redirect to HTTPS (SEC-18): it is required. Then start the connector:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env --profile tunnel up -d mh-tunnel
```

Only a command that names its profile starts it, so once stopped it stays stopped through every later `up -d`. It logs at level `fatal` only, since lower levels write a request's whole address, secrets included (LOG-3).

### 11. The first backup and restore test

```
./mh backup run
./mh backup restore-test
./mh backup status
```

From here the scheduler makes the nightly backup and tests a restore on its schedule (W-114).

### 12. A monitor outside

On a service that is not this host, ask `https://<the server's host name>/api/v1/health` every few minutes and alert the system admins unless the body is `{"status":"ok"}` (OPS-4, OPS-10). A failing server answers 200 with `{"status":"failing"}`, so the monitor must read the body, and alert on no answer too.

### 13. Search

The search engine started in step 7. Check it, then build its copy of the records:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps mh-search
./mh search rebuild
./mh search status
```

`mh search status` fails while the copy differs from the records. No backup carries the copy: if the engine will not start on its old data, remove its volume and rebuild.

### 14. Go

`mh update` builds each Go program of the checkout again with the host's Go whenever its folder changes: the camera barcode reader, which runs on this host, and the reader and the wall display, left in their `bin/` (OPS-5). As root:

```
sudo apt-get install -y golang-go
sudo -iu makerhome go version
```

Debian 13's package stays on Go 1.24, and each program's `go.mod` asks for a newer one (1.26). Go fetches the toolchain a `go.mod` asks for by itself (`GOTOOLCHAIN=auto`, its default) into the account's module cache, so the first build needs the network, and that is how Go is updated: a `go.mod` that asks for a newer one is followed at the next build. The camera barcode reader is installed as its own README says ([`referenceRTSPBarcodeReader/README.md`](../referenceRTSPBarcodeReader/README.md)).

The camera barcode reader pins the server's certificate when a camera's key is typed with the fingerprint the Hardware page shows. A key typed without one is checked against the host's own trust store. For such a key, where the server's certificate is self-signed, add it there before the camera is set up:

```
sudo install -m 0644 /etc/makerhome/certificates/server.crt /usr/local/share/ca-certificates/makerhome-server.crt && sudo update-ca-certificates
```

## Running

- Every service restarts `unless-stopped`, and Docker starts at boot, so everything comes back after a power cut (OPS-23).
- Take the system off the internet with `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env stop mh-tunnel`. The building's network still reaches it. Step 10's command puts it back.
- Logs go to the host's journal, tagged `makerhome/<container>`: `journalctl -t makerhome/makerhome-production-mh-server-1`. The level is in the line, not in the journal's priority, so search the line or use the log screen (LOG-7).
- The server's PHP answers as many requests at once as it has workers, `MH_SERVER_WORKERS` from install step 6, all started and kept ready, and the frontend's five (`dev/phpFpmRequestTemp.conf`). At PHP's limit of 128 MB a request, the server's workers can take 128 MB each and the frontend's five 640 MB; the folders that hold requests' bodies in memory are capped for 27 server workers and take memory only as they fill.
- The long worker's PHP may take 1 GB, since one import run reads a whole account's documents; the other workers may take 512 MB, since a nightly job reads a whole answer from an outside system; a request keeps 128 MB.
- Change the server's number of workers by running install step 6's script again, then `up -d`. The server and the frontend each also keep PHP's code cache, up to 384 MB of shared memory (`dev/phpIni.ini`).
- A file changed by hand in the checkout is served within a minute. A changed route or view needs its cache built again, with the commands of install step 4. A change under `server/vendor/` reaches the preloaded framework only once the server's PHP reloads, which refuses no request: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env kill -s USR2 mh-server`.
- Four workers run, and one `mh-long-worker` for long jobs such as imports. Change the number with `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --scale mh-worker=<number>`. Any later `up -d` without `--scale` brings back four, so add the same `--scale` to it. `mh update` keeps the number of workers, and brings `mh-long-worker` back to one.
- After replacing a certificate, which sets every device that pinned it up again (install step 3): `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-web nginx -s reload`.
- After making the server or the frontend again by hand, restart the web server last: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env restart mh-web`.
- Where another system still bills through the same payment company account, add the webhook address a payment plugin's page shows beside the existing one, never in its place (INT-9, MIG-18).

### Legacy hardware over plain HTTP

Only where the building has hardware that cannot speak HTTPS. This is not secure, and it is known not to be (`docs/design.md` SEC-68).

1. Keep the part of the network that hardware is on apart from the members' and visitors' networks, and let only that part reach this host's port 80.
2. On the Hardware page add the piece as a legacy reader, located at its door's area.
3. In Settings, set `legacyHardwareServerAddress` to `http://` and this host's address on that network, and turn on `legacyHardwarePlainHttpEnabled`. It is refused until step 2 is done.
4. Switch the reader on. Within its first hour, press Set up on its page, type its address and press Send. The page says whether it took the key; if not, Replace key sends a new one.
5. Where the reader keeps one address, open the key's page, untick the building's network and set that address as the key's one allowed network.

The Hardware page shows a red banner from step 3 on. Revoking or retiring the last legacy reader turns the setting off. Once no legacy hardware is left for good, an update removes the port.

## Updating

```
./mh update
./mh update --backup
./mh update --stop-workers
```

It names no person, from the menu or the terminal: its line in `production/updateHistory` names who ran it, as the account at the terminal and the host. It fetches first and reads what the pull brings (OPS-5):

- An update with no database migration stops nothing and refuses no request. It pulls, builds, installs the packages, builds again each Go program whose folder changed and restarts the camera barcode reader where it is installed, builds both apps' routes and views, and tells the workers to restart, each after its job. The server and the frontend serve the new code within a minute. A service whose image changed is made again on it. Where the pull changed the server's packages or the preload script, the server's PHP reloads in place. Where it changed `opcache.ini` or `opcachePreload.ini`, the server and the frontend are made again, and requests are refused while they start.
- An update with a database migration, brought by the pull or already waiting, first stops the connector and the door, then does the same. Before it migrates it lists each migration with the tables it changes, and what is running: the jobs the workers hold and the import runs in progress. The scheduler and the workers keep running. A job that writes to a table as it changes fails and is tried again, and an import run that fails is made good by its next run. It then migrates, runs `mh plugins waiting`, restarts the workers on the new code, and brings everything back up.
- `--stop-workers` stops the scheduler and the workers too, with the door, before the backup. It waits up to ten minutes for an import run in flight to finish. A job still running 90 seconds after the stop is ended, and an import run still going after ten minutes is ended and failed. An update with no migration ignores it.

`--backup` takes a backup before the pull, and the update stops there if it fails. It goes with `--stop-workers` in either order. Without it, the nightly backup is the one to go back to. Take one before an update that migrates on a day's data you cannot lose.

One update runs at a time.

If it fails after the pull, what it stopped stays stopped and it says so. Mend the cause and run `mh update` again to finish it, or go back. If a migration refuses because jobs wait under a name it changes, follow [goingBack.md](goingBack.md), Jobs waiting on a migration.

## Backups and restoring

The scheduler backs up nightly to the drive and tests a restore (W-114). By hand:

```
./mh backup run
./mh backup restore-test
./mh backup status
./mh backup decrypt <name> > file
```

A backup and a restore test name no person, as the scheduler's do; their log line names the account at the terminal and the host. A restore names the person it is made for, with `--for=<person id>`.

A backup is restored into a new database, never over the live one (OPS-35). Restoring is part of [going back](goingBack.md) and of [a lost server](lostServer.md).

## Going back

`mh update` prints the version it left. To return to it, follow [goingBack.md](goingBack.md).

## The reasons

The reasons behind production are in `docs/design.md` (D196, OPS-19 and the requirements named above) and `docs/threatReview.md`.
