# The Square plugin: install notes

The Square plugin takes payments through one Square seller account (`docs/design.md` section 8.2, section 8.9). It shows Square's own card fields at a checkout, keeps a card on file and charges it later with the payer away, gives back all or part of a payment, reads what Square paid out with its fees, reads the payments taken at the seller's register, and hears the notifications Square posts. Its settings are drawn on the plugin's page from its `manifest.json`. These notes say where each value comes from, and what the token can do.

## The access token has full authority

The access token comes from the application's Credentials page in Square's Developer Console: the production token, or the sandbox token when the sandbox setting is on. That token has full authority over the whole Square account. Square holds only a token given through its OAuth to a list of permissions, and this plugin takes no such token. Whoever holds the token can do anything the account can, such as take and give back payments, change the seller's items or change the account itself (`docs/design.md` INT-6, R364).

So the application is made for this system alone, and no other tool takes payments under it. The token is stored encrypted and never shown again once it is entered. Of all that authority the plugin uses only what its manifest's `leastAuthority` lists. A scoped token is a later change.

## The settings

| Setting | Needed | Where it comes from |
|---|---|---|
| `accessToken` | Yes | The application's Credentials page, as above |
| `applicationId` | Yes | The same page. It begins `sq0idp-`, or `sandbox-sq0idb-` in the sandbox |
| `locationId` | Yes | The seller's Locations page in Square: the location online payments are taken at |
| `squareVersion` | Yes | The application's Credentials page, as below |
| `sandbox` | No | On only for a test account in Square's sandbox |
| `signatureKey` | No | The signature key of the application's webhook subscription, from its Webhooks page. Until it is set, notifications cannot be proven, and the door answers that it cannot take them now |
| `notificationUrl` | No | The notification address of that subscription, exactly as Square holds it: the plugin's incoming webhook address, as its page here shows it |
| `registerLocationIds` | No | The locations whose register payments are read in, separated by commas. Empty reads the online location |

The plugin cannot be put in use while a needed setting is unset. The refusal names each one.

## The API version

Every call the plugin makes names a version of Square's API, in its `Square-Version` header, and the webhook subscription is made under one too. No version is written in the plugin's code or in these notes.

Square shows the version an application is set to on the application's Credentials page in its Developer Console. Production and the sandbox each have their own. A call that names no version is answered under that one, and every answer says, in its own `Square-Version` header, the version it was made under (Square's guide to versioning, `https://developer.squareup.com/docs/build-basics/versioning-overview`). Read the version on that page, for the environment the plugin is set to, and enter it in the `squareVersion` setting exactly as Square writes it.

The plugin's own test reads the version Square answered under. It fails, and says both versions, when that is not the version set. The plugin has been run against Square's sandbox under the version its Credentials page showed, and not yet against a real account (`docs/design.md` section 8.2, R365).

## What is proven, and what is still to confirm

The points that only Square can show are listed in the header of `Tests/SquareSandboxTest.php`, each with the case that proves it against the sandbox, or why the sandbox cannot show it. Those cases run with `mh test sandbox`, as that file says.
