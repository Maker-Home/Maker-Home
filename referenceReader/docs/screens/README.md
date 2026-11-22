# What the reader's screen shows

These are the reader's screens for every scene of the stand-in server, every card on [the card page](../../demoCards.pdf), and every demonstration, drawn by the real loop and layouts through the file panel, at the e-paper panel's 400 by 300. A session's end is drawn as 17:30 whatever the time.

A test in `internal/endtoend` draws them all again and fails if one has changed, so a change to a layout shows up in review as a changed picture. When the change is meant, make them again:

```sh
REMAKE_SCREENS=1 go test ./internal/endtoend -run TestTheGallery
```

That rewrites this file too.

| Screen | What it is |
|---|---|
| <img src="scene-frontDoor.png" width="200" alt="scene-frontDoor"> | The scene `frontDoor`, Front door: A door. The waiting screen shows a link to the classes as a QR code, and anyone scanned is let in. |
| <img src="scene-laserFree.png" width="200" alt="scene-laserFree"> | The scene `laserFree`, Laser cutter: A machine that is free. A scan opens a session until a set time, and scanning again or pressing Done ends it. |
| <img src="scene-laserNeedsClass.png" width="200" alt="scene-laserNeedsClass"> | The scene `laserNeedsClass`, Laser, class needed: The same machine for a person without its class: every scan is refused as not certified, except the card of a member who has it. |
| <img src="scene-printer.png" width="200" alt="scene-printer"> | The scene `printer`, 3D printer: A machine whose session runs on: scanning again gives more time, and only the time running out ends it. |
| <img src="scene-classInSession.png" width="200" alt="scene-classInSession"> | The scene `classInSession`, Class in session: The classroom door while a class is on. The waiting screen names the class and when it ends. |
| <img src="scene-laserOutOfService.png" width="200" alt="scene-laserOutOfService"> | The scene `laserOutOfService`, Laser out of service: The machine out of service: the reader shows why, on its own screen, and refuses every scan. |
| <img src="scene-laserShort.png" width="200" alt="scene-laserShort"> | The scene `laserShort`, Laser, one minute: The laser cutter with a session of one minute, to see a session end by itself when its time runs out. |
| <img src="scene-serverSilent.png" width="200" alt="scene-serverSilent"> | The scene `serverSilent`, Server not answering: A server that does not answer: the reader says it cannot reach the server, and lets nobody in. A scene card still works. |
| <img src="scene-doorUnlocked.png" width="200" alt="scene-doorUnlocked"> | The scene `doorUnlocked`, Door unlocked: A door the server keeps unlocked for a class: the reader holds its latch on and says no scan is needed, until the server says otherwise or stops answering. A scan is still checked. |
| <img src="scene-ownWords.png" width="200" alt="scene-ownWords"> | The scene `ownWords`, Reader's own words: A server that sends no waiting screen: the reader shows the words in its own settings. |
| <img src="card-scene-frontDoor.png" width="200" alt="card-scene-frontDoor"> | `scene:frontDoor`, front door, scanned in the scene `frontDoor` |
| <img src="card-scene-laserFree.png" width="200" alt="card-scene-laserFree"> | `scene:laserFree`, laser cutter, scanned in the scene `frontDoor` |
| <img src="card-scene-laserNeedsClass.png" width="200" alt="card-scene-laserNeedsClass"> | `scene:laserNeedsClass`, laser, class needed, scanned in the scene `frontDoor` |
| <img src="card-scene-printer.png" width="200" alt="card-scene-printer"> | `scene:printer`, 3D printer, scanned in the scene `frontDoor` |
| <img src="card-scene-classInSession.png" width="200" alt="card-scene-classInSession"> | `scene:classInSession`, class in session, scanned in the scene `frontDoor` |
| <img src="card-scene-laserOutOfService.png" width="200" alt="card-scene-laserOutOfService"> | `scene:laserOutOfService`, laser out of service, scanned in the scene `frontDoor` |
| <img src="card-scene-laserShort.png" width="200" alt="card-scene-laserShort"> | `scene:laserShort`, laser, one minute, scanned in the scene `frontDoor` |
| <img src="card-scene-serverSilent.png" width="200" alt="card-scene-serverSilent"> | `scene:serverSilent`, server not answering, scanned in the scene `frontDoor` |
| <img src="card-scene-doorUnlocked.png" width="200" alt="card-scene-doorUnlocked"> | `scene:doorUnlocked`, door unlocked, scanned in the scene `frontDoor` |
| <img src="card-scene-ownWords.png" width="200" alt="card-scene-ownWords"> | `scene:ownWords`, reader's own words, scanned in the scene `frontDoor` |
| <img src="card-member.png" width="200" alt="card-member"> | `member`, a member, scanned in the scene `frontDoor`. Let in at a door. At a machine it opens a session, and is refused where the class is needed. |
| <img src="card-member2.png" width="200" alt="card-member2"> | `member2`, another member, scanned in the scene `laserFree` just after `member`. At a machine in use by the first member, refused as in use. The session goes on. |
| <img src="card-allow.png" width="200" alt="card-allow"> | `allow`, a member who has the class, scanned in the scene `laserNeedsClass`. Allowed even where the class is needed. At a machine it opens a session. |
| <img src="card-overdue.png" width="200" alt="card-overdue"> | `overdue`, a member behind on dues, scanned in the scene `frontDoor`. Let in at a door, with a word about the payment. |
| <img src="card-refuse.png" width="200" alt="card-refuse"> | `refuse`, a member without the class, scanned in the scene `frontDoor` |
| <img src="card-refuse-credentialUnknown.png" width="200" alt="card-refuse-credentialUnknown"> | `refuse-credentialUnknown`, a code nobody holds, scanned in the scene `frontDoor` |
| <img src="card-refuse-badgeExpired.png" width="200" alt="card-refuse-badgeExpired"> | `refuse-badgeExpired`, a badge code too old, scanned in the scene `frontDoor` |
| <img src="card-refuse-badgeReplayed.png" width="200" alt="card-refuse-badgeReplayed"> | `refuse-badgeReplayed`, a badge code used twice, scanned in the scene `frontDoor` |
| <img src="card-refuse-enrollmentRevoked.png" width="200" alt="card-refuse-enrollmentRevoked"> | `refuse-enrollmentRevoked`, a phone no longer enrolled, scanned in the scene `frontDoor` |
| <img src="card-refuse-suspended.png" width="200" alt="card-refuse-suspended"> | `refuse-suspended`, a member suspended, scanned in the scene `frontDoor` |
| <img src="card-refuse-outOfService.png" width="200" alt="card-refuse-outOfService"> | `refuse-outOfService`, what it guards is out of service, scanned in the scene `frontDoor` |
| <img src="card-refuse-inUse.png" width="200" alt="card-refuse-inUse"> | `refuse-inUse`, a machine someone else is using, scanned in the scene `frontDoor` |
| <img src="card-refuse-noMembership.png" width="200" alt="card-refuse-noMembership"> | `refuse-noMembership`, a person with no membership, scanned in the scene `frontDoor` |
| <img src="card-refuse-membershipPending.png" width="200" alt="card-refuse-membershipPending"> | `refuse-membershipPending`, a member not joined yet, scanned in the scene `frontDoor` |
| <img src="card-refuse-membershipLapsed.png" width="200" alt="card-refuse-membershipLapsed"> | `refuse-membershipLapsed`, a member whose dues are unpaid, scanned in the scene `frontDoor` |
| <img src="card-refuse-outsideHours.png" width="200" alt="card-refuse-outsideHours"> | `refuse-outsideHours`, a member outside their hours, scanned in the scene `frontDoor` |
| <img src="card-refuse-passNotValidNow.png" width="200" alt="card-refuse-passNotValidNow"> | `refuse-passNotValidNow`, a class pass at the wrong time, scanned in the scene `frontDoor` |
| <img src="card-refuse-passNotValidHere.png" width="200" alt="card-refuse-passNotValidHere"> | `refuse-passNotValidHere`, a class pass at the wrong door, scanned in the scene `frontDoor` |
| <img src="card-refuse-agreementMissing.png" width="200" alt="card-refuse-agreementMissing"> | `refuse-agreementMissing`, a person who has not signed, scanned in the scene `frontDoor` |
| <img src="card-refuse-ageLimit.png" width="200" alt="card-refuse-ageLimit"> | `refuse-ageLimit`, a person under the age limit, scanned in the scene `frontDoor` |
| <img src="card-refuse-guardianRequired.png" width="200" alt="card-refuse-guardianRequired"> | `refuse-guardianRequired`, a youth with no guardian, scanned in the scene `frontDoor` |
| <img src="card-refuse-certificationExpired.png" width="200" alt="card-refuse-certificationExpired"> | `refuse-certificationExpired`, a member whose class ran out, scanned in the scene `frontDoor` |
| <img src="card-refuse-ruleDenied.png" width="200" alt="card-refuse-ruleDenied"> | `refuse-ruleDenied`, a rule says no, scanned in the scene `frontDoor` |
| <img src="card-bare-membershipLapsed.png" width="200" alt="card-bare-membershipLapsed"> | `bare-membershipLapsed`, a member whose dues are unpaid, scanned in the scene `frontDoor`. The server gives only its reason, and the reader words it. |
| <img src="card-bare-guardianRequired.png" width="200" alt="card-bare-guardianRequired"> | `bare-guardianRequired`, a youth with no guardian, scanned in the scene `frontDoor`. The server gives only its reason, and the reader words it. |
| <img src="card-bare-certificationMissing.png" width="200" alt="card-bare-certificationMissing"> | `bare-certificationMissing`, a member without the class, scanned in the scene `frontDoor`. The server gives only its reason, and the reader words it. |
| <img src="card-bare-somethingNew.png" width="200" alt="card-bare-somethingNew"> | `bare-somethingNew`, a reason the reader does not know, scanned in the scene `frontDoor`. A reason too new for the reader, which says only that it is not allowed. |
| <img src="card-caller-permissionMissing.png" width="200" alt="card-caller-permissionMissing"> | `caller-permissionMissing`, the reader may not check now, scanned in the scene `frontDoor`. It sends no scan until it may again, and comes back within about 10 seconds. |
| <img src="card-caller-addressBlocked.png" width="200" alt="card-caller-addressBlocked"> | `caller-addressBlocked`, the reader's address is blocked, scanned in the scene `frontDoor`. It comes back by itself within about 10 seconds. |
| <img src="card-caller-overLimit.png" width="200" alt="card-caller-overLimit"> | `caller-overLimit`, the reader asked too often, scanned in the scene `frontDoor`. Every scan is refused so for the next 30 seconds. |
| <img src="card-caller-malformed.png" width="200" alt="card-caller-malformed"> | `caller-malformed`, a request the server cannot read, scanned in the scene `frontDoor`. It comes back by itself within about 10 seconds. |
| <img src="card-caller-requestTooLarge.png" width="200" alt="card-caller-requestTooLarge"> | `caller-requestTooLarge`, a request too large, scanned in the scene `frontDoor`. It comes back by itself within about 10 seconds. |
| <img src="demonstration-frontDoor.png" width="200" alt="demonstration-frontDoor"> | The demonstration `frontDoor`, Front door, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-frontDoor-member.png" width="200" alt="demonstration-frontDoor-member"> | `member` scanned in the demonstration `frontDoor`, answered by its script with the latch off. |
| <img src="demonstration-laserFree.png" width="200" alt="demonstration-laserFree"> | The demonstration `laserFree`, Laser cutter, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-laserFree-member.png" width="200" alt="demonstration-laserFree-member"> | `member` scanned in the demonstration `laserFree`, answered by its script with the latch off. |
| <img src="demonstration-laserNeedsClass.png" width="200" alt="demonstration-laserNeedsClass"> | The demonstration `laserNeedsClass`, Laser, class needed, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-laserNeedsClass-member.png" width="200" alt="demonstration-laserNeedsClass-member"> | `member` scanned in the demonstration `laserNeedsClass`, answered by its script with the latch off. |
| <img src="demonstration-printer.png" width="200" alt="demonstration-printer"> | The demonstration `printer`, 3D printer, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-printer-member.png" width="200" alt="demonstration-printer-member"> | `member` scanned in the demonstration `printer`, answered by its script with the latch off. |
| <img src="demonstration-classInSession.png" width="200" alt="demonstration-classInSession"> | The demonstration `classInSession`, Class in session, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-classInSession-member.png" width="200" alt="demonstration-classInSession-member"> | `member` scanned in the demonstration `classInSession`, answered by its script with the latch off. |
| <img src="demonstration-laserOutOfService.png" width="200" alt="demonstration-laserOutOfService"> | The demonstration `laserOutOfService`, Laser out of service, waiting. A demonstration's screens are the real ones. |
| <img src="demonstration-laserOutOfService-member.png" width="200" alt="demonstration-laserOutOfService-member"> | `member` scanned in the demonstration `laserOutOfService`, answered by its script with the latch off. |
| <img src="demonstration-unknown.png" width="200" alt="demonstration-unknown"> | A demonstration the reader does not have, here `backDoor`: it refuses every scan and checks nothing. |
| <img src="setUp-notSetUp.png" width="200" alt="setUp-notSetUp"> | A reader with no key: scan the key the Hardware page shows. The foot has the Pi's address, to load a key by hand. |
| <img src="setUp-keyNotGood.png" width="200" alt="setUp-keyNotGood"> | A key the server refuses: replaced on the server since, or revoked. The reader goes on waiting for a good one. |
| <img src="setUp-firstHour.png" width="200" alt="setUp-firstHour"> | A reader with a working key in the first hour after the computer started, 20 minutes in: a key scanned now is taken over its own, and the minutes left are counted down. |
| <img src="setUp-closed.png" width="200" alt="setUp-closed"> | A key scanned at a reader whose key works, after the first hour. It changes nothing, and the key is never sent to the access check: turning the reader off and on opens the hour again. |
| <img src="setUp-anotherServer.png" width="200" alt="setUp-anotherServer"> | A key that names another server, scanned after the first hour at a reader that belongs to a server, by its settings or learned. It uses nothing from the key: turning the reader off and on, or a reset at the reader, moves it. |
| <img src="setUp-noServer.png" width="200" alt="setUp-noServer"> | A key that names no server, scanned at a reader that belongs to none yet. It needs the key as the Hardware page shows it, which carries the server's address. |
| <img src="setUp-cannotReach.png" width="200" alt="setUp-cannotReach"> | A key scanned after the first hour at a reader that holds a key and cannot reach its server. It keeps its key, since a fault in the network is no reason to drop it: turning the reader off and on sets it up again. |
