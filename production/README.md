# production

How MakerHome runs on a real host: the same pinned images as development, under `compose.yml` with `production/compose.yml` merged on top (OPS-19). This folder holds that compose file, the template of the host's one environment file, `environment/makerhome.env.template` (OPS-21), the files the compose file mounts, and this page.

Every `docker compose` command runs in `/opt/makerhome` as the service account and names both files and the environment file; without them Compose merges the development file. `mh` names all three itself and switches to the service account through sudo (OPS-31).

## What the host needs

- Linux with Docker Engine started at boot and the Compose plugin 2.24.4 or later; git and openssl; Go from Debian's package, `sudo apt-get install -y golang-go`, which `mh update` builds the Go programs with (OPS-5). Go fetches the toolchain each `go.mod` asks for, so the first build needs the network.
- PHP's command line program at the release `server/composer.json` requires, with the posix extension. The shell that runs `mh` must not hold `MH_ENCRYPTION_KEY`.
- The service account `makerhome`, with no password and no key, which owns the checkout at `/opt/makerhome` and runs every container; a login and a sudo rule for each system admin (OPS-31).
- The backup drive, another disk or a network drive, at `/var/lib/makerhome/backups` (OPS-34).
- The one environment file, `/etc/makerhome/makerhome.env`, from the template: folder `0750`, file `0640`, owned by root with the service account's group.
- Two host names, the server's (the API and the sign-in pages) and the frontend's, each with a certificate in `/etc/makerhome/certificates` (SEC-19). The host resolves both to its own address in `/etc/hosts`; its address answers the server too, for hardware in the building (SEC-57).
- The tunnel's credential from the front's account (OPS-32).

## Install

### 1. The service account and the checkout

```
sudo useradd --create-home --shell /bin/bash makerhome
sudo usermod --append --groups docker,systemd-journal makerhome
sudo install -d -o makerhome -g makerhome /opt/makerhome
sudo -iu makerhome git clone <the repository's address> /opt/makerhome
sudo -u makerhome -H sh -c 'cd && for f in .bash_profile .bash_login .profile; do [ -e "$f" ] && break; done; echo "export COMPOSE_FILE=compose.yml:production/compose.yml COMPOSE_ENV_FILES=/etc/makerhome/makerhome.env" >> "$f"'
sudo -iu makerhome printenv COMPOSE_FILE COMPOSE_ENV_FILES
```

The last line must print `compose.yml:production/compose.yml`, then `/etc/makerhome/makerhome.env`. Then each system admin's login gets its rule to run `mh` as the service account, and `visudo -c` must say every file parsed OK:

```
sudo sh -c 'p=$(php -r "echo PHP_BINARY;"); echo "<admin> ALL=(makerhome) $p /opt/makerhome/mh, $p /opt/makerhome/mh *" > /etc/sudoers.d/makerhome-<admin> && chmod 0440 /etc/sudoers.d/makerhome-<admin> && visudo -c'
```

### 2. The backup drive

Add the drive to `/etc/fstab` at `/var/lib/makerhome/backups` with `nofail`, then put the marker on the mounted drive; without it every backup is refused:

```
sudo install -d /var/lib/makerhome/backups
sudo mount /var/lib/makerhome/backups
sudo touch /var/lib/makerhome/backups/.mh-backup-folder
sudo chown makerhome:makerhome /var/lib/makerhome/backups /var/lib/makerhome/backups/.mh-backup-folder
```

### 3. The environment and the certificates

```
sudo install -d -m 0750 -o root -g makerhome /etc/makerhome /etc/makerhome/certificates
sudo install -m 0640 -o root -g makerhome /opt/makerhome/production/environment/makerhome.env.template /etc/makerhome/makerhome.env
```

Fill in each empty value with `sudoedit /etc/makerhome/makerhome.env`; the template says what each is. `MH_ENCRYPTION_KEY` and `MH_BACKUP_KEY`, two different keys, are each `printf '1:%s\n' "$(openssl rand -hex 32)"`, and a sealed copy of each goes off the premises before anything is stored under it (OPS-30). `MH_DB_PASSWORD` and `POSTGRES_PASSWORD`, different, are `openssl rand -hex 24`; `MH_SESSION_STORE_KEY` and `MH_SEARCH_KEY` are `openssl rand -hex 32`; `TUNNEL_TOKEN` is from the tunnel's page in the front's account; `MH_FRONTEND_ORIGINS` is `https://<the frontend's host name>`. Leave `MH_FRONTEND_KEY`, `MH_CLIENT_ID` and `MH_CLIENT_SECRET` empty until step 8.

