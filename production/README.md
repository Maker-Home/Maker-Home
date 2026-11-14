# production

How MakerHome runs on a real host, and how it is installed there from nothing to the first system admin signed in (`docs/workflows.md` W-113). Production runs the same containers development runs, from the same pinned images, under `compose.yml` with `production/compose.yml` merged on top in place of the development file (`docs/design.md` OPS-19, OPS-20). What each service is, and why each line of the production file differs from development, is written in the two compose files.

| File | What it is |
|---|---|
| `compose.yml` | Production's own file, merged on top of the shared one |
| `phpEntrypoint.sh` | Every PHP service: prepares Laravel's storage, then runs the service as the account that owns the checkout |
| `site.conf.template` | The web server's site file: the two real host names, HTTPS with the host's certificates, the connector's own listeners |
| `environment/*.env.template` | One template for each block of the host's environment, with no secret in it |
| `.gitignore` | Keeps `updateHistory`, the record `mh update` writes, out of git |

## How the host is arranged

| Where | What |
|---|---|
| `/srv/makerhome` | The checkout, owned by the service account, `makerhome`, which runs every container and every `mh` command |
| `/etc/makerhome/*.env` | The environment, one file for each block: `server.env`, `frontend.env`, `database.env`, `web.env`, `tunnel.env`. The folder is `0750` and each file `0640`, both owned by root with the service account's group, so the service account reads them and nobody else does |
| `/etc/makerhome/certificates` | `server.crt` and `server.key` for the server's host name, `frontend.crt` and `frontend.key` for the frontend's. One certificate that names both hosts may be both pairs |
| `/var/lib/makerhome/backups` | The mount point of the backup drive, another disk or a network drive, never the server's own disk (OPS-34) |
| Docker's volumes | The database's data, the server's storage (shared by its four services), the frontend's storage and the connector's sockets, in the project `makerhome-production` |
| `production/updateHistory` | One line for each `mh update`: when, the version it left, the version it reached, and the person its backup was made for |

Every `docker compose` command here is run in `/srv/makerhome` as the service account, and names both files:

```
docker compose -f compose.yml -f production/compose.yml <command>
```

A command typed without them would merge the development file, with its development keys and ports. So the service account's own profile names the two files for every `docker compose` it runs, and a bare command can never merge the development file (step 1). `mh` names both files itself on a host that has `/etc/makerhome/server.env`, and runs only as the service account there.

A named system admin works under their own name (OPS-31). Each has a login of their own on the host, with a key of their own, and a sudo rule that lets them run commands as the service account and as root, which nobody else has. They open a shell as the service account with `sudo -iu makerhome`, and `mh` records each write as made by that admin's account as the service account (`<admin> as makerhome`).

## What the host needs

- Linux, with Docker Engine started at boot and its Compose plugin at 2.24.4 or later (the production file uses its `!reset`).
- git and openssl.
- PHP's command line program, at the release `server/composer.json` requires, for `mh` alone: it loads the server's autoloader and hands every command to the server's container. It needs no database driver, and its shell must not hold `MH_ENCRYPTION_KEY`, which would make `mh` try to run the server here. It needs PHP's posix extension, by which `mh` knows the account running it: on this host it runs only as the service account, so everything it writes is that account's, and without the extension it refuses.
- The backup drive.
- The two host names, the server's (the API and the sign-in pages) and the frontend's (D138), with a certificate for each, and the tunnel's credential from the front's account (SEC-52, OPS-32).

## The install

### 1. The service account and the checkout

```
sudo useradd --create-home --shell /bin/bash makerhome
sudo usermod --append --groups docker makerhome
sudo install -d -o makerhome -g makerhome /srv/makerhome
sudo -iu makerhome git clone <the repository's address> /srv/makerhome
echo 'export COMPOSE_FILE=compose.yml:production/compose.yml' | sudo -u makerhome tee -a /home/makerhome/.profile
```

Being in the `docker` group is as good as being root on the host, so the service account has no password and no key of its own: it is reached only through sudo, by the named system admins.

### 2. The backup drive

Mount the drive at `/var/lib/makerhome/backups`, from the host's `/etc/fstab` with `nofail`, so the host still starts without it. With the drive mounted, place the marker on the drive itself and give the folder to the service account:

```
sudo install -d /var/lib/makerhome/backups
sudo mount /var/lib/makerhome/backups
sudo touch /var/lib/makerhome/backups/.mh-backup-folder
sudo chown makerhome:makerhome /var/lib/makerhome/backups /var/lib/makerhome/backups/.mh-backup-folder
```

Without the drive the mount point holds no marker, and every backup is refused rather than written to the server's own disk (R85).

