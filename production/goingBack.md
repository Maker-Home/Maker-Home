# Going back to the version left

The previous version is the code an update left, with the newest backup made before it: the update's own where it was run with `--backup`, and otherwise the nightly one (OPS-5). Whatever was written after that backup is not in it. Every command runs as the service account in `/opt/makerhome` ([README.md](README.md)).

1. Read the last line of `production/updateHistory`: the time, the version left, and whether it took a backup. The backup is the newest `database-<time>-<batch>.mhbk` in `/var/lib/makerhome/backups` made before that time; `./mh backup status` shows the newest of all. Where an update that stopped nothing failed after its pull, the next run closes its line as abandoned and begins from the code that failed run pulled, so the version really left is the abandoned line's, above the last.
2. Stop what writes, and the door: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env stop mh-web mh-scheduler mh-worker mh-long-worker`.
3. Find out whether the update migrated anything. An update that said it brought no database migration, or that stopped before it printed "Applying the pending migrations", at the build, at an install of the packages, at finding them or at building the routes and views, migrated nothing: going back is the code alone, steps 6 and 9, with no restore and no `mh` command first, since `vendor/` may not match the new code and `mh` may not run on it. Otherwise, with the new code still checked out, `git diff --name-only <the version left> HEAD -- server/database/migrations` lists the migrations it brought, and `./mh db status` lists those still pending. When every one it brought is still pending, or it brought none, the database is as the old code left it: going back is the code alone, steps 6 and 9, and no restore.
4. Otherwise, make the empty database to restore into, as PostgreSQL's superuser, owned by the server's account:

   ```
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres -c 'CREATE DATABASE <a new database name> OWNER makerhome'
   ```

5. Restore the backup into it, never over the live one (OPS-35), while the code still matches the live database's tables: `./mh backup restore <the backup's name> --into=<the new database name> --for=<person id>`.
6. Put the code back, and its packages:

   ```
   git checkout <the version left>
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer install --no-dev --no-interaction --no-scripts
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/server mh-composer composer run-script pre-autoload-dump
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/referenceFrontend mh-composer composer install --no-dev --no-interaction --no-scripts
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build mh-server mh-frontend
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan package:discover
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan package:discover
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan route:cache
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan view:cache
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-server php server/artisan mh:catalogues:cache
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan route:cache
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec --user "$(id -u):$(id -g)" mh-frontend php artisan view:cache
   ```

   The last five build the old code's routes, views and compiled catalogue again. PHP's code cache reads a changed file within a minute, and the server's preloaded framework only when its PHP-FPM starts, so steps 8 and 9 make the server and the frontend again on the old code.

7. After a restore, set `MH_DB` in the environment file to the new database, and install the disk probe in it, which a restore leaves unable to read the disk (OPS-11): `./mh db disk-probe | docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T mh-db psql -U postgres -d <the new database name> -v ON_ERROR_STOP=1 --single-transaction`.
8. After a restore, start the server alone on the restored database, and nothing else yet: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate mh-server`. Then put back the stored files: `./mh backup restore-files <the backup's name> --for=<person id>`. It puts back every file a record names that its storage plugin does not hold whole, changes no record, and can be run again. It is refused while the server is not on the database the backup was restored into. It needs the backup of the stored files' size free on the host's own disk, plus the disk margin. It ends by checking every record's file against its size and SHA-256, and fails printing each file still not held whole. A file kept since the backup has no record now: `./mh files unrecorded` names each one, and changes nothing. Nothing else runs meanwhile, so no member is served and no nightly backup runs while the files are not back.
9. Start everything on the old code: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate`, with `--scale mh-worker=<number>` where another number than four was running. `./mh db status` ends with the database host's free disk. Where the record's last line says the update stopped the connector, start it again (install step 10).

The record's last line stays unfinished. The next `mh update` closes it as abandoned and is an update of its own. The database the update migrated is kept as it was, to find out what went wrong; drop it only on purpose.

To come forward again later, put the branch the host follows back on the version left, so the next update records the version really running, then update:

```
git checkout -B <the branch the host follows> <the version left>
./mh update
```

## Jobs waiting on a migration

An update stops where a migration refuses to run while jobs wait under a name it changes, and says how many wait (OPS-11). The workers are stopped and the code is replaced, so nothing can empty the queue there. Go back to the version left by the steps above, keep the door and the scheduler stopped until the workers have emptied the job queue, and run `mh update` again. For that, in place of step 9, start the workers alone, adding `--scale mh-worker=<number>` where another number than four was running:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --build --force-recreate mh-worker mh-long-worker
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec mh-db psql -U postgres -d <the database MH_DB names> -c 'SELECT count(*) FROM jobs'
```

When the second command prints 0, come forward as above.
