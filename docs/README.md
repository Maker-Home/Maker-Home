# The documents

This folder holds the project's documents: the plan in brief, the specification, the workflows, the move off Wild Apricot, the coding standards, the threat review, and the lists: the sources, the ideas held for later, the open questions, and the two lists of the move. Every requirement, decision, proposal, principle, workflow and question has an id, and ids are unique across the documents, so a citation anywhere, in a document or a comment, is the bare id (`ACC-8`) and never a path. The map below says which file holds each id. A requirement is found in its file by searching for its id in bold, `**ACC-8**`.

| Document | Who reads it, and what for |
|---|---|
| `overview.md` | The plan in brief, for people, with the table of every feature. Read first, and whenever explaining the project |
| `design.md` | The specification: how the hackerspace runs today, principles, vocabulary, numbered requirements, decisions. Read before changing or relying on any requirement |
| `requirements/api.md` | The requirements of the API: the contract, versions, refusals, retries, lists, what an operation declares, the credentials and what each reaches, what is prepared for signing other services in, and building on the API, one row an id. Read to check a rule by its id |
| `reference/principles.md` | The fourteen principles, each with its rule and its reason, and the choices that run across features placed under the principle each serves. Read before any design argument |
| `reference/glossary.md` | Every term of the project, one to two lines each, alphabetical, with the widely used word beside the project's where they differ. Read before using a term |
| `reference/architecture.md` | How the system is put together: the components, the API from both ends, a request's path through the API layer, the reference frontend, background work, and building on the API. Read to learn how the parts fit |
| `reference/hackerspaceToday.md` | How the hackerspace runs today, as a table of facts, each with its source. Read before a requirement leans on what happens today |
| `workflows.md` | Every workflow step by step, each naming the requirements it needs. Read to check that a requirement is complete, or to add one |
| `migrationPlan.md` | The move off Wild Apricot: stages, steps, owners, risks, gaps. Read before planning or reviewing any step of the move |
| `codingStandards.md` | The one coding standards document: how code is written, named, logged, tested, run and reviewed. Read before writing any code, test or code sample |
| `threatReview.md` | The written threat review: for each part of the system, what is protected, from whom, how, how each protection is checked, and what is left. Read before a change to how something is protected, and before a phase puts new data at stake |
| `sources.md` | Where each fact about the hackerspace and about outside systems came from, and what is still to confirm. Read when checking a fact |
| `futureIdeas.md` | Ideas held for later, none of them planned, each with the ids it keeps and what the architecture keeps open for it. Read before a choice that could close one off |
| `questions.md` | The open questions and the proposals that wait for the project lead, each with its number and a recommended answer. Read before asking him anything |
| `wildApricotFeatures.md` | Everything Wild Apricot does, and what happens to each. The checklist of the move |
| `systemsInUse.md` | The other systems in use, and what happens to each. Read with the migration plan |
| `requirements/access.md` | The requirements of access to tools and areas and of hardware, one row an id. Read to check a rule by its id |
| `requirements/portal.md` | The requirements of the member portal, the public pages, and documents and files, one row an id. Read to check a rule by its id |
| `requirements/payments.md` | The requirements of payments: no card data, the plugins, the ledger, billing, failed payments, proration, moving between payment companies, legacy subscriptions, sales read in, sales tax, reimbursements and the QuickBooks Online plugin, one row an id. Read to check a rule by its id |
| `workflows/README.md`,  | The index of every workflow, and the moved areas' workflows step by step. Read to check that a requirement is complete |
| `reference/accessDecision.md` | How the access decision works: the one decider and its steps, the credentials, the badge, the access check, tool sessions, and a reader an admin can build. Read to learn the mechanism |
| `reference/ledger.md` | How money works: the append-only ledger and why, a payer's billing derived from it, the payment plugin contract, a renewal's path, proration, failed payments and recovery, sales tax and reimbursements. Read to learn the mechanism |
| `reference/hardware.md` | How hardware works: one thing with types, set-up and the key, the heartbeat and the hook, releases, unlocking by hand, the wall display and the camera barcode reader. Read to learn the mechanism |
| `requirements/store.md` | The requirements of the Store, its items, units and recurring items, one row an id. Read to check a rule by its id |
| `requirements/admin.md` | The requirements of the admin screens, the task lists, the reports and permissions, one row an id. Read to check a rule by its id |
| `reference/permissions.md` | How permissions work: the endpoint declares and the catalogue follows, roles, certifications, keys and relationships, one request's check, and how a screen draws what a person may not do. Read to learn the mechanism |
| `requirements/certifications.md` | The requirements of certifications: what one is, what tools and areas require, how one is granted, expires, is renewed and revoked, who may teach, and a certification's requirements, one row an id. Read to check a rule by its id |
| `workflows/certifications.md` | The Certifications workflows step by step. Read to check that a requirement is complete |
| `requirements/integrations.md` | The requirements of integrations: plugins, hooks, outgoing and incoming webhooks and rules, one row an id. Read to check a rule by its id |
| `reference/pluginsAndHooks.md` | How plugins, hooks and rules work: a plugin is on or off and the using area's setting says which does what, the capabilities, the guard, a hook's path through the outbox, webhooks in and out, rules, and what adding a plugin looks like. Read to learn the mechanism |
| `requirements/messages.md` | The requirements of messages, notifications, mailing lists, broadcasts, announcements and Slack, one row an id. Read to check a rule by its id |
| `reference/messages.md` | How messages work: transports and channels, a notification's path from the event to the person, preferences, mailing lists, broadcasts and announcements, and Slack as one transport among them. Read to learn the mechanism |
| `workflows/messages.md` | The Messages workflows step by step. Read to check that a requirement is complete |
| `requirements/migration.md` | The requirements of leaving Wild Apricot: the import and its checks, billing changing hands, what each system is in charge of while both run, the inventory of the account and the legacy PayPal subscribers, one row an id. Read to check a rule by its id |
| `requirements/members.md` | The requirements of people and memberships: joining, households, status, the names and the profile, the identity check, onboarding, agreements and the liability waiver, the website directory, age, referrals and violations, one row an id. Read to check a rule by its id |
| `requirements/events.md` | The requirements of events, classes and sessions, instructors' time and pay, and online classes, one row an id. Read to check a rule by its id |
| `reference/programsAndSessions.md` | How a program and its sessions work: registration and the nonmember checkout, check-in, no-shows, instructors' pay, closures and publishing to other calendars. Read to learn the mechanism |
| `requirements/operations.md` | The operating requirements: the machine and its keeping, backups and keys, watching, updates, environments, the command line, what is carried over on top of Laravel, the libraries and the containers, one row an id. Read to check a rule by its id |
| `requirements/security.md` | The requirements of security, privacy, sign-in, audit and the logs: who may call and how often, the public side, signing in, hardware and the building, plugins and calls out, data and privacy, staying secure, the audit trail and the logs, and reaching the system from the internet, one row an id. Read to check a rule by its id |
| `reference/identityAndSignIn.md` | How a caller is known and held: who may call and how often, signing in and the second factor, tokens, clients and personal tokens, integration keys and the frontend's key, the public side, the audit trail and the logs, and reaching the system from the internet. Read to learn the mechanism |
| `workflows/README.md`, `workflows/certifications.md`, `workflows/messages.md`, `workflows/access.md`, `workflows/store.md`, `workflows/portal.md`, `workflows/admin.md`, `workflows/migration.md`, `workflows/members.md`, `workflows/payments.md`, `workflows/events.md` | The index of every workflow, and the moved areas' workflows step by step. Read to check that a requirement is complete |