### 3. The environment and the certificates

```
sudo install -d -m 0750 -o root -g makerhome /etc/makerhome /etc/makerhome/certificates
for block in server frontend database web tunnel; do
    sudo install -m 0640 -o root -g makerhome /srv/makerhome/production/environment/$block.env.template /etc/makerhome/$block.env
done
```

Then fill in each empty value, with `sudoedit /etc/makerhome/<block>.env`. Each template says what each value is. The secrets are made here:

| Value | Made with |
|---|---|
| `MH_ENCRYPTION_KEY` in `server.env`, and `MH_BACKUP_KEY`, a different one | `printf '1:%s\n' "$(openssl rand -hex 32)"`, the form `mh config generate-key` prints. A sealed copy of each goes off the premises before anything is stored under it (OPS-30) |
| `MH_DB_PASSWORD` in `server.env`, and `POSTGRES_PASSWORD` in `database.env`, a different one | `openssl rand -hex 24` |
| `MH_SESSION_STORE_KEY` in `frontend.env` | `openssl rand -hex 32` |
| `TUNNEL_TOKEN` in `tunnel.env` | The tunnel's own page in the front's account |

`MH_FRONTEND_KEY`, `MH_CLIENT_ID` and `MH_CLIENT_SECRET` in `frontend.env` stay empty until step 8. Copy the certificates and their keys into `/etc/makerhome/certificates` with the four names above, owned by root, mode `0640`.

### 4. The images, the packages, the database and the server

As the service account (`sudo -iu makerhome`, then `cd /srv/makerhome`):

```
docker compose -f compose.yml -f production/compose.yml build mh-server mh-composer
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer run-script pre-autoload-dump
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml up -d mh-db mh-server
docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
```

The Composer tool is given no secret, so its scripts, which would boot artisan, are off; the one the server needs, the trim of Amazon's kit, is run by name, and the server finds its packages itself.

### 5. The server's own database account

PostgreSQL's superuser makes the account the server connects as: a login that may create databases (its own, and the restore test's scratch database) and is not a superuser. Its password is `MH_DB_PASSWORD` from `server.env`, typed at the prompt, so it is in no command line:

```
docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres
postgres=# CREATE ROLE makerhome LOGIN CREATEDB NOSUPERUSER;
postgres=# \password makerhome
postgres=# \q
```

### 6. The database and the disk probe

```
./mh db create makerhome
./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml exec -T mh-db psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction
./mh db status
```

`mh db create` makes the database `MH_DB` names and installs into it: every migration and the pair that signs people's tokens. The migrations cannot install the probe through which the database host reports its free disk, since the server's account is not a superuser, so `mh db disk-probe` prints the statements and the superuser runs them (OPS-11). `mh db status` then ends with the database host's free disk. Until the probe is in, the disk shows as unknown, every deferred step refuses, and the restore test refuses to make its scratch database.

### 7. Every service

```
docker compose -f compose.yml -f production/compose.yml up -d
docker compose -f compose.yml -f production/compose.yml ps
```

This starts the scheduler, both workers, the frontend and the web server beside the database and the server. The tunnel's connector is not started yet: until step 9 has set the front's address header, every caller through it would share one allowance (step 10).

### 8. The first system admin and the frontend's client

```
./mh admin add <their email address> --name="<their name>"
./mh client add --for=<the new admin's person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/signIn/return --frontend-key
```

The first prints the person's id and their one-time link; a first system admin is made in no other way (OPS-31). The second registers the frontend as a client for that person, with the address its sign-in comes back to and, beside it, the one its fresh proof comes back to (`https://<the frontend's host name>/freshProof/return`), and prints its id and its secret once and, with `--frontend-key`, the frontend's integration key too (API-17). Put the three in `frontend.env` as `MH_CLIENT_ID`, `MH_CLIENT_SECRET` and `MH_FRONTEND_KEY`, then start the frontend again with them:

```
docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend
```

### 9. Signing in

From the building's own network, where both host names lead to this host, the new admin opens the one-time link, sets a password and a second factor on the sign-in pages, and is signed in (W-107, W-109); the role's powers wait for the second factor. On `https://<the frontend's host name>/` they are asked for what makes the install the organization's own (OPS-9). They then set, on the admin screens:

- the front's address header, the header the tunnel puts a person's address in (SEC-54);
- the folder backup destination, switched on, with the folder `/var/lib/makerhome/backups` (OPS-34).

### 10. The tunnel

In the front's account, send the server's public host name to `unix:/run/mhTunnel/server.sock` and the frontend's to `unix:/run/mhTunnel/frontend.sock` (OPS-28). Then start the connector, by name, under its profile:

```
docker compose -f compose.yml -f production/compose.yml --profile tunnel up -d mh-tunnel
```

Only a command that names its profile starts it, so once it is stopped it stays stopped through every later `up -d`, an update and going back included.

### 11. The first backup and the first tested restore

```
./mh backup run --for=<the admin's person id>
./mh backup restore-test --for=<the admin's person id>
./mh backup status
```

From here the scheduler makes the nightly backup and tests a restore on its schedule (W-114).

### 12. Watching from outside

A stopped scheduler or worker, or a server that does not answer, is seen only from outside (OPS-4, OPS-10). Set up a monitor outside the building, on a service that is not this host, that asks `https://<the server's host name>/api/v1/health` every few minutes through the tunnel and alerts the system admins unless the answer's body is `{"status":"ok"}`. A failing server answers 200 with `{"status":"failing"}`, so a monitor that reads only the status code reads it as up: it must read the body, and alert on no answer too.

## Running

- Every service has the restart rule `unless-stopped`, and Docker starts at boot, so after a power cut everything comes back by itself. A worker that exits on purpose (after its jobs, its hour, or `queue:restart`) is started again at once (OPS-23).
- Taking the system off the internet is one step: `docker compose -f compose.yml -f production/compose.yml stop mh-tunnel`. The building's own network still reaches it. Step 10's command puts it back.
- Every service logs to the host's journal, tagged `makerhome/<container>`: `journalctl -t makerhome/makerhome-production-mh-server-1`, or `docker compose -f compose.yml -f production/compose.yml logs mh-server`.
- More workers drain the job queue faster: `docker compose -f compose.yml -f production/compose.yml up -d --scale mh-worker=<number>`. `mh update` brings back as many as there were.
- A renewed certificate is read after `docker compose -f compose.yml -f production/compose.yml exec mh-web nginx -s reload`.
- The database publishes no port, and the server has no debugger. A look at production is through the log screen and the reports, never a copy of its data (OPS-33).

## Updating

```
./mh update --for=<the person id of the admin doing it>
```

It stops the door, the scheduler and both workers, so nothing writes and nothing serves while it runs, and takes a backup with the code that made the data, before anything changes; if the backup fails it starts them again and stops there. It writes one line to `production/updateHistory` (when, the version left, the person), marked unfinished. Then it pulls the code, builds the images again and makes the server and the frontend again on them where anything changed, installs the packages without the development ones in the `mh-composer` tool, has the server and the frontend find their packages again, applies the pending migrations, and brings every service but the tunnel's connector up on the new code and images (OPS-5). Last, it marks the line finished, with the version reached. The version left is printed at the end, and with any failure after the pull.

A failure after the pull leaves the door, the scheduler and the workers stopped, and says so. Either go back (below), or mend the cause and run `mh update` again: a run that finds the last line unfinished resumes that update, keeps the version it left, takes no second backup, since the first one is the one to go back to, and adds no second line.

## Going back to the version left

The previous version is the code the update left with the backup it took first (OPS-5). Whatever was written after that backup is not in it.

1. Read the last line of `production/updateHistory`: the time, and the version left. The backup is the newest `database-<time>-<batch>.mhbk` in `/var/lib/makerhome/backups` made before that time; `./mh backup status` shows the newest of all.
2. Stop what writes, and the door: `docker compose -f compose.yml -f production/compose.yml stop mh-web mh-scheduler mh-worker mh-webhook-worker`.
3. Find out whether the update migrated anything. With the new code still checked out, `git diff --name-only <the version left> HEAD -- server/database/migrations` lists the migrations it brought, and `./mh db status` lists those still pending. When every one it brought is still pending, or it brought none, the database is as the old code left it: going back is the code alone, steps 6 and 8, and no restore.
4. Otherwise, make the empty database to restore into, as PostgreSQL's superuser, owned by the server's account:

   ```
   docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -c 'CREATE DATABASE <a new database name> OWNER makerhome'
   ```

