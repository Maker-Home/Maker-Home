# Replacing the master key

Replacing the master key, `MH_ENCRYPTION_KEY` (SEC-64, SEC-29, OPS-30), is these steps in this order. The reason for each is in the header of `server/config/app.php`. Every command runs as the service account in `/opt/makerhome` ([README.md](README.md)).

A changed environment file reaches a service only when it is made again (`--force-recreate`). Restarting it is not enough.

1. Make the new key, which carries the next version, and send a sealed copy of it off the premises, where the sealed copy of the old one is kept, before it is used: `./mh config generate-key`.
2. In the environment file (`sudoedit /etc/makerhome/makerhome.env`), put the new key in `MH_ENCRYPTION_KEY` and move the old one into `MH_ENCRYPTION_KEY_PREVIOUS`, after any already there with a comma. Make every server service again on it, so none still encrypts under the old key: `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-server mh-scheduler mh-worker mh-long-worker`, with `--scale mh-worker=<number>` where another number than four is running, which this command would otherwise bring back to four.
3. List what is still under the old key, giving the new key's version (the number before its colon): `./mh oneoff reencrypt-secrets <new version>`. It refuses to go on when the process does not run on that version, which means step 2 did not make it again. Encrypt all of it again, through the audit path:

   ```
   ./mh oneoff reencrypt-secrets <new version> --dry-run=no --for=<the admin's person id>
   ```

   It commits a batch at a time: a run that fails keeps what it committed, and is simply run again. A value no key decrypts, or one not in the encrypted form, is listed with its store and id and left as it was, and the run fails; put back the key it names. Only where that key is lost for good, remove the value:

   ```
   ./mh oneoff remove-unreadable-value <keptApartValue or storedResponse> <id> --key-lost=<the version it names> --dry-run=no --for=<the admin's person id>
   ```

   Every run lists each worker and scheduler heard from, by its container, with the master key it says, and fails while one is on the old key or while no scheduler or no worker was heard from on the new one. A worker's row stays until it ages out (four minutes, and an hour and two minutes for `mh-long-worker`), so a service made again in step 2 can be listed once more under its old container until then. Compare the list with `docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env ps`: every server service of step 2 that is running is listed on the new key. Then list again: `./mh oneoff reencrypt-secrets <new version>` must list nothing and say that the retired version can leave `MH_ENCRYPTION_KEY_PREVIOUS`. Only a run that ends saying so counts.
4. Take the old key out of `MH_ENCRYPTION_KEY_PREVIOUS` and make every server service again, with the command of step 2, `--scale` included where it was given there. Then, as the last act of this step, list once more: `./mh oneoff reencrypt-secrets <new version>`. It fails, naming the version, when a value names a master key the processes no longer hold, and while a worker or the scheduler still says the old key. Until it passes, put the old key back in `MH_ENCRYPTION_KEY_PREVIOUS`, make every service again and go back to step 3.
5. Keep the sealed copy of the old key until no kept backup was made before the moment step 4's last list passed, since such a backup may hold values under the old key. Then destroy it.