## Where each id lives

| Prefix | What it covers | File and section |
|---|---|---|
| `P` | Principles | `reference/principles.md` |
| `API-` | The API | `requirements/api.md` |
| `SSO-1` to `SSO-11` | Sign-in for the hackerspace's other services (Future) | `futureIdeas.md` |
| `SSO-12` to `SSO-20` | What is prepared for sign-in for the hackerspace's other services | `requirements/api.md` |
| `APP-` | Building on the API | `requirements/api.md` |
| `INT-` | Plugins, hooks and rules | `requirements/integrations.md` |
| `MEM-` | People and memberships | `requirements/members.md` |
| `AGR-` | Agreements and the liability waiver | `requirements/members.md` |
| `SVC-` | The Store's items | `requirements/store.md` |
| `DIR-` | The website directory | `requirements/members.md` |
| `AGE-` | Age | `requirements/members.md` |
| `REF-` | Referrals | `requirements/members.md` |
| `VIO-` | Violations | `requirements/members.md` |
| `PAY-` | Payments | `requirements/payments.md` |
| `QBO-` | The QuickBooks Online plugin | `requirements/payments.md` |
| `CERT-` | Certifications | `requirements/certifications.md` |
| `ACC-` | Access to tools and areas | `requirements/access.md` |
| `HW-` | Hardware | `requirements/access.md` |
| `EVT-` | Events and classes | `design.md` sections 11.1 to 11.7; EVT-42 (Future) is in `futureIdeas.md` |
| `INS-` | Instructors' time and pay | `requirements/events.md` |
| `ONL-` | Online classes (Next) | `requirements/events.md` |
| `POR-` | The member portal and the public pages | `requirements/portal.md` |
| `CNT-` | Documents and files | `requirements/portal.md` |
| `ADM-` | Admin screens | `requirements/admin.md` |
| `QUE-` | Task lists | `requirements/admin.md` |
| `REP-` | Reports | `requirements/admin.md` |
| `PRM-` | Permissions | `requirements/admin.md` |
| `MSG-` | Transports, channels, the message record, texts, mailing lists, broadcasts and announcements | `requirements/messages.md` |
| `NTF-` | Notifications | `requirements/messages.md` |
| `SLK-` | Slack | `requirements/messages.md` |
| `SEC-` | Security and privacy | `requirements/security.md` |
| `AUD-` | Audit | `requirements/security.md` |
| `LOG-` | Logs | `requirements/security.md` |
| `MIG-` | Leaving Wild Apricot | `requirements/migration.md` |
| `OPS-` | Operating requirements | `requirements/operations.md` |
| `D` | Decisions left for their areas' packages; every other is written where it belongs | `design.md` section 19 |
| `R` | Proposals that wait for the project lead | `questions.md` |
| A number | Open questions | `questions.md` |
| `VOT-` | Board elections (Future) | `futureIdeas.md` |
| `BKG-` | Equipment booking (Future) | `futureIdeas.md` |
| `USE-` | Billing by use (Future) | `futureIdeas.md` |
| `CAM-` | Cameras linked to activity (Future) | `futureIdeas.md` |
| `FBK-` | A tip for the instructor (Future) | `futureIdeas.md` |
| `W-` | Workflows | `workflows.md`; the moved workflows in `workflows/access.md`, `workflows/store.md`, `workflows/portal.md`, `workflows/admin.md`, `workflows/certifications.md`, `workflows/messages.md`, `workflows/migration.md`, `workflows/members.md`, `workflows/payments.md`, `workflows/events.md`, and the index, `workflows/README.md` |
