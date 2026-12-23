# MakerHome, the Tampa Hackerspace member system: workflows

A workflow is one thing the member system has to support, written as what a person does and what the system does in answer. If something the hackerspace does every week is not in the index below, the design has a hole.

How to read one: the numbered steps are who does what, in order. **Who**, **Starts when**, **Ends with** and **Goes wrong** appear where they add something. **Needs** lists the requirements in `design.md` that the workflow relies on, by id. The detail is in the requirement and is not repeated here. **Open** names a question in `design.md` section 20 that is not yet answered. Where two workflows share ground, one line says which of them covers it. Words from the vocabulary in `design.md` section 4 mean the same here.

Marks: *Next* is planned for after launch. *Later* is a good idea with no commitment. *Future* is not planned, and is written up only so the architecture leaves room for it. *Proposed* is not yet decided, and the workflow says what it waits on.

## Index

| # | Workflow | Who |
|---|---|---|
| **Joining and membership** | | |
| W-1 | A visitor takes the tour | Visitor, admin |
| W-2 | Joining online | Visitor |
| W-3 | Orientation, the access card and first entry | New member, the person who brings them on |
| W-4 | Adding a person to a Family plan | Payer, new person |
| W-87 | A member under 18, and turning 16 or 18 | Child, guardian |
| W-5 | A renewal succeeds | System |
| W-6 | A renewal fails and is recovered | Member, system, admins |
| W-7 | A renewal fails and is never fixed | System, admins |
| W-8 | A card is about to expire, or a member changes how they pay | Member |
| W-122 | Paying with a card that is not saved | Payer |
| W-9 | Changing plan | Member |
| W-11 | Canceling and leaving | Member, admins |
| W-137 | A student or an educator gets the lower price | Member, nonmember, admin |
| W-12 | A lapsed member comes back | Former member |
| W-13 | Admins assign a membership | Admins |
| W-124 | An admin ends a membership | Admins |
| W-14 | Suspending and reinstating a person | Board |
| W-15 | Recording an outside payment, and refunding | Treasurer |
| W-16 | A chargeback arrives | Treasurer |
| W-123 | The treasurer decides a payment that could not be applied | Treasurer |
| W-17 | Month end | Treasurer |
| W-90 | A member moves to another payment company | Member |
| W-91 | The hackerspace changes payment company | Treasurer, system admin, members |
| W-101 | A legacy PayPal payment arrives | System, treasurer |
| W-102 | A legacy PayPal subscriber moves to a saved card | Member |
| W-103 | A sale at the Square register is read in | System, treasurer |
| W-105 | Someone gives a donation | Member, nonmember, treasurer |
| **Waiver** | | |
| W-18 | Publishing a new waiver version | Board |
| W-19 | Recording a waiver signed on paper | Admins |
| W-130 | Signing at the door | Instructor, attendee |
| **Store items** | | |
| W-20 | Taking a storage tote or pallet | Member |
| W-21 | No unit is free | Member |
| W-135 | Items that go with a class | Admin, member, nonmember |
| W-138 | Looking over the units | Shop steward, admin |
| W-22 | A recurring item expires | System, shop steward |
| W-23 | A tote that comes with a plan, a role or a certification | Admins |
| W-24 | "Whose tote is this?" | Shop steward |
| **Access** | | |
| W-25 | Putting the badge on a phone | Member |
| W-26 | Entering the building | Member |
| W-27 | Using a tool | Member |
| W-28 | Refused at a reader | Member |
| W-29 | The network is down | Member, reader |
| W-30 | A lost phone or a lost card | Member, admins |
| W-31 | A broken tool: reported, out of service, back in service | Member, shop steward |
| W-32 | Putting a new reader into service | Shop steward, system admin |
| W-89 | An admin builds a reader for the laser cutter | Admin, shop steward, system admin |
| W-117 | An admin types what a reader shows while it waits | Admin |
| W-119 | A wall display shows who is in the building | Everyone who comes in, admin |
| W-120 | A person signs at the entrance tablet | Visitor, member |
| W-133 | An admin updates the readers | Admin, system admin |
| W-139 | An admin unlocks a door or a tool by hand | Admin, shop steward |
| W-140 | A camera at a door reads a badge | Member, nonmember, admin, system admin |
| W-33 | Another system asks whether a person may use something | Integration |
| **Certifications** | | |
| W-34 | Setting up a certification, its class and what it unlocks | Events, shop steward |
| W-35 | Signing a person off by hand | Instructor, shop steward |
| W-36 | Renewing a certification, before or after it expires | Member, events |
| W-37 | Earning a certification from an online class (*Next*) | Member |
| W-128 | Orientation by video, with the ID checked in person (*Next*) | New member, admin |
| W-129 | Setting up an online class (*Next*) | Events |
| W-38 | Revoking a certification | Board, shop steward |
| W-132 | Setting up a trained orientation instructor | System admin, membership, instructor |
| **Events and classes** | | |
| W-39 | Scheduling a session of a class or an event | Events, instructor |
| W-40 | A member registers | Member |
| W-41 | A nonmember registers and pays | Nonmember |
| W-42 | Refused for a missing requirement | Member, nonmember |
| W-125 | Signing up for two sessions in order | Member, nonmember |
| W-126 | An instructor asks for a session to be moved or canceled | Instructor, admins |
| W-127 | A walk-in: an instructor lets a person in at the door | Instructor, member, nonmember |
| W-43 | A full session and its waitlist | Member, nonmember |
| W-134 | Changing the pricing level | Member, nonmember, admin, instructor |
| W-136 | A person messages their instructor | Member, nonmember, instructor |
| W-44 | Canceling a registration | Member, nonmember |
| W-92 | The instructor opens the room and the machine for a session | Instructor |
| W-93 | A nonmember gets in with the code from their confirmation | Nonmember |
| W-94 | An instructor edits the description and picture of their class | Instructor |
| W-45 | Check-in on the day | Instructor, attendees |
| W-46 | After a session: completion and attendance | Instructor |
| W-143 | A person reviews a session they came to | Member, nonmember, instructor, admin |
| W-95 | An instructor runs a session from their phone | Instructor |
| W-96 | What an instructor earned is worked out | System, treasurer |
| W-97 | The treasurer reviews and pays instructors | Treasurer |
| W-98 | An instructor checks what they taught and were paid | Instructor |
| W-144 | A person asks for a reimbursement | Member, volunteer, instructor |
| W-146 | The treasurer answers a reimbursement request and pays it back | Treasurer |
| W-147 | An approved reimbursement is voided | Treasurer |
| W-47 | A no-show | System, board |
| W-48 | Appealing a no-show | Member, board |
| W-49 | The hackerspace moves or cancels a session | Events, instructor |
| W-50 | Asking for a session | Member, nonmember |
| W-51 | A class needs a teacher | Events, instructors |
| W-131 | A member applies to teach a class | Member, events |
| W-52 | Proposing a new class (*Next*) | Member |
| W-53 | Open Make Night | Visitors, admin |
| W-54 | Booking an area for a private session | Events |
| W-55 | Declaring a closure | Board |
| **Messages** | | |
| W-56 | Sending a broadcast | Communications |
| W-57 | Joining and leaving a mailing list | Anyone |
| W-58 | An email bounces | System, admins |
| W-59 | Choosing how to be notified | Member |
| W-118 | Confirming a phone number by a texted code | Member |
| W-60 | Slack accounts matched, and directory syncs | System, admins |
| W-61 | Addressing a notification to a Slack channel | System admin |
| W-141 | An admin messages a person | Admin |
| W-142 | An admin reads what was sent | Admin |
| **Sign-in, website directory and pages** | | |
| W-107 | Signing in | Member, admin |
| W-108 | An action that asks for a reauthentication | Member, admin |
| W-109 | Setting up, losing and resetting a second factor | Member, admin, system admin |
| W-110 | Changing a sign-in address | Member, admin |
| W-111 | A member makes a personal token for a script | Member |
| W-79 | Signing in to a connected service through the member system (*Future*) | Member |
| W-80 | Registering a connected service (*Future*) | System admin |
| W-81 | The website directory: being listed, and finding someone | Member |
| W-82 | Publishing a members-only document | Admins |
| **Admins** | | |
| W-62 | An admin sits down to work | Any admin role |
| W-63 | The monthly board summary | Board |
| W-64 | The voting roll | Board |
| W-113 | The first system admin, and restoring access | System admin |
| W-114 | The nightly backup, and testing a restore | System, system admin |
| W-65 | Giving a person a role | System admin |
| W-88 | Changing what a role or an age band may do | System admin |
| W-76 | Someone shows up on the night and fills in their own details (*Future*) | Admin, person |
| W-83 | Who is behind on what | Membership, treasurer |
| W-66 | Adding a plugin | Volunteer developer, system admin |
| W-67 | Telling an outside system when something happens | System admin |
| W-68 | A person asks to be forgotten | Person, system admin |
| W-69 | Someone is testing stolen cards on the checkout | System, system admin |
| W-70 | A reader is stolen or a key leaks | System admin |
| W-112 | Someone tries codes at a reader | System, admins |
| W-115 | Something has gone wrong: the one-step responses | System admin |
| W-121 | An admin checks how search stands and rebuilds its copy | System admin |
| W-99 | A request from outside the building | Member, admin |
| W-106 | The treasurer sets what is taxed | Treasurer |
| **Leaving Wild Apricot** | | |
| W-85 | Taking an inventory of what is in Wild Apricot | System admin |
| W-104 | Confirming the PayPal fields and replacing the legacy program | System admin, treasurer |
| W-71 | An import run and its comparison | System admin |
| W-72 | A member brought over sets a password | Member |
| W-78 | Asking for a card, shadow billing, then switching in groups | Treasurer, membership, system admin |
| W-73 | A member gives a card again | Member, membership |
| W-74 | The last group, and the end of billing in Wild Apricot | Board, system admin |
| W-86 | Handing a membership back to Wild Apricot | Treasurer |
| W-75 | Shutting Wild Apricot down | System admin |

---

## Joining and membership

Moved: `workflows/members.md` and, for the workflows about money, `workflows/payments.md`. The index is `workflows/README.md`.

## Waiver

Moved: `workflows/members.md`. The index is `workflows/README.md`.

## Store items

Moved: `workflows/store.md`. The index is `workflows/README.md`.

## Access

Moved: `workflows/access.md`. The index is `workflows/README.md`.

## Certifications

Moved: `workflows/certifications.md`. The index is `workflows/README.md`.

## Events and classes

Moved: `workflows/events.md`.

## Messages

Moved: `workflows/messages.md`. The index is `workflows/README.md`.

## Sign-in, website directory and pages

Moved: `workflows/portal.md`

## Admins

Moved: `workflows/admin.md`. The index is `workflows/README.md`.

## Leaving Wild Apricot

Moved: `workflows/migration.md`. The index is `workflows/README.md`.
