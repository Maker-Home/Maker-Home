# Plugins, hooks and rules

How outside code takes part in the member system, and why it is kept at arm's length: plugins, which do a job for the core behind an interface; hooks, by which the core says what happened; webhooks in and out; and rules, by which a plugin gets a say in a decision. The rules are the INT ids in `requirements/integrations.md`; this page explains how they fit together and cites them.

## Three mechanisms, three jobs

| Mechanism | What it is for | Can it stop the operation? |
|---|---|---|
| Plugin | The core needs something done by an outside system: take a payment, send a message, publish a session | It is the operation, or part of it |
| Hook | Something happened and others may care | No. It is announced after the fact (INT-7) |
| Rule | A decision should take one more opinion into account | Yes, with a typed verdict and a reason (INT-10) |

The core names no product (P3). It asks the registry for the plugins of a capability and is handed each inside a wrapper, the guard (INT-11). A plugin reaches the system only through its context, its settings, its secrets and a store of its own, and through the short fixed list of services its manifest may name (SEC-25).

## A plugin is on or off

A plugin's whole state is on or off (INT-15). On, it is handed its work and serves the records that name it; off, it is handed nothing and its address for incoming calls answers as if it did not exist. A plugin reporting a problem with its settings is still on, and one that does not fit the server's interfaces (INT-12) is on or off like any other, only handed to nothing. Nothing is staged inside a plugin: what it still has to do is worked out from the records (P6), so switching one off loses no work.

Which plugin does what is never the registry's to say. Where exactly one must be chosen, the area that uses it has a setting: which transport carries email, where new files are kept, where backups go, which payment plugins a checkout offers (INT-13, PAY-4). Where a record already names its plugin, the record decides: a saved payment method is charged through the company that holds it, a refund goes through the company that took the payment, a stored file is read from the storage that keeps it. So a plugin no setting names any more still serves its records, and Disable is refused while anything depends on the plugin, the refusal naming each thing (INT-15). One way out is always kept: a plugin that does not fit is asked none of the checks, since they would strand it in its broken state; what a setting still names is listed by the update's check.

## Capabilities

A capability is one job the core needs done, and one PHP interface is its whole contract: the methods, the typed request and result objects, the documented refusals (INT-1). The core is written against the interface, the fake proves the core, and the conformance suite proves a plugin (INT-5). In code each capability's contract is the interface named for its job and ending in Interface, `PaymentInterface`, what every plugin's main class implements is `PluginInterface`, and the names of the code around an interface follow it (the coding standards).

| Capability | What it does | Plugins |
|---|---|---|
| Payment | Hosted card entry, charges, refunds, saved payment methods, and what the company reports of payments and payouts (PAY-2, PAY-14) | Square, PayPal, and AffiniPay for refunds of past payments alone |
| Message transport | Carries a message by email, text or chat, to a person or to a destination such as a mailing list or a channel, reports bounces and complaints back, and may receive replies (MSG-1, MSG-6) | Amazon SES for email, Slack, Twilio for texts |
| Session publisher | Creates, updates and cancels a session's listing somewhere else (EVT-38) | Google Calendar, a Slack channel |
| Import source | Reads people, memberships, payments, programs, sessions and lists from another system, and may write that system's member roll in production (MIG-2, MIG-42) | Wild Apricot |
| Storage | Keeps files: signed agreements, photos, exports (CNT-3) | The local disk |
| Challenge | Puts a proof that someone is a person in front of a public form (SEC-15) | Cloudflare Turnstile |
| Backup destination | Receives an encrypted backup and keeps it off the server (OPS-34) | A folder on another disk |
| Accounting exporter | Posts each record of money to an accounting package (PAY-15) | QuickBooks Online (QBO) |
| Learning (Next) | Hears from an online learning site that a person passed, so a certification can be granted (CERT-14) | Moodle |
| Access controller (Later) | Pushes who may enter into an outside door system that decides by itself (ACC-15) | None planned |
| Agreement signer (Later) | Collects a signature in an outside service | Built-in signing first |

Each interface names its optional abilities, and a plugin declares in its manifest which it has (INT-4); the core asks the declaration and never the plugin's name. The search engine is no capability: it is a service of the system's own, as the database is (ADM-13). The specification of every interface, read from the code's own doc comments, is published by one operation and shown on the page Plugin interfaces (INT-19).

