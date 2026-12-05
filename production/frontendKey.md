# The frontend's key

The frontend signs people in on its own pages only with a key that passes on sign-ins and names its client (API-13, API-17). A key's permissions are not edited: a new key is made in its place.

The upgrade that holds permissions one by one empties every key's permissions, the frontend's among them. Once it is installed, the frontend serves nothing until it is given a new key by the command line tool, as below.

## Giving the frontend a new key

A system admin of the records runs, on a terminal, as the service account in `/srv/makerhome`:

```
./mh client add-key --client=<the frontend's client id> --for=<their person id> --own-sign-in-pages
```

The client's id is `MH_CLIENT_ID` in the environment file, `/etc/makerhome/makerhome.env`. The command lists the client's working frontend's keys and asks whether to revoke them in the same step: answer yes, and the old key stops as the new one is made. The frontend then serves nothing until it has the new key, so at once put it in the environment file as `MH_FRONTEND_KEY`, check `MH_FRONTEND_ADDRESSES` there, and run:

```
docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env up -d --force-recreate mh-frontend
```

Off a terminal it makes the key and leaves the old ones working, and says so; revoke them on the admin screens.

A key outlives the admin who made it, so nobody is locked out of signing in. When that admin leaves or loses the role, the key is reported once, in the security events queue and by an alert, and a current system admin replaces it the same way. Removing the frontend's client on the admin screens revokes every key that names it.

## An alert that the key called from a new address

The alert's line in the stored log, on the log screen, carries the key's id and the address. The frontend calls from the stack's private network `frontend`; see its range with:

```
docker network inspect makerhome-production_frontend
```

- An address outside that range is a true alert: someone else holds the key. Revoke it, give the frontend a new one as above, and see `docs/workflows.md` W-115.
- An address inside it is the frontend's own container, which got a new address when it was made again. As built, that alerts too (SEC-28).

As built, a key's first call raises no alert.
