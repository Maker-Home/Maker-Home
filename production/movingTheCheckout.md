# Moving the checkout

The checkout is at `/opt/makerhome` (OPS-19). A host installed with it at `/srv/makerhome` moves it once, by these steps. Nothing is lost by the move: the checkout holds the code, its packages and the record of updates, and every other datum is in Docker's volumes, in `/var/lib/makerhome/backups` and in `/etc/makerhome`, which stay where they are. The volumes belong to the project `makerhome-production`, which the compose file names, so they do not follow the folder's path.

1. As the service account in `/srv/makerhome`, check that no update is under way: the last line of `production/updateHistory` must not end `; unfinished`. Where it does, finish that update with `./mh update` first. Then stop every service, the tunnel's connector among them, noting first whether the connector is running and how many workers run:

   ```
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env --profile tunnel ps
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env --profile tunnel stop
   ```

2. Move the folder, keeping its owner:

   ```
   sudo mv /srv/makerhome /opt/makerhome
   ```

3. As the service account in `/opt/makerhome`, make every service again, so that each mounts the checkout from its new place, with `--scale mh-worker=<number>` where another number than four was running:

   ```
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate
   docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps
   ```

4. Where the connector was running, start it again (install step 10 of [README.md](README.md)).
5. Change anything else on the host that names `/srv/makerhome`, such as a system admin's own shortcut to `mh`. `./mh db status` and the health address (install step 12) say the system is up.