## A plugin's page

A plugin has one page on the admin screens, and the read of the plugin answers all of it as an ordered list of sections, each of a type the contract names (INT-6).

- The core gives the first sections: the problems the plugin reports, its settings, and its facts, the lines the plugin and the part that owns its capability say of it. The capability's own section, a transport's destinations or an import source's runs, comes last.
- Any plugin may declare three abilities of its own, whatever its capability (INT-4): `reportsStatus`, which reports its facts and its problems; `connectsWithOAuth`, which gives its page Connect and Disconnect (INT-17); and `describesPage`, which describes the rest of its page.
- A plugin that describes its page gives sections of five types, after the core's facts: text in the Markdown subset of documents (CNT-7), a table of typed columns, a form of fields declared as settings are, a row of actions, and facts of its own. Each is built from the core's value objects and names the permission of the catalogue that shows it.
- An action names the permission it asks, whether it is offered now and why not, and whether it asks an "are you sure". It may open a form or a table, which the frontend draws in its dialog or as a page. Every action reaches the plugin through one operation of the core, which asks that permission and a standing reauthentication and checks each value by its declared type first.
- A table gives what one call to the plugin holds, and the core pages it by the API's cursors (API-5). A cell may name a record of the system's, which the core reads by its id.
- The plugin says what and never how: nothing it gives is markup, a color or a width. The frontend draws each type with its own components and owns the look, and passes over a type it does not know.

## The guard

Every call to a plugin goes through the guard (INT-11). A call that throws, runs past its time or answers something its contract does not allow becomes a recorded fault and a refusal, so a plugin cannot fail the core in any other way; inside a transaction each call runs under a savepoint of its own and is rolled back to it when it faults, so nothing a faulting plugin wrote is kept and the caller's transaction stays usable. A fault names the plugin, the action, the type and, as its detail, the throw behind it with addresses stripped and secrets masked, and never anything the call carried, and is one line at error, which alerts (LOG-5).

One exception is deliberate. A call whose answer says the outside system did something that cannot be undone or safely repeated, a message a transport took, a listing a publisher posted, a charge a payment company made, keeps its late answer: the fault is recorded, and the answer is passed on, since asking again would do the thing twice. Where such a call came back with nothing usable, the payment wrapper answers that the outcome is not known, never a refusal, since a refusal says nothing was done (PAY-16). A plugin's own words are checked before the log or a fault sees them, and a text that could hold a card's number is replaced by fixed words (PAY-1, LOG-3).

## Hooks, and the outgoing call

A hook is how a part says that something happened, and it is announced only after the fact (INT-7, P8). The path of one:

```
  the operation's transaction
  +-----------------------------------------------------------+
  |  the change is written                                     |
  |  the hook's row is written in the outbox                   |
  |  one job, "fan out this hook", is queued                   |
  +-----------------------------------------------------------+
            commit: the change, the row and the job exist together,
                    or none of them does
                                |
                                v
  a worker runs the fan-out, with the outbox row locked
     |-- a job for each listener a part registered for the hook
     |-- a delivery row and a job for each subscription that chose it
     '-- the row is marked fanned out, so a second run adds nothing
                |                               |
                v                               v
  each listener runs as its own job,     each delivery is signed with its
  with its own tries; it reads the       subscription's secret over the time
  whole payload, facts included          and the body, and carries the ids and
  (a notification, a chat invite,        the names of the fields that changed,
  a session's listing)                   never a value (INT-8); retried with
                                         growing delays; logged; replayable
```

Because the row is written in the change's own transaction, a hook exists if and only if the change did, and because delivery is a job of its own, a slow or failed listener never slows or fails the operation. The price is that delivery is at least once, so every listener leaves things as one run would. A hook that marks a moment the clock brings, a membership lapsing, a role reaching its end date, is announced by a scheduled job, which only announces: the state itself is derived, and is right whether or not the job has run (P6).

