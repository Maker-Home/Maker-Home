# Bench checklist

Work through this with the reader in front of you and the stand-in server running on the Pi (`sudo sh install.sh --standin`). Each line is something to do and what you should see. The screen is slow: a full draw takes about half a minute, and a quick one about two seconds, so give it time before you call something wrong.

Follow along in a second window with `journalctl -u makerhome-reader -u makerhome-standin -u makerhome-update -f`. If a line doesn't hold, note what you saw and what the journal said. With `-pages :8080` in the stand-in's flags, `http://<the Pi's address>:8080/bench/readers` shows what the stand-in knows of the reader.

The door, device and layout sections below use the stand-in's scenes, where it acts as a real server and the relay switches for real, so nothing needs restarting between them. Change the scene by scanning its card from [`demoCards.pdf`](../demoCards.pdf), or with its button under "For a bench" on `http://<the Pi's address>:8080/bench`. The screen says the scene's name at once, if the screen's settings have `showAnswers` set, and the new waiting screen follows within about ten seconds. The pictures in [`screens`](screens/README.md) show what each screen should look like. Demonstrations have a section of their own at the end.

## Start-up

1. Pull the Pi's power, wait ten seconds, plug it back in. The relay stays off the whole time. The screen keeps its old picture until the reader is up, then draws the waiting screen in full, with a tick in the box at the top right.
2. `sudo systemctl stop makerhome-standin`, then `sudo systemctl restart makerhome-reader`. Within a minute the screen says "Out of order, Cannot reach the server", with a cross in the box. Start the stand-in again. Within ten seconds the waiting screen comes back.
3. Move the key away: `sudo mv /etc/makerhome-reader/key /root/key`. Restart the reader. The screen says "Not set up" and "Scan the key the Hardware page shows", with the address to load a key at under it. Move the key back. Within ten seconds the waiting screen comes back, with no restart.
4. Unplug the scanner. Within a few seconds the screen says "Out of order, The scanner or a button is not answering". Plug it back in. Within ten seconds the waiting screen comes back.
5. `sudo systemctl stop makerhome-reader`. The relay is off and the screen says "Out of order, The reader has stopped" before the command returns. `sudo systemctl start makerhome-reader` brings it back.
5a. Open `/etc/makerhome-reader/settings.json`. A file written before the word was `type` names each block's plugin with `kind`, and the reader reads it as it is. Change the latch's `kind` to `type` and restart the reader: it starts as before. Give the latch both, `"type": "pin", "kind": "standIn"`, and restart: the reader doesn't start, and the journal says the latch `gives "pin" as its type and "standIn" as its kind: give its type alone`. Put the file back and restart.

## A door

Scan `scene:frontDoor`, and set `"device": ""` in the settings.

6. Look at the waiting screen. It shows "Welcome to Makerspace" in the red bar, "Front door" as the place, a QR code and three lines about classes.
7. Scan `member`. The buzzer beeps once, the light comes on, the relay clicks on, and with `showAnswers` set the screen says "Sam R., Welcome in". After the settings' `openFor` seconds the relay clicks off, the light goes out and the waiting screen comes back. Scan `overdue`: the same, with "Payment overdue".
8. Scan the same code twice quickly. Only the first counts.
9. Scan a code reading `refuse`. The buzzer gives a long beep, the relay stays off, and the screen says "Not certified" with "Take Laser Basics" in a box under it.
10. Scan `refuse-membershipLapsed`, then `bare-guardianRequired`. The first shows the server's words ("Dues not paid, Pay to use this"), the second the reader's own ("Guardian needed, Come with your guardian"). Neither shows the code you scanned or a word like `guardianRequired`.
10a. Scan `caller-permissionMissing`. The relay stays off and the screen says "Out of order, This reader may not check codes just now". Within ten seconds the waiting screen comes back by itself. Scan `caller-overLimit`: "Too busy, Try again in a minute", and every scan is refused like that for 30 seconds.
10b. Scan `scene:serverSilent`. Within about half a minute the screen says "Out of order, Cannot reach the server", with a cross in the box. Scan `member`: the relay stays off. Scan `scene:frontDoor`: the screen says "Front door, Scene now playing", and the waiting screen comes back.
10c. Scan `scene:doorUnlocked`. Within 15 seconds, with nobody scanning, the relay clicks on, the light comes on (its settings name `unlocked`), the buzzer stays quiet, and the screen says "Unlocked, No scan needed". Scan `refuse-suspended`: the refusal shows for a few seconds, the relay stays on, and "Unlocked" comes back.
10d. Scan `scene:frontDoor`. The screen says "Front door, Scene now playing", and within 15 seconds the relay clicks off and the waiting screen comes back.
10e. Scan `scene:doorUnlocked` again, and once the relay is on, unplug the network cable or switch off the Wi-Fi. Within 20 seconds the relay clicks off, and soon after the screen says it cannot reach the server. Plug it back in, and the door is unlocked again within about half a minute.
10f. With `scene:doorUnlocked` playing, press the page's "Mark out of service". Within 15 seconds the relay clicks off and the screen says "Out of service", and the relay stays off. Lift the mark, and the door is unlocked again. Start a demonstration from the page: the relay clicks off and stays off while it plays, though the stand-in still says the door is unlocked. End it, and the door is unlocked again.
10g. The watchdog. `systemctl show makerhome-reader --property WatchdogUSec` says `30s`, and `systemctl show --property RuntimeWatchdogUSec` says `15s`. With `scene:doorUnlocked` playing and the relay on, freeze the reader with `sudo systemctl kill -s SIGSTOP makerhome-reader`. Within 40 seconds the journal says the watchdog timed out, the relay clicks off, and the reader starts again and unlocks the door. Then kill it with `sudo systemctl kill -s SIGKILL makerhome-reader`: the relay clicks off within a second or two, before the reader starts again 5 seconds later.

## A device

Scan `scene:laserFree`. Fit a `doneButton` input if you have a button wired.

11. The waiting screen shows a QR code at the left, and beside it "Laser cutter", "Free" in a box, and "Needs Laser Basics", with "Scan QR for next class" under them and "Scan your badge to use" at the foot. A phone opens the made-up class page from the code.
12. Scan `member`. The relay clicks on and stays on. The screen shows "Sam R., Laser cutter ready" and "Until" with the time it will end.
13. Scan `member2`. The screen says "In use" for a few seconds, the relay stays on, and the session screen comes back.
14. Press Done. The relay clicks off and the screen goes back to the device with "Free". Scanning `member` again instead does the same, with "Session ended" and how long it lasted for a few seconds first.
15. Scan `scene:laserShort`, then `member`, and wait a minute without pressing Done. The relay clicks off by itself and the device shows "Free".
16. Scan `scene:printer`, then `member`, and `member` again after a few seconds. The second line says "Session extended" and the relay stays on.
17. Scan `scene:laserNeedsClass`, then `member`: "Not certified" and "Take Laser Basics" beside the same QR code, and the relay stays off. Scan `allow`: a session opens.
18. Scan `scene:laserOutOfService`. Within about ten seconds, with nobody scanning, the screen says "Out of service", "The lens is being cleaned", and that it clears by itself. Scanning is refused. Scan `scene:laserFree` and the device comes back. The page's "Mark out of service" button, or `sudo systemctl kill -s USR1 makerhome-standin`, does the same with a reason of your own.

## Layouts

19. Scan `scene:classInSession`. Within about ten seconds the waiting screen shows "Laser Basics, Class in session until 9 pm". The red bar doesn't flash: only the black part is redrawn.
19a. Scan `scene:ownWords`. Within about ten seconds the waiting screen shows the words from the reader's own settings.

## Updates, faults and setting up

These need the bench kit: the reader installed with `release.pub`, the stand-in's flags holding `-releases /var/lib/makerhome-standin/releases -pages :8080`, and in that folder a release signed with the right key, one signed with another key, and one that cannot start. To offer a version: `sudo sed -i 's| -offers [0-9.]*||; /^STANDIN_FLAGS=/s|$| -offers 0.6.0|' /etc/default/makerhome-standin && sudo systemctl restart makerhome-standin`, and the same with no version after `-offers` removed to offer none. Each offer is picked up within `updateCheck` seconds. Run 20 and 21 before 22, since once a newer version is in place the older releases are refused as older. `sudo sh install.sh` from the kit's folder puts the first version back and forgets every update.

20. Offer a release signed with another key. Within a minute the journal says "an update was not installed ... its signature does not match the release key", the reader keeps its version, and `/bench/readers` shows the fault `updateFailed`.
21. Offer a release that cannot start. The reader fetches it and, with nothing open, says "Updating, Back in a minute" and stops. The journal shows "a new program is in place and on trial", three failed starts, then "the new program did not reach the server in its time, so the previous one is back". The reader starts on its old version by itself, and `/bench/readers` shows `updateWentBack`.
22. Offer a good release, and scan a code just before the reader checks. It waits until the relay has clicked off, then stops, and starts on the new version. The journal shows "a new program is in place and on trial", then within a minute "the new program came up healthy and is kept". The bench page shows the new version and no fault.
23. Set the scanner's `path` in the settings to one that isn't there, and restart the reader. The screen says "Out of order, The scanner or a button is not answering", and `/bench/readers` shows `inputDown` for that input. Put the path back and restart: the fault is gone from the page.
24. With the reader set up, type `mhk_BenchKey0000_0000000000aaaaaaaaaaBBBBBBBBBB00` at the reader, a key of the server's form the stand-in never made, with `typedLines` or as a QR code. The screen says "Already set up, To set it up again, replace its key on the server first", and the reader goes on as it was. The journal says a key was scanned at a reader whose key works, and never shows the key.
24a. Press "Revoke" on the bench page. Within ten seconds the screen says "Not set up" and "Key refused: scan the new key the Hardware page shows". Scan `member`: the relay stays off.
24b. Scan text that begins as a key and is not one: `mhk_ABCD`. The screen says "Key not read, Scan the key again", then goes back to not set up. Nothing reaches the stand-in for it.
24c. Press "Set up" on `http://<the Pi's address>:8080/bench`. A page with the key and its QR code opens. Hold the phone up to the reader's scanner. Within a few seconds the reader shows its waiting screen, and `/var/lib/makerhome-reader/key` is there, mode 0400. `sudo journalctl -u makerhome-reader -u makerhome-standin | grep -c mhk_` finds nothing. Scan the same key again from the phone: "Already set up". Press "Set up" once more: within ten seconds the reader says its key was refused. Scan the key the page showed before: "Key not good, Ask for the key to be shown again on the Hardware page". Scan the new one: the waiting screen comes back.
24e. Put the bench back: `sudo rm /var/lib/makerhome-reader/key`, and restart both services. The stand-in forgets every key it refused, and the key in `/etc/makerhome-reader/key` works again.