5. Restore the backup into it, never over the live one (OPS-35), while the code still matches the live database's tables: `./mh backup restore <the backup's name> --into=<the new database name> --for=<person id>`.
6. Put the code back, and its packages:

   ```
   git checkout <the version left>
   docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
   docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer run-script pre-autoload-dump
   docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
   docker compose -f compose.yml -f production/compose.yml up -d --build mh-server mh-frontend
   docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
   docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-frontend php artisan package:discover
   ```

7. After a restore, set `MH_DB` in `server.env` to the new database, and install the disk probe in it, which a restore leaves owned by the server's account and so unable to read the disk (OPS-11): `./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml exec -T mh-db psql -U postgres -d <the new database name> -v ON_ERROR_STOP=1 --single-transaction`.
8. Start everything on the old code: `docker compose -f compose.yml -f production/compose.yml up -d --build --force-recreate`. `./mh db status` ends with the database host's free disk.

The database the update migrated is kept as it was, to find out what went wrong, and is dropped only on purpose. To come forward again later, `git checkout` the branch the host follows and run `mh update`.

## A lost server

When the host itself is gone, a new one is made from the backups and the sealed keys alone (OPS-3, OPS-30, OPS-35). What the backups hold is sealed under the backup key, and the values in it under the master key, so the new host is given the sealed copies of both, never new ones.

1. Make the new host by the install, steps 1 to 9, with three differences: in step 3 `MH_ENCRYPTION_KEY` and `MH_BACKUP_KEY` are the sealed copies of the lost host's (and `MH_ENCRYPTION_KEY_PREVIOUS` and `MH_BACKUP_KEY_PREVIOUS` too, when it had any); in step 2 the drive mounted is the backup drive, or a copy of it, with its marker; and in step 6 the database is a scratch one, `./mh db create makerhome_install`, with `MH_DB=makerhome_install` in `server.env` until step 5 below. The admin made in step 8 and the settings of step 9 are the scratch database's, there only so that the backups can be read.
2. Make the empty database to restore into, owned by the server's account: `docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -c 'CREATE DATABASE makerhome OWNER makerhome'`.
3. Find the newest backup of the database, `./mh backup status`, and restore it: `./mh backup restore <its name> --into=makerhome --for=<the scratch admin's person id>`.
4. Install the disk probe in it: `./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml exec -T mh-db psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction`.
5. Set `MH_DB=makerhome` in `server.env`, and start the server's services on it: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate`.
6. The pair that signs people's tokens was kept only on the lost host, and step 6 of the install made a new one on this host: `./mh signIn make-signing-key` says it is in place. Every token the lost host issued has stopped; sign-in sessions go on and clients renew.
7. The restored database knows the lost host's client and frontend's key, not the frontend registered in step 8. Whoever holds the lost host's key, which was in its `frontend.env`, can state callers' addresses that the API believes, so it is revoked in this step. Register the frontend again on a terminal, for a system admin of the restored records: `./mh client add --for=<their person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/signIn/return --frontend-key`. The command first lists every working frontend's key, whatever it is called. The name is the lost host's, so it names the old client and the old frontend's key and asks whether to make another: answer yes. It then asks whether to revoke the frontend's keys of that name in the same step: answer yes, and the lost host's key is revoked as the new client and key are made, or nothing is. Off a terminal it refuses and makes nothing. Put the new values in `frontend.env` as in step 8, then `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend`. Remove the lost host's client on the admin screens, and revoke there any other frontend's key the command listed that no frontend uses now.
8. Open the tunnel (install step 10), and test a restore of the new host's first backup (install step 11). Drop the scratch database on purpose once all is well: `docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -c 'DROP DATABASE makerhome_install'`.

Whatever was written after the backup restored is not in it.

## Replacing the master key

Replacing the master key (SEC-64, SEC-29, OPS-30) is these steps in this order. The reason for each, and what a replacement ends by design, is in the header of `server/config/app.php`. `env_file` is read when a container is made, so a changed `server.env` reaches a service only when it is made again (`--force-recreate`); restarting it is not enough.

1. Make the new key, which carries the next version, and send a sealed copy of it off the premises, where the sealed copy of the old one is kept, before it is used: `./mh config generate-key`.
2. In `server.env` (`sudoedit /etc/makerhome/server.env`), put the new key in `MH_ENCRYPTION_KEY` and move the old one into `MH_ENCRYPTION_KEY_PREVIOUS`, after any already there with a comma. Make every server service again on it, so none still encrypts under the old key: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-server mh-scheduler mh-worker mh-webhook-worker`.
3. List what is still under the old key, giving the new key's version (the number before its colon): `./mh oneoff reencrypt-secrets <new version>`. It first prints the master keys the process holds and refuses to go on when it does not run on that version, which means step 2 did not make it again. Encrypt all of it again, through the audit path: `./mh oneoff reencrypt-secrets <new version> --dry-run=no --for=<the admin's person id>`. Then list again: `./mh oneoff reencrypt-secrets <new version>` must list nothing and say that the retired version can leave `MH_ENCRYPTION_KEY_PREVIOUS`.
4. Take the old key out of `MH_ENCRYPTION_KEY_PREVIOUS` and make every server service again, with the command of step 2.
5. Keep the sealed copy of the old key until no kept backup was made before step 3, since a backup holds values under the old key. Then destroy it.