Make the certificate, self-signed, naming the server's host name, the frontend's, the public name where one is in front, and the host's address:

```
sudo openssl req -x509 -nodes -newkey rsa:3072 -days 18262 -subj "/CN=<the server's host name>" -addext "subjectAltName=DNS:<the server's host name>,DNS:<the frontend's host name>,DNS:<the public name>,IP:<the host's address>" -keyout /etc/makerhome/certificates/server.key -out /etc/makerhome/certificates/server.crt
sudo cp /etc/makerhome/certificates/server.crt /etc/makerhome/certificates/frontend.crt
sudo cp /etc/makerhome/certificates/server.key /etc/makerhome/certificates/frontend.key
sudo chown root:makerhome /etc/makerhome/certificates/*
sudo chmod 0640 /etc/makerhome/certificates/*
```

A device set up with the certificate's fingerprint pins it (HW-4): replacing the certificate means setting every such device up again.

### 4. The images, the packages and the server

As the service account (`sudo -iu makerhome`, then `cd /opt/makerhome`):

```
mkdir -p server/vendor referenceFrontend/vendor
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env build mh-server mh-composer
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer run-script pre-autoload-dump
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build mh-db mh-server mh-frontend
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan package:discover
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan route:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan view:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan mh:catalogues:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan route:cache
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan view:cache
```

Never run `config:cache`, which would stop a restart taking a changed environment, or `optimize:clear`, which empties the cache of sign-in waits.

### 5. The server's database account

Type `MH_DB_PASSWORD` at the prompt:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres
postgres=# CREATE ROLE makerhome LOGIN CREATEDB NOSUPERUSER;
postgres=# \password makerhome
postgres=# \q
```

### 6. The database, the disk probe and the number of workers

```
./mh db create makerhome
./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T mh-db psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction
./mh db status
sudo production/serverWorkers.sh "$(nproc)" "$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)" "$(docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T mh-db psql -U postgres -tAc 'SHOW max_connections')" /etc/makerhome/makerhome.env
```

If `mh db create` stops at a migration, mend the cause, then run `./mh db upgrade` and `./mh signIn make-signing-key`. The script writes `MH_SERVER_WORKERS` and `MH_FRONTEND_CONCURRENCY` into the environment file from this host's CPUs, memory and database connections.

### 7. Every service

Everything but the tunnel's connector starts; that waits for step 10.

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps
```

### 8. The first system admin and the frontend's client

```
./mh admin add <their email address> --name="<their name>"
./mh client add --for=<the new admin's person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/sign-in/return --frontend-key --own-sign-in-pages
```

The first prints the person's id and a one-time link (OPS-31); the second prints the client's id, its secret and the frontend's key, once (API-17). Put the three in the environment file as `MH_CLIENT_ID`, `MH_CLIENT_SECRET` and `MH_FRONTEND_KEY`, make the frontend again, and print the admin a link that opens on the website:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-frontend
./mh admin add <their email address> --for=<the new admin's person id>
```

### 9. Signing in and the first settings

From the building's network the admin opens the link, chooses a password and sets up an authenticator app or a passkey (W-113). Signed in, the admin home lists what is still to be set (OPS-9). Set:

- the front's address header (SEC-54), and `frontSchemeHeader` where the tunnel states the scheme in a header other than `X-Forwarded-Proto`; the frontend reads its own, `MH_FRONT_SCHEME_HEADER` in the environment file (SEC-18);
- the folder backup destination, on, with the folder `/var/lib/makerhome/backups` (OPS-34);
- the local disk storage plugin, on, with the folder `/var/lib/makerhome/files` (SEC-17);
- `alertTransport` and `alertDestination`: until both are set no error alerts anybody (LOG-5);
- `buildingNetworkRanges`, the building's own address ranges: no reader works until it names one (SEC-60);
- on the Payment settings page, which payment plugin each checkout offers (PAY-4), each plugin's sandbox setting left off on a site that takes real payments (OPS-6);
- the security events list's places, where it should post somewhere other than the alert place (SEC-28).

### 10. The tunnel

In the front's account, send the server's host name to `unix:/run/mhTunnel/server.sock` and the frontend's to `unix:/run/mhTunnel/frontend.sock` (OPS-28), and have the front itself turn every request over plain HTTP to both names into a redirect to HTTPS (SEC-18): it is required. Then start the connector, which only a command that names its profile starts, so once stopped it stays stopped through every later `up -d`:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env --profile tunnel up -d mh-tunnel
```

