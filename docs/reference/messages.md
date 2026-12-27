# Messages

Transports and channels, a notification's path from the event to the person, what a person chooses, mailing lists, broadcasts and announcements, and Slack as one transport among the rest. The rules are the MSG, NTF and SLK ids in `requirements/messages.md`; this page explains how they fit together and why, and cites them.

## Transports and channels

The core knows four channels: email, text, a chat direct message and a chat channel (NTF-2); the portal and a reader's display show a notice without sending anything. A channel is how a person hears; a transport is the plugin that carries it (MSG-1, INT-4). Each transport declares which channels it carries, so the core asks the catalogue of plugins, not a setting, what can be sent right now: email goes by the transport a setting names, or by the first that carries email while the setting names none; a direct message and a channel post by any transport on that carries chat; texts by the one that carries texts. A channel that no transport on carries is not offered to anyone, and nothing is recorded or logged for it (NTF-6).

| Transport | Channels it carries | Destinations | Replies and reports |
|---|---|---|---|
| Amazon SES | Email | A mailing list | Bounces and complaints, as signed notices to an address of the server's (MSG-6, SEC-26) |
| Slack | Direct message, channel post | A channel the app sees (SLK-1) | Replies to the app's direct messages (EVT-46); events about the app |
| Twilio | Text | None | Delivery states and replies, STOP and HELP among them (MSG-9) |

What the core hands a transport is plain text: a subject and a body that are exactly what the person is to read. A transport whose product reads some characters as markup, as Slack does, escapes them itself (MSG-1), so the core never learns a product's syntax and a second chat service is one more plugin with nothing changed in the core (P3). A transport keeps no answer of its own: whether a message was handed over, and the outside system's id for it, live on the core's record of the message (MSG-8).

## A notification's path

A notification is a message the system sends by itself because something happened, and every one is declared once in the catalogue (NTF-1). The path from the event to the person is the same for all of them.

```
  an act in the system
        |
        v
  a hook is announced (INT-8)
        |
        v
  the catalogue: which notifications this hook triggers (NTF-1)
        |            is it on for the organization?        -- off --> held, nothing recorded
        v
  the receivers: who is told (the person, the payer, a role's holders, a channel) (NTF-5)
        |
        v
  the channel choice, for each receiver (NTF-3, NTF-6, NTF-7, NTF-9, MSG-6):
     what the person chose, in their order; everything for a notice that goes everywhere;
     only channels a transport carries; only addresses that work; a text only where allowed
        |
        v
  the message record, written first, waiting (MSG-8)
        |
        v
  the transport, under a lock, once  -- refused --> the next channel allowed
        |                            -- cannot take it now --> left waiting, tried again
        v
  taken: the record keeps the outside id
        |
        v  later
  a delivery report: delivered, bounced, complained (MSG-6) -> the suppression list, the next channel
```

A notification is sent in the worker that handles the hook, outside any transaction: a transport is called before it returns, and a transaction rolled back after a transport took a message would lose the record and send it twice on the retry.

The message is recorded before it is sent, and handed over under a lock the record holds. The record's public id is the idempotency key the transport is given, so a run that is cut off and started again hands the same message over once (MSG-8).

Falling back is a property of the notice, not of the channel. A notice a person may switch off goes only where they chose and the step names, and if that fails it stops. A notice they may not switch off is never silent while any channel can reach them: it goes on the first chosen channel that works, then on the step's own channels, then on the notification's others, in that order (NTF-3). A text is the one channel never widened into: it goes only where the step names text, since a text wakes people (MSG-9, NTF-7). The security notices of NTF-9 and every notice of the Billing group skip the choice and go on every channel the person has, each address held to the suppression list by itself, because the channel a person chose may be the one an intruder reads, or the address they stopped reading.

### Sequences

A notification can be a series of steps over days, as a failed payment's is (NTF-4, PAY-23). The steps are a setting, each a day offset and the channels it names; a step is due that many days after the sequence starts, or before the day its record is anchored to. A scheduled job claims each due step, reads the notice's reason again, and sends nothing where the reason is gone: a payment put right stops the chase at the next step. A step that names text waits whole for the decent hours, two settings in the organization's time zone (NTF-7).

### Admin notices

A notice to admins goes to a role or a channel, never to a named person (NTF-5, P13). The board's notices of SEC-59 show the edges: the role is found by the key it keeps, so renaming it changes nothing; the person who did the act is left out, so a system admin who changed a plugin's keys does not tell only themselves; where that leaves nobody, the other system admins are told, and where that leaves nobody either, the one person who could be told is, with no alert, since an install with one admin has nobody independent to tell. The wording of such a notice keeps every parameter its default names, so the people it oversees cannot edit it into silence (NTF-1).