The next four need `-address https://localhost:8443` in the stand-in's flags, and `typedLines` among the reader's inputs, or a way to scan a key you type.

24f. A key for another server. Press "Revoke": "Not set up". Press "Set up". The page shows the key with ` https://localhost:8443` after it, in the text and in the QR code. Type the page's key with ` https://members.example.org` after it at the reader. The screen says "Wrong server, It belongs to another server: reset it at the reader to move it", and nothing changes. The journal says a key for another server was scanned, and never shows the key. Restart the stand-in so it forgets the keys it refused, and the reader comes back on its own key.
24g. The server out of reach. `sudo systemctl stop makerhome-standin`, and wait for "Out of order, Cannot reach the server". Type `mhk_BenchKey0000_0000000000aaaaaaaaaaBBBBBBBBBB00` at the reader. The screen says "Cannot reach its server, To set it up again, reset it at the reader", then goes back to out of order. `/etc/makerhome-reader/key` is still there. Start the stand-in again: the waiting screen comes back with the same key.
24h. A reader that learns its server. Keep a copy: `sudo cp /etc/makerhome-reader/settings.json /etc/makerhome-reader/key /root/`. Take the `"server"` line out of the settings, and `sudo rm /etc/makerhome-reader/key`. Run `sudo makerhome-reader-reset`. It prints a line for each thing it cleared, "it now takes the server named by the first key it is shown", and no key. The screen says "Not set up", and `/bench/readers` hears nothing from it. Press "Set up", and type the page's key alone: "Key has no server, Scan the key from the Hardware page". Scan the QR code. The waiting screen comes back, and `sudo cat /var/lib/makerhome-reader/server` says `https://localhost:8443`. `sudo systemctl restart makerhome-reader`: the waiting screen comes back with no scan. Scan `member`: the relay clicks.
24i. Moving it, as when a reader goes to a network where the server has another address. Press "Set up": within ten seconds "Not set up". Type the page's key with ` https://127.0.0.1:8443` after it in place of localhost: "Wrong server", since it belongs to localhost. Run `sudo makerhome-reader-reset`, then type the same again. The waiting screen comes back, and `/var/lib/makerhome-reader/server` says `https://127.0.0.1:8443`. Put the bench back: `sudo install -o root -g makerhome-reader -m 0640 /root/settings.json /etc/makerhome-reader/`, `sudo install -o makerhome-reader -g makerhome-reader -m 0400 /root/key /etc/makerhome-reader/`, `sudo systemctl restart makerhome-standin` so it forgets the keys it refused, then `sudo makerhome-reader-reset`. The waiting screen comes back on the key in `/etc/makerhome-reader/key`.