### 11. Search

```
./mh search rebuild
./mh search status
```

### 12. A monitor outside

On a service that is not this host, ask `https://<the server's host name>/api/v1/health` every few minutes and alert the system admins on no answer and unless the body is `{"status":"ok"}`: a failing server answers 200 with `{"status":"failing"}` (OPS-4, OPS-10).

### 13. The first backup and the restore test

From here the scheduler backs up nightly and tests a restore on its schedule (W-114).

```
./mh backup run
./mh backup restore-test
./mh backup status
```

## Run

- Every service restarts `unless-stopped` and Docker starts at boot, so everything comes back after a power cut (OPS-23).
- Off the internet: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env stop mh-tunnel`; the building's network still reaches the system, and step 10's command puts it back.
- Logs go to the host's journal, tagged `makerhome/<container>`: `journalctl -t makerhome/makerhome-production-mh-server-1`. The level is in the line, not in the journal's priority (LOG-7).
- Four workers run, and one `mh-long-worker` for long jobs such as imports. `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --scale mh-worker=<number>` changes the number; a later `up -d` without `--scale` brings back four, and `mh update` keeps the number.
- When the host's CPUs, memory or database connections change, run step 6's script again, then `up -d`.
- A file changed by hand in the checkout is served within a minute; a changed route or view needs step 4's cache commands. After a change under `server/vendor/`: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env kill -s USR2 mh-server`. After replacing a certificate: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-web nginx -s reload`. After making the server or the frontend again by hand, restart the web server last: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env restart mh-web`.
- The camera barcode reader runs on this host, installed as `referenceRTSPBarcodeReader/README.md` says, and `mh update` builds it again when its folder changes (HW-18). For a camera whose key is typed without the certificate's fingerprint, first run `sudo install -m 0644 /etc/makerhome/certificates/server.crt /usr/local/share/ca-certificates/makerhome-server.crt && sudo update-ca-certificates`.
- Where another system still bills through the same payment company account, add the webhook address a payment plugin's page shows beside the existing one, never in its place (INT-9).
- To move the checkout: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env --profile tunnel stop`, `sudo mv` the folder, then in the new folder `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate` and step 10's command. The volumes, the drive and `/etc/makerhome` stay where they are.

### Legacy hardware over plain HTTP

Only where the building has hardware that cannot speak HTTPS; it is not secure (SEC-68). The host's port 80 carries legacy hardware's three calls and nothing else.

1. Keep the hardware's part of the network apart from the members' and visitors' networks, and let only that part reach this host's port 80.
2. On the Hardware page add the piece as a legacy reader, located at its door's area.
3. In Settings, set `legacyHardwareServerAddress` to `http://` and this host's address on that network, and turn on `legacyHardwarePlainHttpEnabled`.
4. Switch the reader on. Within its first hour, press Set up on its page, type its address and press Send; if the page says it did not take the key, Replace key sends a new one.
5. Where the reader keeps one address, open the key's page, untick the building's network and set that address as the key's one allowed network.

Revoking or retiring the last legacy reader turns the setting off.

## Update

```
./mh update
./mh update --backup
./mh update --stop-workers
```

`mh update` pulls, installs the packages, builds the Go programs whose folders changed and both apps' routes and views, and restarts the workers (OPS-5). An update with no database migration stops nothing; one with a migration stops the connector and the door first, migrates, runs `mh plugins waiting` and brings everything back. `--backup` takes a backup before the pull and stops there if it fails; without it the nightly backup is the one to go back to. `--stop-workers` stops the scheduler and the workers too, waiting up to ten minutes for an import run in flight. It refuses before anything stops while another update runs, where Go is not installed, and where the checkout is on no branch, as going back leaves it. Its line in `production/updateHistory` names who ran it, as the account at the terminal and the host.

