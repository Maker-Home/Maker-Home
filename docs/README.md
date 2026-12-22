# The documents

This folder holds the project's documents: the plan in brief, the specification, the workflows, the move off Wild Apricot, the coding standards and the threat review. Every requirement, decision, proposal, principle, workflow and question has an id, and ids are unique across the documents, so a citation anywhere, in a document or a comment, is the bare id (`ACC-8`) and never a path. The map below says which file holds each id. A requirement is found in its file by searching for its id in bold, `**ACC-8**`.

| Document | Who reads it, and what for |
|---|---|
| `overview.md` | The plan in brief, for people. Its appendices are the reference lists: every feature, the Wild Apricot checklist, the other systems in use, ideas held for later. Read first, and whenever explaining the project |
| `design.md` | The specification: how the hackerspace runs today, principles, vocabulary, numbered requirements, decisions, open questions, sources. Read before changing or relying on any requirement |
| `workflows.md` | Every workflow step by step, each naming the requirements it needs. Read to check that a requirement is complete, or to add one |
| `migrationPlan.md` | The move off Wild Apricot: stages, steps, owners, risks, gaps. Read before planning or reviewing any step of the move |
| `codingStandards.md` | The one coding standards document: how code is written, named, logged, tested, run and reviewed. Read before writing any code, test or code sample |
| `threatReview.md` | The written threat review: for each part of the system, what is protected, from whom, how, how each protection is checked, and what is left. Read before a change to how something is protected, and before a phase puts new data at stake |

## Where each id lives

| Prefix | What it covers | File and section |
|---|---|---|
| `P` | Principles | `design.md` section 3 |
| `API-` | The API | `design.md` sections 5.2 and 5.3 |
| `SSO-` | Sign-in for the hackerspace's other services | `design.md` section 5.6 |
| `APP-` | Building on the API | `design.md` section 5.7 |
| `INT-` | Plugins, hooks and rules | `design.md` section 6 |
| `MEM-` | People and memberships | `design.md` section 7 |
| `AGR-` | Agreements and the liability waiver | `design.md` section 7.1 |
| `SVC-` | Store items | `design.md` section 7.2 |
| `DIR-` | The website directory | `design.md` section 7.3 |
| `AGE-` | Age | `design.md` section 7.4 |
| `REF-` | Referrals | `design.md` section 7.5 |
| `VIO-` | Violations | `design.md` section 7.6 |
| `PAY-` | Payments | `design.md` sections 8.1 to 8.11 |
| `QBO-` | The QuickBooks Online plugin | `design.md` section 8.12 |
| `CERT-` | Certifications | `design.md` section 9 |
| `ACC-` | Access to tools and areas | `design.md` sections 10.1 to 10.7 |
| `HW-` | Hardware | `design.md` section 10.8 |
| `EVT-` | Events and classes | `design.md` sections 11.1 to 11.7 |
| `INS-` | Instructors' time and pay | `design.md` section 11.8 |
| `ONL-` | Online classes | `design.md` section 11.9 |
| `POR-` | The member portal | `design.md` section 12 |
| `CNT-` | Documents and files | `design.md` section 12.1 |
| `ADM-` | Admin screens | `design.md` section 13 |
| `QUE-` | Task lists | `design.md` section 13.1 |
| `REP-` | Reports | `design.md` section 13.2 |
| `PRM-` | Permissions | `design.md` section 13.3 |
| `MSG-` | Transports, channels and mailing lists | `design.md` sections 14.1 to 14.3 |
| `NTF-` | Notifications | `design.md` section 14.2 |
| `SLK-` | Slack | `design.md` section 14.4 |
| `SEC-` | Security and privacy | `design.md` sections 15.1 to 15.7 and 15.9 |
| `AUD-` | Audit | `design.md` section 15.8 |
| `LOG-` | Logs | `design.md` section 15.8 |
| `MIG-` | Leaving Wild Apricot | `design.md` section 16 |
| `OPS-` | Operating requirements | `design.md` section 17 |
| `D` | Decisions | `design.md` section 19 |
| `R` | Proposals that wait for the project lead | `design.md` section 19 |
| A number | Open questions | `design.md` section 20 |
| `VOT-` | Board elections (Future) | `design.md` section 22.1 |
| `BKG-` | Equipment booking (Future) | `design.md` section 22.2 |
| `USE-` | Billing by use (Future) | `design.md` section 22.3 |
| `CAM-` | Cameras linked to activity (Future) | `design.md` section 22.5 |
| `FBK-` | A tip for the instructor (Future) | `design.md` section 22.7 |
| `W-` | Workflows | `workflows.md` |
