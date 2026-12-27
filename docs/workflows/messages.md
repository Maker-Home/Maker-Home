# Workflows: messages

The workflows of messages, notifications, mailing lists and Slack. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/messages.md`, and the mechanism is `../reference/messages.md`.

### W-56 Sending a broadcast
1. Communications opens Broadcasts, presses New broadcast, writes the message, a long version and a short one, and picks the lists: computed ones (all members in good standing, holders of a certification, the people registered for a session) or subscribed ones (the newsletter) (MSG-3).
2. On the broadcast's page they preview it and send themselves a test.
3. They choose how it goes: by email, to a Slack channel, or by text. A text goes only to the people on the list who agreed to texts, at a number that is confirmed (W-118). A channel reaches whoever is in it, so a sender whose permission is limited to lists sends no broadcast there (MSG-7).
4. They press Send. Before anything is sent, the window says how many each channel reaches, after duplicates and opt-outs are removed, and they send now or schedule it. A scheduled send is moved or canceled until it starts. While it sends and afterwards they see sent, delivered, bounced, complained, failed and unsubscribed (MSG-4).

Send takes the version the window showed: where another admin edits the broadcast while the window is open, the send is refused in place and nothing is sent (MSG-4).

**Goes wrong:** a channel has no working transport (refused); a list is still kept by the import (no broadcast goes to it until an admin takes it over, MIG-25); the sender's permission is limited to other lists (refused, MSG-7).
**Needs:** MSG-3, MSG-4, MSG-5, MSG-7, MSG-9. **Open:** question 35.

### W-57 Joining and leaving a mailing list
1. Anyone enters their email on the card under "Members pay less" on the visitor's home, or on the page Mailing lists, choosing a list where several are open to the public. The answer is the same for any address. They are added only after confirming from an email: its link opens a page, and a press there adds the address. The link is used up by that press and never by an opening (SEC-32).
2. Every broadcast has a one-click unsubscribe that needs no sign-in (MSG-5).

**Needs:** MSG-3, MSG-5, SEC-14, SEC-32.

### W-58 An email bounces
1. The email service reports the failure. The address goes on the suppression list (MSG-6).
2. Notifications for that person fall back to their next channel (NTF-6).
3. If they have none, they appear on the Unreachable list, and the portal asks them to fix their email at next sign-in.

Where the address that bounced is the one they sign in with, changing it is W-110.

An address whose owner marked a message as spam goes on the list too. It still gets the security notices that go everywhere (NTF-9). An address leaves the list when its owner uses a link they asked for on the sign-in pages, and in no other way.

**Needs:** MSG-6, NTF-6, NTF-9, QUE-3.

### W-59 Choosing how to be notified
1. The member opens their notifications, which stand in the groups the server names, and picks channels per group, by its one switch and its boxes (NTF-3). Billing has neither: its card says that its notices reach them by every way they have, and that a text goes only about a payment problem once they agreed to texts (NTF-9, POR-9).
2. Where a group holds notifications that cannot be switched off, the member picks the channel and at least one stays on.
3. Their choice is read at each step of a notice that comes as a series, as a failed payment's does (W-6). A step goes on the channels they chose that the step names. A notice that cannot be switched off is never silent: where a step names none of their channels, it still goes on one they chose. A text is the exception, and goes only in a step that names text. Only where no channel they chose works at all does such a notice fall back to other channels. A notice that can be switched off goes only on the channels they chose that the step names, and never falls back (NTF-3, NTF-4).
4. Agreeing to texts records their consent, with the wording they were shown. A text goes only to a number that is confirmed (W-118). Replying STOP withdraws the consent. When the wording changes, they are not texted until they agree again (MSG-9).
5. An email address they type for their own messages is confirmed before it is trusted. A link goes to it. The page it opens names the address, and a press there confirms it, in any browser. Until then the address is sent only a few messages a day. The address they sign in with needs no such link, and neither does one the import brought (SEC-14).

**Goes wrong:** the text service refuses a text because the number opted out there (it is taken as a reply of STOP: the consent is withdrawn, and the notice goes by its next channel); the member replies with anything but STOP or HELP (the reply is not kept, and nobody reads it).
**Needs:** NTF-3, NTF-4, NTF-6, NTF-7, NTF-9, MSG-9, POR-9, SEC-14, SEC-32.

### W-118 Confirming a phone number by a texted code
**Who:** a member. **Starts when:** they want texts, and nothing has yet confirmed that the phone number on their record is theirs.
1. The member enters their phone number and asks for a code.
2. A text with a six-digit code goes to the number. It goes at any hour, since its owner has just asked for it, and it is the only text that goes to a number before it is confirmed (MSG-9).
3. The member types the code back within ten minutes. The number is confirmed, and it comes off the suppression list if it was on it (MSG-6).
4. They can now agree to texts (W-59). Only then does any other text go to the number.

**Ends with:** a number known to be its owner's, before a single notice is texted to it.
**Goes wrong:** the code is typed wrong five times (it ends, and they ask for another); the code has run out (they ask for another); codes are asked for over and over (asking is limited for the person, for the number and for the address the ask comes from); the number has no country code (it is read with the organization's own, a setting, and while that setting is empty it is no number for texts); the number came with the import together with a consent to texts (whether it counts as confirmed is R388).
**Needs:** MSG-6, MSG-9, MSG-11, NTF-7, SEC-14.

### W-60 Slack accounts matched, and directory syncs
1. The system finds the member's Slack account by itself: from the account id the import brought from Wild Apricot, or else by matching the email address they sign in with, or one the import brought. The match is made when they gain or change a sign-in address, and by a job that runs every ten minutes for people who have no account yet. The member does nothing (SLK-2).
2. They are added to the channel of each directory sync whose part of the directory they are in. At the start that is the members' channel; an admin adds and stops directory syncs on a settings screen (SLK-4).
3. When they leave that part they are removed from those channels automatically, and told. For the members' channel that is once a membership has lapsed past its grace period, never during it. Coming back adds them again.

A class's own channel is named in W-34 and filled in W-95.

**Goes wrong:** no Slack account has that email address (the member shows on the admins' list of people with no account, and an admin can link the two by hand); the account is already linked to another person (refused; where the import brings the account's id and the other person holds it only by a match, the match is ended and the import's link is made); the only address on file is one the member typed for their own messages (it is not matched, and an admin links the account by hand); the workspace's Slack plan does not let the system add or remove people (admins get a one-step prompt for each instead, SLK-3).
**Needs:** SLK-2, SLK-3, SLK-4, MIG-2.

### W-61 Addressing a notification to a Slack channel
1. A system admin opens a notification in the catalogue, adds a Slack channel to who it is sent to, and sends a test. A post to a channel carries the notification's short version, as a direct message and a text do, and email carries the long one (NTF-1). The same screen edits both versions.
2. From then on each occurrence posts there. Nothing personal can be addressed to a public channel (SLK-9).

**Goes wrong:** the test cannot be sent (the admin is told so, and it is never shown as sent).

**Needs:** NTF-1, SLK-5, SLK-9.

### W-141 An admin messages a person
**Who:** an admin who may message people, as the Membership and Board member roles may. **Starts when:** they need to tell one person something.
1. They open the person's page and press Message on the Messages card.
2. They type the message, as plain text, choose whether it is sent under their own name or as the organization's general sender, where the form starts on the choice the organization set, and press Send.
3. The person is told on the channels they chose, by email or a Slack direct message, each time an admin sends (NTF-3, NTF-7). The message names the sender chosen, the admin by display name or the organization's general sender, and carries no address of either side.
4. The message stands in the Messages card of the person's page as a row of the one list of messages, one row for each channel, naming who it is from, and opens with its text as it was sent (MSG-8).

**Ends with:** the person told, and the message kept on their record with who wrote it and the sender shown.
**Goes wrong:** the person has no email address or chat account that works (the form says so, and nothing is kept); the admin does not hold the permission (Message is drawn disabled).
**Needs:** ADM-2, MSG-8, NTF-1, NTF-3, NTF-6, NTF-7, PRM-3.

### W-142 An admin reads what was sent
**Who:** an admin who may read every person's messages, as the Board member, Membership, Events and Communications roles may. **Starts when:** they need to see what a person was told, or what went out.
1. They open Messages under Communications. Every message sent to a person is listed, newest first, with whom it went to, who it is from, its subject, its channel, when it was sent and how its delivery stands (MSG-8).
2. They narrow the list by source (system, instructor, student, admin or broadcast), channel, status, days, a person or the recipient's name, or open a built-in view: Not delivered, From admins or Session messages (ADM-1).
3. They open a row. The message opens as it was sent, its subject and its text, with every secret it carried replaced by its name, or as not kept for a message never handed to a transport.
4. A message of a registration's thread with its instructors opens with its whole conversation under it, each message with its writer, what they were to the registration, its text and when (EVT-46).

**Ends with:** the admin has read what was sent, as it was sent.
**Goes wrong:** the admin may not read the thread (the message opens without it, and says so); the admin does not hold the permission (Messages is drawn disabled in the menu).
**Needs:** MSG-8, ADM-2, EVT-46, ADM-1, SEC-10.