If it fails after the pull, what it stopped stays stopped and it says so: mend the cause and run `./mh update` again, or go back. Run again with every service stopped, it resumes the unfinished line and takes no second backup; anywhere else it closes that line as abandoned, runs as an update of its own, and starts a connector the abandoned update stopped. A backup is restored by the version of the code that made it (OPS-35), so keep that version to hand.

### Going back

`mh update` prints the version it left, and the last line of `production/updateHistory` says whether it took a backup; otherwise the backup to go back to is the newest `database-<time>-<batch>.mhbk` on the drive made before that time. Whatever was written after that backup is lost.

1. Stop what writes, and the door: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env stop mh-web mh-scheduler mh-worker mh-long-worker`.
2. `git diff --name-only <the version left> HEAD -- server/database/migrations` lists the migrations the update brought, and `./mh db status` those still pending. Where every one it brought is still pending, or the update stopped before it printed "Applying the pending migrations", the database is as the old code left it: do step 4, then step 6, and restore nothing.
3. Otherwise, while the code still matches the live database, make an empty database and restore into it, never over the live one (OPS-35); then set `MH_DB` in the environment file to the new database and install the disk probe in it, with step 6's command and the new name.

   ```
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres -c 'CREATE DATABASE <a new database name> OWNER makerhome'
   ./mh backup restore <the backup's name> --into=<the new database name> --for=<person id>
   ```

4. Put the code back, `git checkout <the version left>`, and run step 4's commands again, from `build` on.
5. Start the server alone on the restored database, `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate mh-server`, and put the stored files back: `./mh backup restore-files <the backup's name> --for=<person id>`. It needs the backup's size free on the host's disk plus the disk margin, and can be run again. `./mh files unrecorded` then names each file kept since the backup, which no record names.
6. Start everything on the old code: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate`, with `--scale mh-worker=<number>` where another number than four ran, and step 10's command where the update stopped the connector. The database the update migrated is kept until it is dropped on purpose.

To come forward later, put the branch back on the version left and update: `git checkout -B <the branch the host follows> <the version left>`, then `./mh update`. Where the migration refused because jobs wait under a name it changes (OPS-11), start the workers alone in step 6, `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate mh-worker mh-long-worker`, until `SELECT count(*) FROM jobs` in the database prints 0, then come forward.

## Back up and restore

The scheduler backs up the database, the audit trail's copy and the stored files to the drive every night, sealed with the backup key, and tests a restore on its schedule (OPS-3, W-114). By hand:

```
./mh backup run
./mh backup restore-test
./mh backup status
./mh backup decrypt <name> > file
```

A backup is restored into a new database, never over the live one (OPS-35): `./mh backup restore <name> --into=<database> --for=<person id>`, then `./mh backup restore-files <name> --for=<person id>` once the server runs on that database, as Going back says. The search engine's copy is in no backup: `./mh search rebuild` fills it again.

### A lost server

A new host is made from the backups and the sealed keys (OPS-30); whatever was written after the backup restored is lost.

1. Install the new host by steps 1 to 9, with four differences. In step 2 the drive is the backup drive, or a copy of it, with its marker. In step 3 `MH_ENCRYPTION_KEY` and `MH_BACKUP_KEY` are the sealed copies of the lost host's, and `MH_ENCRYPTION_KEY_PREVIOUS` and `MH_BACKUP_KEY_PREVIOUS` theirs where it had any. In step 6 the database is a scratch one, `makerhome_install`, named by `MH_DB` in the environment file and made and probed by step 6's commands with that name. In step 7 start `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d mh-db mh-server mh-frontend mh-web` alone, so that the scheduler and the workers stay stopped. Steps 8 and 9 make the scratch database's admin and settings.
2. Make the database to restore into: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres -c 'CREATE DATABASE makerhome OWNER makerhome'`.
3. Find the newest backup the lost host made, by the time in its name, and the stored files of the same batch, the last part of the name; where none has the same batch, step 6 is given the newest one's name:

   ```
   ls /var/lib/makerhome/backups | grep '^database-.*\.mhbk$' | sort | tail -n 1
   ls /var/lib/makerhome/backups | grep '^storedFiles-.*-<its batch>\.mhbk$'
   ```

   Restore it: `./mh backup restore <its name> --into=makerhome --for=<the scratch admin's person id>`. It prints when the backup was made and the commit of the code that made it.
