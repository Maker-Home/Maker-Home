# The documents

This folder holds the project's documents: the explanation for people, the requirements by area, the reference pages that explain each mechanism, the workflows, the move off Wild Apricot, the coding standards, the threat review, and the lists: the sources, the ideas held for later, the open questions, and the two lists of the move. Every requirement, proposal, principle, workflow and question has an id, and ids are unique across the documents, so a citation anywhere, in a document or a comment, is the bare id (`ACC-8`) and never a path. The map below says which file holds each id. A requirement is found in its file by searching for its id in bold, `**ACC-8**`.

| Document | Who reads it, and what for |
|---|---|
| `overview.md` | The explanation, for the board and a new contributor: what the hackerspace is, what the system does and why, the scope, the key design choices, the table of every feature with whether it is built, the order of work and the move. Read first, and whenever explaining the project |
| `requirements/` | What the system must do, one file an area and one row an id: `members.md`, `store.md`, `payments.md`, `certifications.md`, `access.md`, `events.md`, `messages.md`, `portal.md`, `admin.md`, `api.md`, `security.md`, `integrations.md`, `operations.md`, `migration.md`. Read to check a rule by its id |
| `reference/` | How each mechanism works and why: `principles.md`, `glossary.md`, `architecture.md`, `hackerspaceToday.md`, `accessDecision.md`, `hardware.md`, `ledger.md`, `pluginsAndHooks.md`, `permissions.md`, `identityAndSignIn.md`, `api.md`, `records.md`, `frontend.md`, `programsAndSessions.md`, `messages.md`. Read to learn a mechanism, before any design argument, and before using a term |
| `workflows/` | Who does what, step by step, each step citing the ids it needs: `README.md` is the index of every workflow, and `members.md`, `payments.md`, `store.md`, `access.md`, `certifications.md`, `events.md`, `messages.md`, `portal.md`, `admin.md` and `migration.md` hold them by area. Read to check that a requirement is complete, or to add one |
| `migrationPlan.md` | The move off Wild Apricot: stages, steps, owners, risks, gaps. Read before planning or reviewing any step of the move |
| `codingStandards.md` | The one coding standards document: how code is written, named, logged, tested, run and reviewed. Read before writing any code, test or code sample |
| `threatReview.md` | The written threat review: for each part of the system, what is protected, from whom, how, how each protection is checked, and what is left. Read before a change to how something is protected, and before a phase puts new data at stake |
| `sources.md` | Where each fact about the hackerspace and about outside systems came from, and what is still to confirm. Read when checking a fact |
| `futureIdeas.md` | Ideas held for later, none of them planned, each with the ids it keeps and what the architecture keeps open for it. Read before a choice that could close one off |
| `questions.md` | The open questions and the proposals that wait for the project lead, each with its number and a recommended answer. Read before asking him anything |
| `wildApricotFeatures.md` | Everything Wild Apricot does, and what happens to each. The checklist of the move |
| `systemsInUse.md` | The other systems in use, and what happens to each. Read with the migration plan |

## Where each id lives

| Prefix | What it covers | File |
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
| `EVT-` | Events and classes | `requirements/events.md`; EVT-42 (Future) is in `futureIdeas.md` |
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
| `R` | Proposals that wait for the project lead | `questions.md` |
| A number | Open questions | `questions.md` |
| `VOT-` | Board elections (Future) | `futureIdeas.md` |
| `BKG-` | Equipment booking (Future) | `futureIdeas.md` |
| `USE-` | Billing by use (Future) | `futureIdeas.md` |
| `CAM-` | Cameras linked to activity (Future) | `futureIdeas.md` |
| `FBK-` | A tip for the instructor (Future) | `futureIdeas.md` |
| `W-` | Workflows | `workflows/README.md`, the index, which links each to its file under `workflows/` |