An outgoing webhook is a subscription an admin makes to chosen hooks at an outside address (INT-8). What leaves is the hook's ids and the names of the fields that changed, and nothing else, whatever the hook: a receiver that wants the facts reads them through the API with a key of its own, under that key's permissions (PRM-12), so what an outside system learns of a person is bounded by the key it was given and not by what it subscribed to. The delivery is signed with a secret of that subscription, shown once, so the receiver can prove where a call came from and refuse an old one; a changed address gets a new secret, so whoever received at the old address cannot sign for the new. Every call out checks where the address points, at every call, and refuses a private address or a redirect (SEC-65). Hardware is told of a change by the same machinery (HW-7): a piece has a subscription of its own, made with its key, delivered only the hooks that name that piece, and tried twice at most, since its own heartbeat brings what it missed.

## Incoming webhooks

An outside system calls back the way the plugin's manifest declares (INT-9): a payment company reporting a refund, the mail service reporting a bounce, the text service reporting a reply. The address is public and belongs to one plugin, so the door does three things and no more: the plugin proves the call (SEC-26), the server stores what the plugin says is kept of it, and the caller is answered at once. The work happens afterwards, from the webhook queue, one record's calls in the order they arrived (OPS-13).

The job the door pushes names the record the call is about, never the call. It takes that record's lock and works the record's waiting calls from the stored rows, never from the queue, and it stops at one that fails, which holds the later ones for that record; the number of workers is the rate at which calls drain. A log page lists every call and can replay one, and a replay pushes the same job. A source that can only be proven by asking it back is proven by the job as its first step (PAY-54), at an address fixed in the plugin's settings and never read from the call (SEC-26); a call whose sender could not be asked is asked about again and never loses what is kept of it (INT-9).

Three choices here are what keep money and cards safe. First, a plugin names what of a call is kept, and the door stores that and nothing else, encrypted and held field by field to the check for a card's number, so nothing of a card but a saved method's display hints is written to disk from a call a payment company sends (PAY-1). Second, a call is refused only when its sender says it is not genuine, or when an admin gives it up: a sender that cannot be reached leaves the call waiting in its record's order, since dropping it could drop a payment. Third, a notification is a prompt and never the record (INT-16): where the company allows it, the server reads the charge's state from the company and acts on what it reads, and a report that matches no charge yet is kept and matched later rather than refused, since a refused call would hold every later call about its record. The sender's own id for a call is what stops a repeat from being worked twice, which matters most where a call is proven by asking the sender back and has no age rule.

## Rules

A rule lets a plugin take part in a decision without owning it (INT-10). Three exist: the access rule, which the access decision asks last, once the person is known and not suspended (ACC-2, step 8); the price rule, which adjusts a price and says why (PAY-17); and the tax rule, which works out the tax on a line (PAY-66). A rule is handed public ids alone and answers allow, deny with a reason code and short words for the person, or no opinion, and it can only take away: an allow changes nothing, so no rule lets in anyone an earlier step refused.

A rule reads and never writes. An access rule is made and asked inside a transaction or a savepoint that is always rolled back, so whatever it or its making wrote is gone, and its statements and lock waits are cut at what is left of the time the rules of one check share; its working memory, where it wants one, is a store of its own outside any transaction. A rule that throws, is too slow, answers no verdict or leaves its transaction has failed, and so has one that cannot be made or does not fit, and a failed rule counts as a denial, logged by its plugin's name and never by what it threw, and is never dropped from the list. For a price or a tax rule a denial means the charge is not made and the person tries again shortly, so a wrong amount is never charged because a rule could not answer.

## What adding a plugin looks like

A volunteer wants to add a payment plugin for another company.

1. They read the payment interface on the Plugin interfaces page (INT-19).
2. They copy the fake payment plugin into a new folder under the server's plugins folder (INT-5).
3. They fill in the manifest: the name, the capability and its version, the settings, each with the default the core applies where nothing is saved where it has one, the webhook it receives, the least authority its key needs at the company (INT-2, INT-6).
4. They implement the interface against the company's sandbox, declaring only the abilities the company's API can honour, and may describe the plugin's page, its sections and its actions, as data (INT-4, INT-6).
5. They run the conformance suite until it passes (INT-5).
6. A system admin enables the plugin, enters its keys with a reauthentication, and names it in the payment settings (INT-15, PAY-4).

No core file was edited, and step 5 is the acceptance test.
