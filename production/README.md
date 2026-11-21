# production

How MakerHome runs on a real host, and how it is installed there from nothing to the first system admin signed in (`docs/workflows.md` W-113). Production runs the same containers development runs, from the same pinned images, under `compose.yml` with `production/compose.yml` merged on top in place of the development file (`docs/design.md` OPS-19, OPS-20). What each service is, and why each line of the production file differs from development, is written in the two compose files.

**Not yet proven on a real host.** Nothing here has been run on one. The files are checked by tests that read them, and `mh update`'s steps by a test that runs none of them, but whether the services stay up, where their lines land and whether a restore and going back work as written are reasoned and not seen. Before the first real install, walk this file once on a scratch host and see each of the checks below; until then, treat every step as unproven.

| Check | What must be seen |
|---|---|
| The services stay up | After install step 7, `docker compose -f compose.yml -f production/compose.yml ps` shows every service running and none restarting, a minute later as well |
| A line reaches the journal | `journalctl -t makerhome/makerhome-production-mh-server-1` shows the server's lines, PHP-FPM's own among them, and the scheduler's and a worker's tags show theirs. A line logged at `info` reads `info` in the line, whatever priority the journal gives it |
| The request log keeps no query | A sign-in link opened through the web server leaves a line in `mh-web`'s log with the path and no query string |
| The connector logs nothing of a request | With the door stopped (`stop mh-web`), a page opened through the tunnel leaves no line in `journalctl -t makerhome/makerhome-production-mh-tunnel-1`; the connector still starts at its level (`fatal`), which a mistyped option would stop |
| The Composer tool | `mh update` installs both apps' packages with the checkout read only to the tool, and the tool reaches no service of the stack (`docker compose ... run --rm mh-composer php -r 'var_dump(@fsockopen("mh-db", 5432));'` prints `bool(false)`) |
| PHP-FPM listens on no port | `docker compose -f compose.yml -f production/compose.yml exec mh-server php -r 'var_dump(@fsockopen("127.0.0.1", 9000));'` prints `bool(false)`, and so does `exec mh-scheduler php -r 'var_dump(@fsockopen("mh-server", 9000));'` from the search engine's network; the server's pages still answer through mh-web |
| A restore | Install step 11's `mh backup restore-test` passes, and the lost server's steps restore a backup from the drive into a new database the server then runs on, and `mh backup restore-files` puts the stored files back into an emptied files volume, after which a file kept before the backup opens |
| Going back | An update made on purpose to fail at its migrations is gone back from, by the steps below, and the next `mh update` closes its line as abandoned and takes a backup of its own |
| One update at a time | A second `mh update` started while one runs says an update is running, and stops and starts nothing |
| Plain HTTP is turned away | `http://<the server's host name>/signIn` and `http://<the frontend's host name>/`, opened from outside, are answered with a redirect to the same address over https, by the front itself (step 10); and with the front's redirect switched off for a moment, by the server and the frontend, with the status 308. No page is ever answered 200 over plain HTTP |
| An update resumed with no container | An update made on purpose to fail where mh-server is made again, then mended, is finished by `mh update` run again, with mh-server down when it starts |
| The scheduler's stream | With `/proc/1/fd/2` made unwritable to the service account, mh-scheduler stops at start, saying why, and is shown restarting |

| File | What it is |
|---|---|
| `compose.yml` | Production's own file, merged on top of the shared one |
| `phpEntrypoint.sh` | Every PHP service: prepares Laravel's storage, then runs the service as the account that owns the checkout |
| `site.conf.template` | The web server's site file: the two real host names, HTTPS with the host's certificates, the connector's own listeners |
| `environment/*.env.template` | One template for each block of the host's environment, with no secret in it |
| `.gitignore` | Keeps `updateHistory`, the record `mh update` writes, and its lock out of git |

## How the host is arranged

| Where | What |
|---|---|
| `/srv/makerhome` | The checkout, owned by the service account, `makerhome`, which runs every container and every `mh` command |
| `/etc/makerhome/*.env` | The environment, one file for each block: `server.env`, `frontend.env`, `database.env`, `web.env`, `tunnel.env`, `search.env`. The folder is `0750` and each file `0640`, both owned by root with the service account's group, so the service account reads them and nobody else does |
| `/etc/makerhome/certificates` | `server.crt` and `server.key` for the server's host name, `frontend.crt` and `frontend.key` for the frontend's. One certificate that names both hosts may be both pairs |
| `/var/lib/makerhome/backups` | The mount point of the backup drive, another disk or a network drive, never the server's own disk (OPS-34) |
| Docker's volumes | The database's data, the server's storage (shared by its services), the stored files (`files`, at `/var/lib/makerhome/files` in the server, the scheduler and the worker; every backup carries the files its database records, and `mh backup restore-files` puts them back), the frontend's storage, the connector's sockets and the search engine's copy (`searchData`, which no backup carries, since it is rebuilt from the records), in the project `makerhome-production` |
| `production/updateHistory` | One line for each `mh update`: when, the version it left, the version it reached, and the person its backup was made for; a line closed as abandoned is an update that never finished |
| `production/updateHistory.lock` | The lock an `mh update` holds while it runs |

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
- The two host names, the server's (the API and the sign-in pages) and the frontend's (SEC-19), with a certificate for each, and the tunnel's credential from the front's account (SEC-52, OPS-32).