## What a person chooses

A person chooses by group, not by notification (NTF-3): Billing, Membership and account, Classes and events, Teaching, Security. The groups are declared by the parts that own the notices, so a new notification lands in a group without a migration. The choice is kept for each notification of the group all the same, which lets a group's box show as half ticked when its notifications differ. Billing is fixed: the catalogue refuses a notice of it that can be switched off or that does not go everywhere, so its card on the Notifications page has nothing to choose (POR-9), and a choice stored for one of its notices is never read.

A text needs more than a choice (MSG-9). The number is confirmed first, by a six-digit code texted to it and typed back, the one text that goes to an unconfirmed number and the one sent at any hour; then the person agrees to texts under the wording in force, and the consent keeps that wording's version, so a changed wording asks again. A reply of STOP withdraws the consent inside the transport's own report, before the next message is handed over.

## Mailing lists and broadcasts

A mailing list is of two types (MSG-3). A computed list is a set of people the roll already knows, worked out when it is used and never stored, so it is never stale and nobody maintains it (P6). A subscribed list is a list of email addresses, not of people: the public joins one from the website, by a link that confirms the address, and leaves it by the one-click unsubscribe in every broadcast. Who is on a subscribed list at a moment is answered by one function over the subscriptions and the unsubscribes, which the recipients, the broadcasts and the reports all ask.

A broadcast (MSG-4) is one message to one or more lists and chat channels, by email, text, a channel post or any mix. Its counts are worked out when asked and again when the send starts, so an admin who schedules a send on Monday reaches Thursday's roll, and the send takes the version of the broadcast the admin saw, so two admins editing at once cannot send words neither of them read (API-26). Each email carries the recipient's link to manage their subscriptions, the one-click unsubscribe headers mail applications use, and the postal address (MSG-5), and the record keeps the words that stand for the link and never the link (MSG-8). Who may send is a permission that can be limited to a list, which is why a broadcast to a chat channel asks the unlimited permission: a channel reaches whoever is in it, which no list bounds (MSG-7).

## Announcements and pins

An announcement (MSG-12) stands rather than being sent: it is current from its start to its end, shown on the homes, and, where ticked, sent once at its start by a broadcast of its own and pinned in chat channels until it ends. A pin is kept by the transport in whatever the product offers, Slack's channel description (SLK-1), and the core owns the rule: each minute a job works out what each pinned destination should hold, the text the destination held before and then every current announcement pinned there, oldest start first, cut to what fits, and writes only where that differs from what it last wrote. It reads the destination before it writes, so a description a person changed meanwhile is left alone until every announcement there has ended, and the text held before is put back at the last end. Slack has no write that is refused when the text has changed, so a person who edits the description in the second between the read and the write loses their edit; that is accepted (`threatReview.md`, section 10).

## Slack as one transport

Slack is where the hackerspace already talks, so the system reaches people there, but to the core it is one message transport beside email and text (MSG-1): a notification addressed to a person arrives as a direct message, one addressed to a destination as a post in a channel, and no line of the core names Slack.

- **Finding people.** The plugin looks an account up by its email address, an ability a transport may declare (SLK-2, INT-4). The core asks when a sign-in address is set or changed and in a job every ten minutes for people who have no chat account yet, a bounded number each run, since Slack allows a few such lookups a minute.
- **Channels.** The app posts to any public channel without joining it, with the bot scope `chat:write.public`, and to a private channel only after someone invites it in Slack; it lists the channels it sees with `channels:read` and `groups:read`, and stops at Slack's first ten pages, 2,000 channels (SLK-1). A directory sync (SLK-4) keeps a channel's members in step with a set of people the roll knows, adding and removing through the plugin; the members' channel is the first, and a person leaves it when their membership has lapsed past grace, never during a failed payment being put right.
- **Markup.** Slack reads `*` as bold even when told not to, so the plugin posts one block of rich text holding the words as written, and makes a whole address a link that shows itself (MSG-1, SLK-8).
- **Pins.** The channel's description, read with `conversations.info` and set with `conversations.setPurpose`, 250 characters (SLK-1). Slack posts a line in the channel each time a description changes, accepted since the core writes only when the text changes.
- **Replies.** A reply typed in the thread under the app's message carries that message's id, so the core places it in the conversation it answers (EVT-46), and every event is proven by Slack's signature before it is believed (SEC-26).

What the hackerspace's Slack plan allows through its API, inviting a person and managing a channel's members above all, is question 33; where the plan refuses, admins are prompted to do by hand what the system would have done (SLK-3, SLK-4).
