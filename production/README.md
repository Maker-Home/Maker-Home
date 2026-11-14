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

A command typed without them would merge the development file, with its development keys and ports. Its project is `makerhome`, not `makerhome-production`, so it finds none of production's containers or volumes, but it is never what is meant here. `mh` names both files itself on a host that has `/etc/makerhome/server.env`.

A named system admin works under their own name (OPS-31). Each has a login of their own on the host, with a key of their own, and a sudo rule that lets them run commands as the service account and as root, which nobody else has. They open a shell as the service account with `sudo -iu makerhome`, and `mh` records each write as made by that admin's account as the service account (`<admin> as makerhome`).

## What the host needs

- Linux, with Docker Engine started at boot and its Compose plugin at 2.24.4 or later (the production file uses its `!reset`).
- git and openssl.
- PHP's command line program, at the release `server/composer.json` requires, for `mh` alone: it loads the server's autoloader and hands every command to the server's container. It needs no database driver, and its shell must not hold `MH_ENCRYPTION_KEY`, which would make `mh` try to run the server here.
- The backup drive.
- The two host names, the server's (the API and the sign-in pages) and the frontend's (D138), with a certificate for each, and the tunnel's credential from the front's account (SEC-52, OPS-32).

## The install

### 1. The service account and the checkout

```
sudo useradd --create-home --shell /bin/bash makerhome
sudo usermod --append --groups docker makerhome
sudo install -d -o makerhome -g makerhome /srv/makerhome
sudo -iu makerhome git clone <the repository's address> /srv/makerhome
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
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction
docker compose -f compose.yml -f production/compose.yml up -d mh-db mh-server
```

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

This starts the scheduler, both workers, the frontend, the web server and the tunnel's connector beside the database and the server. In the front's account, send the server's public host name to `unix:/run/mhTunnel/server.sock` and the frontend's to `unix:/run/mhTunnel/frontend.sock` (OPS-28).

### 8. The first system admin and the frontend's client

```
./mh admin add <their email address> --name="<their name>"
./mh client add --for=<the new admin's person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/signIn/return
```

The first prints the person's id and their one-time link; a first system admin is made in no other way (OPS-31). The second registers the frontend as a client for that person and prints its id and its secret once, and, with its option for the frontend's first key, the frontend's integration key too (API-17). Put the three in `frontend.env` as `MH_CLIENT_ID`, `MH_CLIENT_SECRET` and `MH_FRONTEND_KEY`, then start the frontend again with them:

```
docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend
```

### 9. Signing in

The new admin opens the one-time link, sets a password and a second factor on the sign-in pages, and is signed in (W-107, W-109); the role's powers wait for the second factor. On `https://<the frontend's host name>/` they are asked for what makes the install the organization's own (OPS-9). They then set, on the admin screens:

- the front's address header, the header the tunnel puts a person's address in (SEC-54);
- the folder backup destination, switched on, with the folder `/var/lib/makerhome/backups` (OPS-34).

### 10. The first backup and the first tested restore

```
./mh backup run --for=<the admin's person id>
./mh backup restore-test --for=<the admin's person id>
./mh backup status
```

From here the scheduler makes the nightly backup and tests a restore on its schedule (W-114).

## Running

- Every service has the restart rule `unless-stopped`, and Docker starts at boot, so after a power cut everything comes back by itself. A worker that exits on purpose (after its jobs, its hour, or `queue:restart`) is started again at once (OPS-23).
- Every service logs to the host's journal, tagged `makerhome/<container>`: `journalctl -t makerhome/makerhome-production-mh-server-1`, or `docker compose -f compose.yml -f production/compose.yml logs mh-server`.
- More workers drain the job queue faster: `docker compose -f compose.yml -f production/compose.yml up -d --scale mh-worker=<number>`.
- A renewed certificate is read after `docker compose -f compose.yml -f production/compose.yml exec mh-web nginx -s reload`.
- The database publishes no port, and the server has no debugger. A look at production is through the log screen and the reports, never a copy of its data (OPS-33).

## Updating

```
./mh update --for=<the person id of the admin doing it>
```

It takes a backup with the code that made the data, before anything changes, and stops there if the backup fails. Then it pulls the code, writes one line to `production/updateHistory` (when, the version left, the version reached, the person), installs the packages without the development ones in the `mh-composer` tool, has the server and the frontend find their packages again, applies the pending migrations and tells the workers to restart (OPS-5). The version left is printed at the end, and with any failure after the pull.

## Going back to the version left

The previous version is the code the update left with the backup it took first (OPS-5). Whatever was written after that backup is not in it.

1. Read the last line of `production/updateHistory`: the time, and the version left. The backup is the newest `database-<time>-<batch>.mhbk` in `/var/lib/makerhome/backups` made before that time; `./mh backup status` shows the newest of all.
2. Stop what writes, and the door: `docker compose -f compose.yml -f production/compose.yml stop mh-web mh-scheduler mh-worker mh-webhook-worker`.
3. Put the code back, and its packages:

   ```
   git checkout <the version left>
   docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction
   docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction
   docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
   docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-frontend php artisan package:discover
   ```

4. Restore the backup into a new, empty database, never over the live one (OPS-35): `./mh backup restore <the backup's name> --into=<a new database name> --for=<person id>`.
5. Set `MH_DB` in `server.env` to that database, and start everything on it: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate`.

The database the update migrated is kept as it was, to find out what went wrong, and is dropped only on purpose. To come forward again later, `git checkout` the branch the host follows and run `mh update`.