## The install

### 1. The service account and the checkout

```
sudo useradd --create-home --shell /bin/bash makerhome
sudo usermod --append --groups docker makerhome
sudo install -d -o makerhome -g makerhome /srv/makerhome
sudo -iu makerhome git clone <the repository's address> /srv/makerhome
sudo -u makerhome -H sh -c 'cd && for f in .bash_profile .bash_login .profile; do [ -e "$f" ] && break; done; echo "export COMPOSE_FILE=compose.yml:production/compose.yml" >> "$f"'
sudo -iu makerhome printenv COMPOSE_FILE
```

The profile line is written with `sudo -u makerhome -H sh -c`, which hands the script to `sh` untouched: under `sudo -i` the account's login shell would expand `$f` before `sh` saw it, and nothing would be written. It goes into the file the account's login shell reads first, which is `.bash_profile` where `useradd` made one (as on Red Hat's family) and `.profile` elsewhere; bash reads only the first of the three it finds. The last command must print `compose.yml:production/compose.yml`. If it prints nothing, a bare `docker compose` would still merge the development file: put the line in the file that login shell reads before going on. Only a login shell reads the line, so a bare `docker compose` run with `sudo -u makerhome` and no `-i` still merges the development file: every command here names both files.

Being in the `docker` group is as good as being root on the host, so the service account has no password and no key of its own: it is reached only through sudo, by the named system admins.

### 2. The backup drive

Mount the drive at `/var/lib/makerhome/backups`, from the host's `/etc/fstab` with `nofail`, so the host still starts without it. With the drive mounted, place the marker on the drive itself and give the folder to the service account:

```
sudo install -d /var/lib/makerhome/backups
sudo mount /var/lib/makerhome/backups
sudo touch /var/lib/makerhome/backups/.mh-backup-folder
sudo chown makerhome:makerhome /var/lib/makerhome/backups /var/lib/makerhome/backups/.mh-backup-folder
```

Without the drive the mount point holds no marker, and every backup is refused rather than written to the server's own disk (OPS-34).

### 3. The environment and the certificates

```
sudo install -d -m 0750 -o root -g makerhome /etc/makerhome /etc/makerhome/certificates
for block in server frontend database web tunnel search; do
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
| `TYPESENSE_API_KEY` in `search.env`, the search engine's key, and `MH_SEARCH_KEY` in `server.env`, the same value | `openssl rand -hex 32`, once, written in both files |

`MH_FRONTEND_KEY`, `MH_CLIENT_ID` and `MH_CLIENT_SECRET` in `frontend.env` stay empty until step 8. `MH_FRONTEND_ADDRESSES` in `frontend.env` is `https://<the frontend's host name>`, the address the frontend states to the server when it signs a person in, and the origin of its client's return address; where the frontend is served on more than one name, each is listed, separated by commas, and each is the origin of one of the client's return addresses. Copy the certificates and their keys into `/etc/makerhome/certificates` with the four names above, owned by root, mode `0640`.

### 4. The images, the packages, the database and the server

As the service account (`sudo -iu makerhome`, then `cd /srv/makerhome`):

```
mkdir -p server/vendor referenceFrontend/vendor
docker compose -f compose.yml -f production/compose.yml build mh-server mh-composer
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/server mh-composer composer run-script pre-autoload-dump
docker compose -f compose.yml -f production/compose.yml run --rm -w /srv/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
docker compose -f compose.yml -f production/compose.yml up -d mh-db mh-server
docker compose -f compose.yml -f production/compose.yml exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
```

The Composer tool is given no secret, so its scripts, which would boot artisan, are off; the one the server needs, the trim of Amazon's kit, is run by name, and the server finds its packages itself. It writes only the two `vendor/` folders, which must exist before its first run (the first line), and reaches the package hosts on a network of its own and none of the stack's services.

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

This starts the scheduler, the workers, the frontend and the web server beside the database and the server. The tunnel's connector is not started yet: until step 9 has set the front's address header, every caller through it would share one allowance (step 10). Where more than one worker was running, a later `up -d` with no `--scale` brings the workers back to one (Running).

### 8. The first system admin and the frontend's client

```
./mh admin add <their email address> --name="<their name>"
./mh client add --for=<the new admin's person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/signIn/return --frontend-key --own-sign-in-pages
```

The first prints the person's id and their one-time link; a first system admin is made in no other way (OPS-31). The second registers the frontend as a client for that person, with the return address it is registered at, which its sign-in code is asked for and exchanged with, and prints its id and its secret once and, with `--frontend-key`, the frontend's integration key too (API-17). With `--own-sign-in-pages` that key also passes on what people type to sign in, so the frontend can sign people in on its own pages, for this client alone (API-13); the person named holds that by the starting system admin role. Whoever holds the key can try passwords through it, so it is kept as the server's own secrets are. Put the three in `frontend.env` as `MH_CLIENT_ID`, `MH_CLIENT_SECRET` and `MH_FRONTEND_KEY`, then start the frontend again with them:

```
docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend
```

### 9. Signing in

From the building's own network, where both host names lead to this host, the new admin opens the one-time link, which leads to the server's own sign-in pages, and sets a password and a second factor there (W-113). The role's powers wait for the second factor. A passkey made on those pages works only on them, as the page says, so the second factor to set up there is an authenticator app, and a passkey is made on the frontend after signing in. They then sign in on the frontend's own form, at `https://<the frontend's host name>/` (W-107, W-109). A sign-in lands on the member's home, and the switch in the header leads to the admin pages, whose home names what is still to be set of what makes the install the organization's own (OPS-9). They then set, on the admin screens:

- the front's address header, the header the tunnel puts a person's address in (SEC-54);
- the front's scheme header, the setting `frontSchemeHeader`, where the tunnel states the scheme a browser reached it by in other than `X-Forwarded-Proto`, the header it holds until set; the frontend reads its own, `MH_FRONT_SCHEME_HEADER` in `frontend.env`. A request through the tunnel that the front does not state came over HTTPS is answered with a redirect to the https address, so a header named wrongly shows as a page that never loads, never as one served over plain HTTP (SEC-18);
- the folder backup destination, switched on, with the folder `/var/lib/makerhome/backups` (OPS-34);
- the local disk storage plugin, switched on, with the folder `/var/lib/makerhome/files`, where the files people send are kept (SEC-17);
- where alerts go (LOG-5): the settings `alertTransport`, a message transport that is on and posts to shared places, and `alertPlace`, a channel there the system admins read. Until both are set no error alerts anybody, and each error says so once a window in the stored log;
- the building's network, the setting `buildingNetworkRanges`: the addresses and ranges of the building's own network, such as `192.0.2.1/24`, at most 32 (SEC-60). A reader works only on a connection straight from one of them, never through the tunnel, and until the list names one no reader works;
- the payment settings, on the Payment settings page: for each payment plugin switched on, whether it is offered at checkout for membership dues and other recurring charges, whether for single payments, and whether an admin may charge to it, and which plugin refunds each import source's payments. They start empty, and until a customer column offers a company nobody can pay at that checkout (`docs/design.md` PAY-4, ADM-18). The page is not built yet, so after the first install a system admin fills the matrix with `setSetting` on the setting `paymentsPluginUses`, each column a list of plugin ids in the order a checkout shows them;
- on each payment plugin's page, its sandbox setting, which starts off. While it is on, the plugin reaches only its payment company's test account, and what is paid through it is recorded as any payment is, though no money moved, until an admin refunds or voids it. Leave it off on a site that takes real payments (`docs/design.md` OPS-6);
- the security events queue's posting (SEC-28, QUE-4). While it has no places of its own it posts each new item to the alert place; give it places of its own on its queue's page to post elsewhere.

### 10. The tunnel

In the front's account, send the server's public host name to `unix:/run/mhTunnel/server.sock` and the frontend's to `unix:/run/mhTunnel/frontend.sock` (OPS-28), and have the front itself turn every request over plain HTTP to both names into a redirect to HTTPS (SEC-18), so a password is never sent in clear even once. The server and the frontend redirect such a request too, by the scheme the front states (step 9), and serve none of it, but the front's redirect is what keeps the first request off the network in clear: it is required. Then start the connector, by name, under its profile:

```
docker compose -f compose.yml -f production/compose.yml --profile tunnel up -d mh-tunnel
```

Only a command that names its profile starts it, so once it is stopped it stays stopped through every later `up -d`, an update and going back included.

The connector logs at level `fatal`, set in `production/compose.yml`: the journal holds only what stops it, such as a credential refused. At `error` and below it writes a line for each request the web server did not answer, with the request's whole address, query string included, and such a request can be a sign-in link whose secret still works (LOG-3). So the connector's own log says nothing of a request, of its connections or of a tunnel that is down; the monitor of step 12 is what sees that. `mh update` stops a running connector before the door and starts it again last, and a connector that was stopped is left so.

### 11. The first backup and the first tested restore

```
./mh backup run --for=<the admin's person id>
./mh backup restore-test --for=<the admin's person id>
./mh backup status
```

From here the scheduler makes the nightly backup and tests a restore on its schedule (W-114).

### 12. Watching from outside

A stopped scheduler or worker, or a server that does not answer, is seen only from outside (OPS-4, OPS-10). Set up a monitor outside the building, on a service that is not this host, that asks `https://<the server's host name>/api/v1/health` every few minutes through the tunnel and alerts the system admins unless the answer's body is `{"status":"ok"}`. A failing server answers 200 with `{"status":"failing"}`, so a monitor that reads only the status code reads it as up: it must read the body, and alert on no answer too.

### 13. Search

The search engine, `mh-search`, started with every service in step 7. It is on a network of its own with the server, the scheduler and the worker alone, publishes no port, and reaches nothing outside. Check that it runs:

```
docker compose -f compose.yml -f production/compose.yml ps mh-search
```

The server reaches it at `MH_SEARCH_HOSTNAME` and `MH_SEARCH_PORT` in `server.env`, with the key `MH_SEARCH_KEY` from step 3, and nothing is set on the admin screens. Build the engine's copy of the records and read how it stands:

```
./mh search rebuild
./mh search status
```

The rebuild says, for each type of record, how many documents it wrote, removed and could not write. The status says whether the engine answers and, for each type, its documents against the records, and fails while they differ. From here each change keeps the copy in step, and the scheduler's hourly catch-up mends what a change could not. While the host or the key is empty, search says it is not set up, the status names the empty variable, and every list keeps its own filter.

Nothing in the engine is the record, so no backup carries it: an engine that will not start on its old data, after an update, has its volume removed and its copy is rebuilt from the records. While it reads its data back after a restart it answers that it is starting, and a search says it is not working, for a few seconds at this size.

## Running

- Every service has the restart rule `unless-stopped`, and Docker starts at boot, so after a power cut everything comes back by itself. A worker that exits on purpose (after its jobs, its hour, or `queue:restart`) is started again at once (OPS-23).
- Taking the system off the internet is one step: `docker compose -f compose.yml -f production/compose.yml stop mh-tunnel`. The building's own network still reaches it. Step 10's command puts it back.
- Every service logs to the host's journal, tagged `makerhome/<container>`: `journalctl -t makerhome/makerhome-production-mh-server-1`, or `docker compose -f compose.yml -f production/compose.yml logs mh-server`. Every PHP process, a request, a command, the scheduler and a worker alike, writes its log to its standard error, and standard output is a command's answer and nothing else (LOG-7). The journal gives each line the priority of the stream it came on, which is not the log's level: the level is in the line, so `journalctl -p err` does not find the errors; search the line, or the log screen.
- A command's log is its standard error: `./mh backup decrypt <name> > file` and `./mh db disk-probe | psql ...` carry the command's answer alone, and its log shows on the terminal.
- Four copies of the worker run, as `compose.yml` sets them, and any copy takes any job; more drain the job queue faster: `docker compose -f compose.yml -f production/compose.yml up -d --scale mh-worker=<number>`. `mh update` brings back as many as there were. Every other `up -d` in this file, with no `--scale`, brings back four: where another number was running, add `--scale mh-worker=<number>` to it. The long worker, `mh-long-worker`, which drains the long jobs, import runs among them, runs once. More may run, `--scale mh-long-worker=<number>`, since one run of an import source goes at a time; `mh update` and every `up -d` in this file bring it back to one, so where more were running, add that `--scale` to it too.
- A renewed certificate is read after `docker compose -f compose.yml -f production/compose.yml exec mh-web nginx -s reload`.
- The web server looks up the server and the frontend once, at its own start. Where a command in this file makes either of them again while the web server keeps running, restart the web server last: `docker compose -f compose.yml -f production/compose.yml restart mh-web`. `mh update` stops the door first and starts it last, so it needs no such step.
- A payment plugin's page on the admin screens shows the address that its payment company sends events to. While another system still bills through the same account at that payment company, this address is added beside the one the account already sends its events to, and never put in its place: the other system would stop hearing of its own charges (`docs/design.md` INT-9, MIG-18).
- The database publishes no port, and the server has no debugger. A look at production is through the log screen and the reports, never a copy of its data (OPS-33).

## A frontend's key that passes on sign-ins

A frontend signs people in on its own pages only with a key that passes on sign-ins and names the frontend's client (API-13, API-17). A key's permissions and its client never change, so a frontend whose key cannot, as one made before keys could, is given a new key and its old one is revoked, on a terminal, by a system admin of the records:

```
./mh client add-key --client=<the frontend's client id> --for=<their person id> --own-sign-in-pages
```

The client's id is `MH_CLIENT_ID` in `frontend.env`. The command lists the client's working frontend's keys and asks whether to revoke them in the same step: answer yes, and the old key stops as the new one is made. A frontend still running on the old key then serves nothing until it is given the new one, so put the new key in `frontend.env` as `MH_FRONTEND_KEY` at once, check `MH_FRONTEND_ADDRESSES` there (step 3), and `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend`. Off a terminal it makes the key and leaves the old ones working, and says so; revoke them on the admin screens.

Such a key goes on working when the admin who made it leaves, is suspended or loses the role, so that nobody is locked out of signing in. It is then reported once, in the security events queue and by an alert to the system admins, and the key's page shows it has outlived its maker: a current system admin makes a new key the same way and revokes the old one. A call of such a key from a connection address it has not called from before alerts at once. Removing the frontend's client on the admin screens revokes every key that names it.

**What a true alert looks like.** The frontend calls the API from beside the server, on the stack's own private network, the one `production/compose.yml` names `frontend`, so its key has one usual place to call from. The alert says that a first-party frontend's key called from a new address, and its line in the stored log, on the log screen, carries the key's id and the address. `docker network inspect makerhome-production_frontend` shows that network's range. An address outside it is a true alert: someone else holds the key. Revoke it and give the frontend a new one, with the command above, then pick what else to do from `docs/workflows.md` W-115. An address inside it is the frontend's own container, which Docker may give another address when the container is made again, by an update or by a command in this file. As built that alerts too, and it means only that. Two things are ruled and not yet built (SEC-28): calls from that private network count as one address and raise nothing, and the first address a key ever calls from alerts once, so that every system admin hears that a key that signs people in went into use, and from where. As built, a key's first call raises no alert.

## Updating

```
./mh update --for=<the person id of the admin doing it>
```

One update runs at a time: it holds a lock on `production/updateHistory.lock` from start to end, and a second one started meanwhile says an update is running and stops, starts and changes nothing.

First it checks what can be checked before anything stops, and refuses there, saying what to type: `--for` must read as a person's id, and the checkout must be on a branch with an upstream, which `git pull` needs and going back leaves it without. It writes one line to `production/updateHistory` (when, the version left, the person, whether it stops the connector, and that its backup is not made yet), marked unfinished, before it stops anything, so a run killed at any later step leaves a line that says what it had done. It stops the tunnel's connector, where it is running, then the door, the scheduler and the workers, so nothing writes and nothing serves while it runs. A stop gives a worker's job in hand 90 seconds and a scheduled run 75 to finish; one still running then is ended: a job is tried again once the queue's retry wait has passed, and an import run, which is tried once, is failed. The run says so, and does not look for such work first, so an update is best started when no import or backup is running. It takes a backup with the code that made the data, before anything changes, and the line then says so; if the backup fails it starts them again, takes its line out and stops there. Then it pulls the code, builds the images again and makes the server and the frontend again on them where anything changed, installs the packages without the development ones in the `mh-composer` tool, has the server and the frontend find their packages again, and applies the pending migrations. It then runs `mh plugins waiting`, which lists each plugin that is on and handed to nothing, as one built for another version of its interface is (INT-12): what it lists is shown and does not fail the update, and each plugin it names is looked at on the admin screens. Last, it brings every service up on the new code and images (OPS-5), the connector again where it stopped it, and marks the line finished, with the version reached. The version left is printed at the end, and with any failure after the pull.

A failure after the pull leaves the door, the scheduler, the workers and the connector stopped, and says so; where the last step started some of them before it failed, it stops them again. Either go back (below), or mend the cause and run `mh update` again: a run that finds the last line unfinished and the door, the scheduler and the workers still stopped resumes that update, keeps the version it left, adds no second line, takes the backup only where the line says none was made yet (a run killed during its backup), since otherwise the first one is the one to go back to, and starts the connector at its end where the first run stopped it. A resume asks no container anything before it pulls and builds again, since the host's own `server.env` says this is production, so it works with mh-server down. Where it finds them running again, as after going back, the line is closed as abandoned, keeping its words, and the run is an update of its own, with a backup of its own; where the abandoned line says it stopped the connector, this run starts the connector at its end, and says so.

An update stops where a database migration refuses to run while jobs wait under a name it changes, and the refusal says how many wait (OPS-11). By then the workers are stopped and the code is replaced, so nothing can empty the job queue where it stands. The way out is the way back: go back to the version left, as the steps of going back say, keep the door and the scheduler stopped until its workers have emptied the job queue, and run `mh update` again. For that, in place of step 9 of going back, start the workers alone, adding `--scale mh-worker=<number>` where another number than four was running:

```
docker compose -f compose.yml -f production/compose.yml up -d --build --force-recreate mh-worker mh-long-worker
docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -d <the database MH_DB names> -c 'SELECT count(*) FROM jobs'
```

When the second command prints 0, come forward as the end of going back says.

### A host that ran earlier code

No real host has run this system. So some changes were made with nothing built for a database that held rows in the earlier form, since no such row exists anywhere, and a host installed from this code needs none of what follows. A host that had run the code from before one of these changes would have to do this by hand, at the update that brings it.

The change that keeps of an incoming call only what its receiver keeps (INT-9):

- The change clears every call stored before it and rewrites no row, so the earlier bodies stay in the table's pages until their rows are purged, and a job queued before the change still names its record's key in the clear. Such a host would rewrite the table, with `VACUUM FULL incoming_webhooks` as PostgreSQL's superuser, and remove the jobs for incoming calls that waited or had failed before the update.
- That clearing has never met a stored call, and no test of its own proves it. Such a host would read its incoming calls on the admin screens after the update, and see that each earlier one shows as cleared and that none still waits.
- The code that reads incoming calls does not run against a database that lacks their newest columns. Such a host would never start the door or a worker on the new code before the migrations are applied, which is the order `mh update` keeps: started by hand between the two, every incoming call would be answered as a fault.

The change of names to the word plugin (section 4):

- The address that an outside system sends its calls to changed with the names, and the earlier address answers not found. Such a host would register each plugin's address again at its outside system, as the plugin's page shows it, and set the Square plugin's `notificationUrl` to match.
- A database that applies, in one update, both this change and the earlier migration that gave the starting system admin role the mark of a first-party frontend leaves that role without the permission to change a plugin's keys. Such a host would give the role `system.plugin.changeKeys` again, on the Roles screen.
- The change wrote no audit entry, and an entry keeps the names it was written with (R368). On such a host a record's history is under two names, the earlier one up to the update, and is asked for under both.
- The change emptied every kept idempotency answer (OPS-11). On such a host a write of money whose answer was lost as the door stopped is not sent again after the update until someone has read whether it went through: sent again, it would be carried out a second time.
- The change was tested on rows written for the test, and not on rows that the earlier code wrote. Such a host would open each plugin's page, its settings and its webhook deliveries after the update, and read what `mh plugins waiting` lists, before it relied on them.
- A backup is restored, tested and its files put back by the version of the code that made it (OPS-35), and no reader is taught the names from before the word plugin. Such a host would keep that version to hand for as long as it kept a backup made before the update.

## Going back to the version left

The previous version is the code the update left with the backup it took first (OPS-5). Whatever was written after that backup is not in it.

1. Read the last line of `production/updateHistory`: the time, and the version left. The backup is the newest `database-<time>-<batch>.mhbk` in `/var/lib/makerhome/backups` made before that time; `./mh backup status` shows the newest of all.
2. Stop what writes, and the door: `docker compose -f compose.yml -f production/compose.yml stop mh-web mh-scheduler mh-worker mh-long-worker`.
3. Find out whether the update migrated anything. An update that stopped before it printed "Applying the pending migrations", at the build, at an install of the packages or at finding them, migrated nothing: going back is the code alone, steps 6 and 9, with no restore and no `mh` command first, since `vendor/` may not match the new code and `mh` may not run on it. Otherwise, with the new code still checked out, `git diff --name-only <the version left> HEAD -- server/database/migrations` lists the migrations it brought, and `./mh db status` lists those still pending. When every one it brought is still pending, or it brought none, the database is as the old code left it: going back is the code alone, steps 6 and 9, and no restore.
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
8. After a restore, start the server alone on the restored database, and nothing else yet: `docker compose -f compose.yml -f production/compose.yml up -d --build --force-recreate mh-server`. Then put back the stored files: the restored records name every file kept before the backup, and a file a person removed since then is gone from the files volume. `./mh backup restore-files <the backup's name> --for=<person id>` puts back from the backup every file a record names that its storage plugin does not hold whole, changes no record, and can be run again; it is refused, putting back nothing, while the server is not on the database the backup was restored into. It needs the backup of the stored files' size free on the host's own disk, and the disk margin above it, for the copy it takes back first. It ends by reading every record's file at its storage plugin and holding it to the size and SHA-256 its record holds, and fails printing every file that is still not held whole, by its id and purpose. A file kept since the backup has no record now, and stays on the volume where no operation reaches it: `./mh files unrecorded` names each one, and changes nothing. Nothing else runs meanwhile, so no member is answered by a server whose files are not back, no nightly backup records them as unreadable, and no removal runs against the files being put back.
9. Start everything on the old code: `docker compose -f compose.yml -f production/compose.yml up -d --build --force-recreate`, with `--scale mh-worker=<number>` where another number than four was running. `./mh db status` ends with the database host's free disk. Where the record's last line says the update stopped the connector, start it again (install step 10).

The record's last line stays unfinished, and closing it needs no step of its own: with the door, the scheduler and the workers running again, the next `mh update` closes it as abandoned and takes a backup of its own, so nothing is migrated without one, and starts the connector at its end where the line says the update stopped it. The database the update migrated is kept as it was, to find out what went wrong, and is dropped only on purpose. To come forward again later, put the branch the host follows back on the version left, so that the next update records the version that is really running as the one it leaves, then run `mh update`:

```
git checkout -B <the branch the host follows> <the version left>
./mh update --for=<the person id of the admin doing it>
```

## A lost server

When the host itself is gone, a new one is made from the backups and the sealed keys alone (OPS-3, OPS-30, OPS-35). What the backups hold is sealed under the backup key, and the values in it under the master key, so the new host is given the sealed copies of both, never new ones.

1. Make the new host by the install, steps 1 to 9, with four differences. In step 3 `MH_ENCRYPTION_KEY` and `MH_BACKUP_KEY` are the sealed copies of the lost host's (and `MH_ENCRYPTION_KEY_PREVIOUS` and `MH_BACKUP_KEY_PREVIOUS` too, when it had any). Where the backup restored was made before the last replacement of the master key had passed its step 4, `MH_ENCRYPTION_KEY_PREVIOUS` also holds the sealed copy of the key that replacement retired, and once the server runs on the restored database, step 3 of Replacing the master key is run again before that key leaves. In step 2 the drive mounted is the backup drive, or a copy of it, with its marker. In step 6 the database is a scratch one, with `MH_DB=makerhome_install` in `server.env` until step 6 below, and its probe goes into that database:

   ```
   ./mh db create makerhome_install
   ./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml exec -T mh-db psql -U postgres -d makerhome_install -v ON_ERROR_STOP=1 --single-transaction
   ```

   And in step 7 the scheduler and the workers are left stopped until step 6 below, so the scratch database makes no backup of its own onto the drive: `docker compose -f compose.yml -f production/compose.yml up -d mh-db mh-server mh-frontend mh-web`. The admin made in step 8 and the settings of step 9 are the scratch database's, there only so that the backups can be read.
2. Make the empty database to restore into, owned by the server's account: `docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -c 'CREATE DATABASE makerhome OWNER makerhome'`.
3. Find the backup on the drive: the newest `database-<time>-<batch>.mhbk` the lost host made, by the time in its name, the backup's start in UTC, since a copy of the drive need not keep the files' own times: `ls /var/lib/makerhome/backups | grep '^database-.*\.mhbk$' | sort | tail -n 1`, which prints its name. (`./mh backup status` reads this server's own records, which know none of them.) Its stored files are `storedFiles-<time>-<batch>.mhbk` of the same batch, the last part of the name: `ls /var/lib/makerhome/backups | grep '^storedFiles-.*-<its batch>\.mhbk$'`. A run cut off while its stored files were sent, by a reboot or by an update's stop, leaves a backup of the database with none of the same batch; it is still the one to restore, and in step 6 restore-files is then given the newest storedFiles backup's own name in place of the database's, which it takes, and names as missing every file kept after that one was made. The restore prints, from the backup's sealed header, when it was made and the commit of the code that made it: read both before going on. Restore it by that name: `./mh backup restore <its name> --into=makerhome --for=<the scratch admin's person id>`.
4. Put the code at the version the backup was made with, before the stored files are put back and before any other service starts, since the code cloned in step 1 is the branch's newest and the backup's records, migrations and plugins are those of the code that made it: `git checkout <the commit the restore printed>`, then install its packages and make the server and the frontend again on it, with the commands of step 6 of going back. Where the restore printed no commit, which a backup made where the version could not be read does, keep the newest code instead: `./mh db status` lists the migrations it brings that the restored database lacks, and they are applied with `./mh db upgrade` once step 6 below has moved the server to the restored database, before restore-files; `./mh plugins waiting` must then list nothing, since a plugin it lists is handed nothing (INT-12).
5. Install the disk probe in it: `./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml exec -T mh-db psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction`.
6. Set `MH_DB=makerhome` in `server.env`, and start the server alone on it: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-server`. Put back the stored files, which were on the lost host's own disk: `./mh backup restore-files <the same backup's name> --for=<a system admin's person id in the restored records>` (step 8 says how to read one on the terminal). It puts every file the restored records name back into the files volume, from the backup made with the database, and ends by reading every record's file and holding it to its size and SHA-256: it fails printing each one that is not held whole, by its id and purpose, a file the lost host could not read when it made the backup among them, which that backup's own record named then. It first takes the backup of the stored files back into the server's temporary folder, on the host's own disk, and refuses, saying so, unless that disk has the backup's size free and the disk margin (`databaseDiskMarginBytes`) above it. It is refused, putting back nothing, on a database that was not restored from the backup, which is the scratch one while `MH_DB` still names it. Only then start every service, the scheduler and the workers now too: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate`, with `--scale mh-worker=<number>` where the lost host ran another number than four.
7. The pair that signs people's tokens was kept only on the lost host, and step 6 of the install made a new one on this host: `./mh signIn make-signing-key` says it is in place. Every token the lost host issued has stopped; sign-in sessions go on and clients renew.
8. The restored database knows the lost host's client and frontend's key, not the frontend registered in install step 8. Whoever holds the lost host's key, which was in its `frontend.env`, can state callers' addresses that the API believes, so it is revoked in this step. Register the frontend again on a terminal, for a system admin of the restored records. No screen works yet, since the frontend has no key the restored records know, so read that admin's person id on the terminal: `./mh admin add <the address they sign in with>` names the person on file who signs in with it, with their id in brackets, and asks `Go on?`: answer no, and nothing is done. (Where the address is nobody's sign-in address it names nobody and makes nobody, since no `--for` was given.) Then: `./mh client add --for=<their person id> --name="Reference frontend" --return-address=https://<the frontend's host name>/signIn/return --frontend-key --own-sign-in-pages`. The command first lists every working frontend's key, whatever it is called. The name is the lost host's, so it names the old client and the old frontend's key and asks whether to make another: answer yes. It then asks whether to revoke the frontend's keys of that name in the same step: answer yes, and the lost host's key is revoked as the new client and key are made, or nothing is. Every call made with a revoked key is refused from that moment, so a frontend still running on the lost host's key serves nothing until it is given the new one; here none is, and the frontend of this host starts with the new key below. Off a terminal it refuses and makes nothing. Put the new values in `frontend.env` as in step 8, then `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-frontend`. Remove the lost host's client on the admin screens, and revoke there any other frontend's key the command listed that no frontend uses now.
9. Open the tunnel (install step 10), and test a restore of the new host's first backup (install step 11). Drop the scratch database on purpose once all is well: `docker compose -f compose.yml -f production/compose.yml exec mh-db psql -U postgres -c 'DROP DATABASE makerhome_install'`.

Whatever was written after the backup restored is not in it.

## Replacing the master key

Replacing the master key (SEC-64, SEC-29, OPS-30) is these steps in this order. The reason for each, and what a replacement ends by design, is in the header of `server/config/app.php`. `env_file` is read when a container is made, so a changed `server.env` reaches a service only when it is made again (`--force-recreate`); restarting it is not enough.

1. Make the new key, which carries the next version, and send a sealed copy of it off the premises, where the sealed copy of the old one is kept, before it is used: `./mh config generate-key`.
2. In `server.env` (`sudoedit /etc/makerhome/server.env`), put the new key in `MH_ENCRYPTION_KEY` and move the old one into `MH_ENCRYPTION_KEY_PREVIOUS`, after any already there with a comma. Make every server service again on it, so none still encrypts under the old key: `docker compose -f compose.yml -f production/compose.yml up -d --force-recreate mh-server mh-scheduler mh-worker mh-long-worker`, with `--scale mh-worker=<number>` where another number than four is running, which this command would otherwise bring back to four.
3. List what is still under the old key, giving the new key's version (the number before its colon): `./mh oneoff reencrypt-secrets <new version>`. It first prints the master keys the process holds and refuses to go on when it does not run on that version, which means step 2 did not make it again. Encrypt all of it again, through the audit path: `./mh oneoff reencrypt-secrets <new version> --dry-run=no --for=<the admin's person id>`. It commits a batch at a time: a run that fails keeps what it committed, and is simply run again. A value no key decrypts, or one not in the encrypted form, is listed with its store and id and left as it was while the run goes on, and the run fails; put back the key it names. Only where that key is lost for good, remove the value with `./mh oneoff remove-unreadable-value <keptApartValue or keptAnswer> <id> --key-lost=<the version it names> --dry-run=no --for=<the admin's person id>`: without `--key-lost` it refuses a value under a key this process does not hold, and names the version to put back. Every run lists each worker and scheduler heard from, by its container, with the master key it says, and fails while one is on the old key, while no scheduler or no worker was heard from on the new one, and while the table they say it in is missing. A worker's row stays until it ages out, whether it stopped or not (four minutes, and an hour and two minutes for `mh-long-worker`), so a service made again in step 2 can be listed once more under its old container until then. Compare the list with `docker compose -f compose.yml -f production/compose.yml ps`: every server service of step 2 that is running is listed on the new key, and one running and not listed has not said its key yet. Then list again: `./mh oneoff reencrypt-secrets <new version>` must list nothing and say that the retired version can leave `MH_ENCRYPTION_KEY_PREVIOUS`. Only a run that ends saying so counts.
4. Take the old key out of `MH_ENCRYPTION_KEY_PREVIOUS` and make every server service again, with the command of step 2, `--scale` included where it was given there. Then, as the last act of this step, list once more: `./mh oneoff reencrypt-secrets <new version>`. It fails, naming the version, when a value names a master key the processes no longer hold, which a service still on the old key wrote after step 3, and while a worker or the scheduler still says the old key. Until it passes, put the old key back in `MH_ENCRYPTION_KEY_PREVIOUS`, make every service again and go back to step 3.
5. Keep the sealed copy of the old key until no kept backup was made before the moment step 4's last list passed, since a backup made before then may hold values under the old key, from a write run that failed and was run again among them. Then destroy it.
