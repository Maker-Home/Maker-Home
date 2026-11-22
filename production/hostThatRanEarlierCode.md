# A host that ran earlier code

Some changes came with no conversion of rows in the earlier form. A host installed from this code needs none of this. A host that ran code from before one of these changes does these steps by hand, at the update that brings it.

## Incoming calls keep only what their receiver keeps (INT-9)

- The change clears every stored call and rewrites no row. Rewrite the table as PostgreSQL's superuser with `VACUUM FULL incoming_webhooks`, and remove the jobs for incoming calls that waited or had failed before the update.
- After the update, read the incoming calls on the admin screens: each earlier one shows as cleared, and none still waits.
- Never start the door or a worker on the new code before the migrations are applied. `mh update` keeps that order. Started by hand between the two, every incoming call is answered as a fault.

## The change of names to the word plugin (`docs/design.md` section 4)

- The address an outside system sends its calls to changed, and the earlier one answers not found. Register each plugin's address again at its outside system, as the plugin's page shows it, and set the Square plugin's `notificationUrl` to match.
- A database that applies, in one update, both this change and the earlier migration that gave the starting system admin role the mark of a first-party frontend leaves that role without `system.plugin.changeKeys`. Give it back on the Roles screen.
- The change wrote no audit entry, and an entry keeps the names it was written with (R368). A record's history is under two names, and is asked for under both.
- The change emptied every kept idempotency answer (OPS-11). A write of money whose answer was lost as the door stopped must not be sent again until someone has read whether it went through: sent again, it would be carried out a second time.
- After the update, open each plugin's page, its settings and its webhook deliveries, and read what `mh plugins waiting` lists, before relying on them.
- A backup is restored by the version of the code that made it (OPS-35). Keep that version to hand for as long as a backup made before the update is kept.