4. Put the code at that version, `git checkout <the commit the restore printed>`, and run step 4's commands again, from `build` on. Where it printed no commit, keep the newest code, and run `./mh db upgrade` once step 6 has moved the server to the restored database, before the files are put back.
5. Install the disk probe in the restored database: step 6's command with `-d makerhome`.
6. Set `MH_DB=makerhome` in the environment file and start the server alone on it: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-server`. Put the stored files back: `./mh backup restore-files <the same backup's name> --for=<a system admin's person id in the restored records>`; `./mh admin add <the address they sign in with>` prints that id and asks `Go on?`, and no does nothing. Then start every service: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate`, with `--scale mh-worker=<number>` where the lost host ran another number than four.
7. `./mh signIn make-signing-key` says the new token signing pair is in place; every token the lost host issued has stopped, and clients sign in again.
8. Register the frontend again and revoke the lost host's key with step 8's `mh client add` command for that admin: answer yes to make another key and yes to revoke the old ones, put the new values in the environment file, and run `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-frontend`. Remove the lost host's client on the admin screens.
9. Start the tunnel (step 10), take and test the first backup (step 13), and drop the scratch database: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres -c 'DROP DATABASE makerhome_install'`.

Where the backup restored was made while a master key replacement stood between its steps 2 and 4, `MH_ENCRYPTION_KEY_PREVIOUS` also holds the sealed copy of the key it retired, and Keys step 3 is run again once the server runs on the restored database.

## Keys

The master key, `MH_ENCRYPTION_KEY`, and the backup key, `MH_BACKUP_KEY`, each have a sealed copy off the premises, sent before anything is stored under the key (OPS-30). A changed environment file reaches a service only when it is made again with `--force-recreate`; a restart does not read it again.

Replacing the master key (SEC-64):

1. Make the new key, which carries the next version, and send its sealed copy off the premises: `./mh config generate-key`.
2. With `sudoedit /etc/makerhome/makerhome.env`, put it in `MH_ENCRYPTION_KEY` and move the old one into `MH_ENCRYPTION_KEY_PREVIOUS`, after any already there with a comma. Make every server service again: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-server mh-scheduler mh-worker mh-long-worker`, with `--scale mh-worker=<number>` where another number than four runs.
3. List what is still under the old key, giving the new version (the number before its colon), then encrypt it again through the audit path:

   ```
   ./mh oneoff reencrypt-secrets <new version>
   ./mh oneoff reencrypt-secrets <new version> --dry-run=no --for=<the admin's person id>
   ```

   A run that fails keeps what it committed and is run again. A value no key decrypts is listed with its store and id: put back the key it names, or, only where that key is lost for good, run `./mh oneoff remove-unreadable-value <keptApartValue or storedResponse> <id> --key-lost=<the version it names> --dry-run=no --for=<the admin's person id>`. The run fails while a worker or the scheduler still says the old key; a service made again in step 2 may be listed under its old container for a few minutes. Only a list that ends saying the retired version can leave counts.
4. Take the old key out of `MH_ENCRYPTION_KEY_PREVIOUS`, make every server service again with step 2's command, and list once more: `./mh oneoff reencrypt-secrets <new version>`. While it fails, put the old key back, make every server service again and go back to step 3.
5. Keep the sealed copy of the old key until no kept backup was made before step 4's list passed; then destroy it.

Replacing the backup key: `./mh config generate-key`, the new key in `MH_BACKUP_KEY` and the old one in `MH_BACKUP_KEY_PREVIOUS`, every server service made again with step 2's command, and the new sealed copy kept where the old one is. Take the old key out once no kept backup was made with it.

The frontend's key, `MH_FRONTEND_KEY`, is replaced, never edited (API-17). On a terminal, as the service account, with the client's id from `MH_CLIENT_ID`:

```
./mh client add-key --client=<the frontend's client id> --for=<their person id> --own-sign-in-pages
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-frontend
```

The command asks whether to revoke the client's working keys in the same step: answer yes, put the new key in the environment file at once, then run the second command. An alert that the key called from a new address is a true alert where the address is outside the stack's `frontend` network, `docker network inspect makerhome-production_frontend`; inside it, the frontend's container got a new address when it was made again (SEC-28).
