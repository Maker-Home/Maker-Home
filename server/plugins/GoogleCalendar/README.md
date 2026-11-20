# The Google Calendar plugin: install notes

The Google Calendar plugin posts events to one Google Calendar (`docs/design.md` EVT-13, EVT-38). It writes as a Google Cloud service account that the calendar is shared with, to that calendar and to no other. Its settings are drawn on the plugin's page from its `manifest.json`. These notes say where each value comes from.

## What the organization's admin does once at Google

1. Make or choose a Google Cloud project, and turn on the Google Calendar API in it.
2. Make a service account in that project, and give it no role.
3. Make a JSON key for the service account (IAM and Admin, Service Accounts, the account, Keys, Add key, Create new key, JSON). Paste the whole file into `serviceAccountKey`.
4. In Google Calendar, make the calendar the public reads. Make it public, with all event details shown.
5. Share that calendar with the service account's address, with permission to make changes to events. Copy the calendar's ID from its Settings and sharing into `calendarId`.
6. Run the plugin's test. It names the calendar it reached.

A Google Workspace account may forbid sharing a calendar outside the organization. Its admin then allows it for this calendar.

The key is stored encrypted and never shown again once it is entered. If it is lost, make a new key at Google and delete the old one.

## What is posted

Each date of a listing is one calendar event. It carries the title, the place's words, the start and the end, and the listing's text, then a last line that says how a person comes ("Register and pay", "Free, no registration needed" or "Details") with the link to the event's page here. No attendee, reminder, attachment or picture is sent, and Google sends nobody an update.

A change makes each event say what the event says now. It puts back an event deleted by hand in the calendar, and deletes the events of dates no longer listed. A cancel deletes every event of the listing. It is asked both when the event is canceled and when the calendar is switched off for an event that still stands, so nothing is left marked canceled.

## What is still to confirm

The points that only Google can show are listed in the header of `Tests/GoogleCalendarSandboxTest.php`. Those cases run with `mh test sandbox`, as that file says.
