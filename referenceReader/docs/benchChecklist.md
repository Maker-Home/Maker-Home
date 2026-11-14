# Bench checklist

Work through this with the reader in front of you and the stand-in server running on the Pi (`sudo sh install.sh --standin`). Each line is something to do and what you should see. The screen is slow: a full draw takes about half a minute, and a quick one about two seconds, so give it time before you call something wrong.

Follow along in a second window with `journalctl -u makerhome-reader -u makerhome-standin -f`. If a line doesn't hold, note what you saw and what the journal said.

## Start-up

1. Pull the Pi's power, wait ten seconds, plug it back in. The relay stays off the whole time. The screen keeps its old picture until the reader is up, then draws the waiting screen in full, with a tick in the box at the top right.
2. `sudo systemctl stop makerhome-standin`, then `sudo systemctl restart makerhome-reader`. Within a minute the screen says "Out of order, Cannot reach the server", with a cross in the box. Start the stand-in again. Within ten seconds the waiting screen comes back.
3. Move the key away: `sudo mv /etc/makerhome-reader/key /root/key`. Restart the reader. The screen says "Not set up" and the address to load a key at. Move the key back. Within ten seconds the waiting screen comes back, with no restart.
4. Unplug the scanner. Within a few seconds the screen says "Out of order, The scanner or a button is not answering". Plug it back in. Within ten seconds the waiting screen comes back.
5. `sudo systemctl stop makerhome-reader`. The relay is off and the screen says "Out of order, The reader has stopped" before the command returns. `sudo systemctl start makerhome-reader` brings it back.

## A door

Set `-plays door` in `/etc/default/makerhome-standin`, `"device": ""` in the settings, and restart both services.

6. Look at the waiting screen. It shows the stand-in's words: "Stand-in server" in the red bar, "Bench" as the place, a QR code and a note saying it's from the stand-in.
7. Scan any badge or code. The buzzer beeps once, the light comes on, the relay clicks on, and with `showAnswers` set the screen says "Access granted". After five seconds the relay clicks off, the light goes out and the waiting screen comes back.
8. Scan the same code twice quickly. Only the first counts.
9. Scan a code reading `refuse`. The buzzer gives a long beep, the relay stays off, and the screen says "Not certified" with "Take Laser Basics" in a box under it.
10. Scan `refuse-ageLimit`, then `bare-guardianRequired`. The first shows the stand-in's words, the second the reader's own ("Guardian needed, Come with your guardian"). Neither shows the code you scanned or a word like `guardianRequired`.

## A device

Set `-plays device` in `/etc/default/makerhome-standin`, set `"device"` in the settings to any id such as `"benchLaser"`, and restart both services. Fit a `doneButton` input if you have a button wired.

11. The waiting screen shows "Bench laser", "Free" in a box, and "Needs Laser Basics".
12. Scan a code. The relay clicks on and stays on. The screen shows "Stand-in member, Bench laser ready" and "Until" with the time it will end.
13. Scan a different code. The screen says "In use" for a few seconds, the relay stays on, and the session screen comes back.
14. Press Done (or scan the first code again). The relay clicks off and the screen goes back to the device with "Free".
15. Set `-seconds 60` and restart the stand-in. Scan, wait a minute without pressing Done. The relay clicks off by itself and the device shows "Free".
16. Add `-ending onOnly`, restart the stand-in, scan, and scan the same code again after a few seconds. The "Until" time moves later and the relay stays on.
17. `sudo systemctl kill -s USR1 makerhome-standin`. Within a minute, with nobody scanning, the screen says "Out of service" with the reason and that it clears by itself. Scanning is refused. Do it again and the device comes back.

## Layouts

18. Add `-class` to the stand-in's flags and restart it. Within a minute the waiting screen shows "Laser Basics, Class in session until 9 pm". The red bar doesn't flash: only the black part is redrawn.
19. Replace it with `-noScreen` and restart. Within a minute the waiting screen shows the words from the reader's own settings again.