## Demonstrations

These use the Demonstrations buttons on `http://<the Pi's address>:8080/bench`. Keep an eye on the relay: it must not click once in this section.

25. Scan `scene:laserFree`, then `member`, so a real session is open and the relay is on. Press "Laser cutter" under Demonstrations. Within about ten seconds the relay clicks off, the screen shows the laser "Free" just as it does for real, and the journal says "a demonstration begins".
26. Scan `member`. The light and buzzer go as for a real session, and the screen shows "Sam R., Laser cutter ready" and the time it ends. The relay stays off. Scan `member2`: "In use". Press Done: "Free" again. The journal has no `state=allowed` line for any of it.
27. Scan `scene:frontDoor`. The screen says "Chosen at the server, Change it there", and the laser stays.
28. Press "End the demonstration". Within about ten seconds the journal says "a demonstration has ended". Scan `member`: the relay clicks on, for real.
29. Press "Front door" under Demonstrations, then `sudo systemctl stop makerhome-standin`. For about half a minute the screen stays as it is, then it says "Out of order, Cannot reach the server". Start the stand-in again: it no longer names a demonstration, so the reader comes back checking for real.
30. Add `-demonstration printer` to the stand-in's flags and restart both services. The reader comes up in the printer demonstration, and the journal says so. Take the flag out and restart the stand-in.
