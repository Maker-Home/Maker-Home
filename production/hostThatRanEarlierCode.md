# A host that ran earlier code

Some changes came with no conversion of rows in the earlier form. A host installed from this code needs none of this. A host that ran code from before one of these changes does these steps by hand, at the update that brings it.

## Incoming calls keep only what their receiver keeps (INT-9)

- The change clears every stored call and rewrites no row. Rewrite the table as PostgreSQL's superuser with `VACUUM FULL incoming_webhooks`, and remove the jobs for incoming calls that waited or had failed before the update.
- After the update, read the incoming calls on the admin screens: each earlier one shows as cleared, and none still waits.
- Never start the door or a worker on the new code before the migrations are applied. `mh update` keeps that order. Started by hand between the two, every incoming call is answered as a fault.

## The change of names to the word plugin (`docs/reference/glossary.md`)

- The address an outside system sends its calls to changed, and the earlier one answers not found. Register each plugin's address again at its outside system, as the plugin's page shows it, and set the Square plugin's `notificationUrl` to match.
- Nothing of the starting system admin role is given back by hand: the change that holds permissions one by one gives each starting role its list again, and the system admin All permissions.
- The change wrote no audit entry, and an entry keeps the names it was written with (R368). A record's history is under two names, and is asked for under both.
- The change emptied every kept idempotency answer (OPS-11). A write of money whose answer was lost as the door stopped must not be sent again until someone has read whether it went through: sent again, it would be carried out a second time.
- After the update, open each plugin's page, its settings and its webhook deliveries, and read what `mh plugins waiting` lists, before relying on them.
- A backup is restored by the version of the code that made it (OPS-35). Keep that version to hand for as long as a backup made before the update is kept.

## The one environment file (OPS-21)

- Before the update, join the six files of `/etc/makerhome` into the one file, in the template's order: `sudo sh -c 'cd /etc/makerhome && cat server.env search.env frontend.env web.env database.env tunnel.env > makerhome.env && chown root:makerhome makerhome.env && chmod 0640 makerhome.env'`. A name in two of them, such as `MH_ENVIRONMENT`, takes its last value. `TYPESENSE_API_KEY` is read no more: the engine is given `MH_SEARCH_KEY`, the same value.
- Add `COMPOSE_ENV_FILES=/etc/makerhome/makerhome.env` to the service account's profile, beside `COMPOSE_FILE` (install step 1), and check it with `sudo -iu makerhome printenv COMPOSE_ENV_FILES`. The `mh update` that brings the change runs as the earlier code, which names no environment file, and its compose commands are refused without it.
- Keep the six files until the update has ended: the earlier code knows a production host by `server.env`. Then remove them.

## The checkout's path inside the containers, and an update with no person (OPS-19, OPS-5)

- The change moves the checkout inside the containers from `/srv/makerhome` to `/opt/makerhome`. The `mh update` that brings it runs as the earlier code, which hands its steps to the old path: it stops after the pull, at installing the packages, and leaves everything stopped, as it says.
- Run `./mh update` again, with no `--for`. The new code reads the earlier code's unfinished line and resumes that update: it takes no second backup, keeps the version left, installs the packages at the new path, migrates, and starts the connector again at its end where the line says it was stopped. The finished line keeps the person's id where the account would now stand.
- Going back to a version from before this change, then updating from it, runs that earlier code: its `mh update` needs `--for=<person id>` again, and runs only as the service account (`sudo -iu makerhome`).
- Moving the checkout on the host itself is its own procedure, [movingTheCheckout.md](movingTheCheckout.md), done before or after this update, never during it.

## Go on the host (OPS-5)

- Before the update that brings it, install Go as [README.md](README.md) step 14 says. Without it the update refuses before it stops anything.
- That update builds all three Go programs, since no `bin/` holds one yet, and fetches the toolchain their `go.mod` asks for. It needs the network, and takes a few minutes with the door stopped.
