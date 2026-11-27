# The Square plugin: install notes

The Square plugin takes payments through one Square seller account (`docs/design.md` section 8.2, section 8.9). It takes cards in Square's own card fields, charges a card on file, gives refunds, and reads Square's payouts, the seller's register payments and Square's notifications.

Its settings are drawn on the plugin's page from its `manifest.json`. These notes say where each value comes from, and what the token can do.

## The access token has full authority

The access token comes from the application's Credentials page in Square's Developer Console: the production token, or the sandbox token when the sandbox setting is on.

That token has full authority over the whole Square account: whoever holds it can take and give back payments, change the seller's items or change the account itself. Only a token given through Square's OAuth is limited to a list of permissions, and this plugin takes no such token (`docs/design.md` INT-6, R364).

So the application is made for this system alone, and no other tool takes payments under it. The token is stored encrypted and never shown again once it is entered. Of all that authority the plugin uses only what its manifest's `leastAuthority` lists. A scoped token is a later change.

## The settings

| Setting | Needed | Where it comes from |
|---|---|---|
| `accessToken` | Yes | The application's Credentials page, as above |
| `applicationId` | Yes | The same page. It begins `sq0idp-`, or `sandbox-sq0idb-` in the sandbox |
| `locationId` | Yes | The seller's Locations page in Square: the location online payments are taken at |
| `sandbox` | No | On only for a test account in Square's sandbox |
| `signatureKey` | No | The signature key of the application's webhook subscription, from its Webhooks page. Until it is set, notifications cannot be proven, and the door answers that it cannot take them now |
| `notificationUrl` | No | The notification address of that subscription, exactly as Square holds it: the plugin's incoming webhook address, as its page here shows it |
| `registerLocationIds` | No | The locations whose register payments are read in, separated by commas. Empty reads the online location. List the location Square invoices are sent from to read in the payments on those invoices |
| `donationCatalogIds` | No | The catalogue items or categories whose register sales are donations, separated by commas. Reading them needs the token's `ITEMS_READ`. Empty reads no sale as a donation |

The plugin cannot be switched on while a needed setting is unset. The refusal names each one.

## Square's SDK and the API version

Every call the plugin makes goes through Square's official PHP SDK, `square/square` (`docs/design.md` D291), over Laravel's HTTP client.

Each release of the SDK is written to one version of Square's API, and the server's `composer.lock` fixes the release, so the version is no setting. Make the webhook subscription under the same version: the last part of the SDK's own version number in `composer.lock`.

## What is proven, and what is still to confirm

The points that only Square can show are listed in the header of `Tests/SquareSandboxTest.php`, each with the case that proves it against the sandbox, or why the sandbox cannot show it. Those cases run with `mh test sandbox`, as that file says.
