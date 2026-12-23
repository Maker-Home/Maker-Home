# Workflows

A workflow is one thing the member system has to support, written as what a person does and what the system does in answer. If something the hackerspace does every week is not in the index below, the design has a hole.

How to read one: the numbered steps are who does what, in order. **Who**, **Starts when**, **Ends with** and **Goes wrong** appear where they add something. **Needs** lists the requirements the workflow relies on, by id; `docs/README.md` says which file holds each. The detail is in the requirement and is not repeated here. **Open** names an open question by its number. Where two workflows share ground, one line says which of them covers it. Words from the vocabulary mean the same here.

Marks: *Next* is planned for after launch. *Later* is a good idea with no commitment. *Future* is not planned, and is written up only so the architecture leaves room for it.

The moved workflows are in `access.md`, `store.md`, `portal.md`, `admin.md`, `certifications.md`, `messages.md`, `migration.md`, `members.md`, `payments.md`, `events.md`. Every other workflow is in `../workflows.md` until its area moves.

## Index

| # | Workflow | Who |
| --- | --- | --- |
| **Joining and membership** |  |  |
| [W-1](members.md#w-1-a-visitor-takes-the-tour) | A visitor takes the tour | Visitor, admin |
| [W-2](members.md#w-2-joining-online) | Joining online | Visitor |
| [W-3](members.md#w-3-orientation-the-access-card-and-first-entry) | Orientation, the access card and first entry | New member, the person who brings them on |
| [W-4](members.md#w-4-adding-a-person-to-a-family-plan) | Adding a person to a Family plan | Payer, new person |
| [W-87](members.md#w-87-a-member-under-18-and-turning-16-or-18) | A member under 18, and turning 16 or 18 | Child, guardian |
| [W-5](payments.md#w-5-a-renewal-succeeds) | A renewal succeeds | System |
| [W-6](payments.md#w-6-a-renewal-fails-and-is-recovered) | A renewal fails and is recovered | Member, system, admins |
| [W-7](payments.md#w-7-a-renewal-fails-and-is-never-fixed) | A renewal fails and is never fixed | System, admins |
| [W-8](payments.md#w-8-a-card-is-about-to-expire-or-a-member-changes-how-they-pay) | A card is about to expire, or a member changes how they pay | Member |
| [W-122](payments.md#w-122-paying-with-a-card-that-is-not-saved) | Paying with a card that is not saved | Payer |
| [W-9](members.md#w-9-changing-plan) | Changing plan | Member |
| [W-11](members.md#w-11-canceling-and-leaving) | Canceling and leaving | Member, admins |
| [W-137](payments.md#w-137-a-student-or-an-educator-gets-the-lower-price) | A student or an educator gets the lower price | Member, nonmember, admin |
| [W-12](members.md#w-12-a-lapsed-member-comes-back) | A lapsed member comes back | Former member |
| [W-13](members.md#w-13-admins-assign-a-membership) | Admins assign a membership | Admins |
| [W-124](payments.md#w-124-an-admin-ends-a-membership) | An admin ends a membership | Admins |
| [W-14](members.md#w-14-suspending-and-reinstating-a-person) | Suspending and reinstating a person | Board |
| [W-152](members.md#w-152-recording-a-violation-and-what-follows) | Recording a violation, and what follows | Steward, board |
| [W-15](payments.md#w-15-recording-an-outside-payment-and-refunding) | Recording an outside payment, and refunding | Treasurer |
| [W-16](payments.md#w-16-a-chargeback-arrives) | A chargeback arrives | Treasurer |
| [W-123](payments.md#w-123-the-treasurer-decides-a-payment-that-could-not-be-applied) | The treasurer decides a payment that could not be applied | Treasurer |
| [W-17](payments.md#w-17-month-end) | Month end | Treasurer |
| [W-90](payments.md#w-90-a-member-moves-to-another-payment-company) | A member moves to another payment company | Member |
| [W-91](payments.md#w-91-the-hackerspace-changes-payment-company) | The hackerspace changes payment company | Treasurer, system admin, members |
| [W-101](payments.md#w-101-a-legacy-paypal-payment-arrives) | A legacy PayPal payment arrives | System, treasurer |
| [W-102](payments.md#w-102-a-legacy-paypal-subscriber-moves-to-a-saved-card) | A legacy PayPal subscriber moves to a saved card | Member |
| [W-103](payments.md#w-103-a-sale-at-the-square-register-is-read-in) | A sale at the Square register is read in | System, treasurer |
| [W-105](payments.md#w-105-someone-gives-a-donation) | Someone gives a donation | Member, nonmember, treasurer |
| **Waiver** |  |  |
| [W-18](members.md#w-18-publishing-a-new-waiver-version) | Publishing a new waiver version | Board |
| [W-19](members.md#w-19-recording-a-waiver-signed-on-paper) | Recording a waiver signed on paper | Admins |
| [W-130](members.md#w-130-signing-at-the-door) | Signing at the door | Instructor, attendee |
| **Store items** |  |  |
| [W-20](store.md#w-20-taking-a-storage-tote-or-pallet) | Taking a storage tote or pallet | Member |
| [W-21](store.md#w-21-no-unit-is-free) | No unit is free | Member |
| [W-135](store.md#w-135-items-that-go-with-a-class) | Items that go with a class | Admin, member, nonmember |
| [W-138](store.md#w-138-looking-over-the-units) | Looking over the units | Shop steward, admin |
| [W-22](store.md#w-22-a-recurring-item-expires) | A recurring item expires | System, shop steward |
| [W-23](store.md#w-23-a-tote-that-comes-with-a-plan-a-role-or-a-certification) | A tote that comes with a plan, a role or a certification | Admins |
| [W-24](store.md#w-24-whose-tote-is-this) | "Whose tote is this?" | Shop steward |
| **Access** |  |  |
| [W-25](access.md#w-25-putting-the-badge-on-a-phone) | Putting the badge on a phone | Member |
| [W-26](access.md#w-26-entering-the-building) | Entering the building | Member |
| [W-27](access.md#w-27-using-a-tool) | Using a tool | Member |
| [W-28](access.md#w-28-refused-at-a-reader) | Refused at a reader | Member |
| [W-29](access.md#w-29-the-network-is-down) | The network is down | Member, reader |
| [W-30](access.md#w-30-a-lost-phone-or-a-lost-card) | A lost phone or a lost card | Member, admins |
| [W-31](access.md#w-31-a-broken-tool-reported-out-of-service-back-in-service) | A broken tool: reported, out of service, back in service | Member, shop steward |
| [W-32](access.md#w-32-putting-a-new-reader-into-service) | Putting a new reader into service | Shop steward, system admin |
| [W-89](access.md#w-89-an-admin-builds-a-reader-for-the-laser-cutter) | An admin builds a reader for the laser cutter | Admin, shop steward, system admin |
| [W-117](access.md#w-117-an-admin-types-what-a-reader-shows-while-it-waits) | An admin types what a reader shows while it waits | Admin |
| [W-119](access.md#w-119-a-wall-display-shows-who-is-in-the-building) | A wall display shows who is in the building | Everyone who comes in, admin |
| [W-120](access.md#w-120-a-person-signs-at-the-entrance-tablet) | A person signs at the entrance tablet | Visitor, member |
| [W-133](access.md#w-133-an-admin-updates-the-readers) | An admin updates the readers | Admin, system admin |
| [W-139](access.md#w-139-an-admin-unlocks-a-door-or-a-tool-by-hand) | An admin unlocks a door or a tool by hand | Admin, shop steward |
| [W-140](access.md#w-140-a-camera-at-a-door-reads-a-badge) | A camera at a door reads a badge | Member, nonmember, admin, system admin |
| [W-33](access.md#w-33-another-system-asks-whether-a-person-may-use-something) | Another system asks whether a person may use something | Integration |
| **Certifications** |  |  |
| [W-34](certifications.md#w-34-setting-up-a-certification-its-class-and-what-it-unlocks) | Setting up a certification, its class and what it unlocks | Events, shop steward |
| [W-35](certifications.md#w-35-signing-a-person-off-by-hand) | Signing a person off by hand | Instructor, shop steward |
| [W-36](certifications.md#w-36-renewing-a-certification-before-or-after-it-expires) | Renewing a certification, before or after it expires | Member, events |
| [W-37](certifications.md#w-37-earning-a-certification-from-an-online-class-next) | Earning a certification from an online class (*Next*) | Member |
| [W-128](certifications.md#w-128-orientation-by-video-with-the-id-checked-in-person-next) | Orientation by video, with the ID checked in person (*Next*) | New member, admin |
| [W-129](certifications.md#w-129-setting-up-an-online-class-next) | Setting up an online class (*Next*) | Events |
| [W-38](certifications.md#w-38-revoking-a-certification) | Revoking a certification | Board, shop steward |
| [W-132](certifications.md#w-132-setting-up-a-trained-orientation-instructor) | Setting up a trained orientation instructor | System admin, membership, instructor |
| **Events and classes** |  |  |
| [W-39](events.md#w-39-scheduling-a-session-of-a-class-or-an-event) | Scheduling a session of a class or an event | Events, instructor |
| [W-40](events.md#w-40-a-member-registers) | A member registers | Member |
| [W-41](events.md#w-41-a-nonmember-registers-and-pays) | A nonmember registers and pays | Nonmember |
| [W-42](events.md#w-42-refused-for-a-missing-requirement) | Refused for a missing requirement | Member, nonmember |
| [W-125](events.md#w-125-signing-up-for-two-sessions-in-order) | Signing up for two sessions in order | Member, nonmember |
| [W-126](events.md#w-126-an-instructor-asks-for-a-session-to-be-moved-or-canceled) | An instructor asks for a session to be moved or canceled | Instructor, admins |
| [W-127](events.md#w-127-a-walk-in-an-instructor-lets-a-person-in-at-the-door) | A walk-in: an instructor lets a person in at the door | Instructor, member, nonmember |
| [W-43](events.md#w-43-a-full-session-and-its-waitlist) | A full session and its waitlist | Member, nonmember |
| [W-134](events.md#w-134-changing-the-pricing-level) | Changing the pricing level | Member, nonmember, admin, instructor |
| [W-136](events.md#w-136-a-person-messages-their-instructor) | A person messages their instructor | Member, nonmember, instructor |
| [W-44](events.md#w-44-canceling-a-registration) | Canceling a registration | Member, nonmember |
| [W-92](events.md#w-92-the-instructor-opens-the-room-and-the-machine-for-a-session) | The instructor opens the room and the machine for a session | Instructor |
| [W-93](events.md#w-93-a-nonmember-gets-in-with-the-code-from-their-confirmation) | A nonmember gets in with the code from their confirmation | Nonmember |
| [W-94](events.md#w-94-an-instructor-edits-the-description-and-picture-of-their-class) | An instructor edits the description and picture of their class | Instructor |
| [W-45](events.md#w-45-check-in-on-the-day) | Check-in on the day | Instructor, attendees |
| [W-46](events.md#w-46-after-a-session-completion-and-attendance) | After a session: completion and attendance | Instructor |
| [W-143](events.md#w-143-a-person-reviews-a-session-they-came-to) | A person reviews a session they came to | Member, nonmember, instructor, admin |
| [W-95](events.md#w-95-an-instructor-runs-a-session-from-their-phone) | An instructor runs a session from their phone | Instructor |
| [W-96](events.md#w-96-what-an-instructor-earned-is-worked-out) | What an instructor earned is worked out | System, treasurer |
| [W-97](events.md#w-97-the-treasurer-reviews-and-pays-instructors) | The treasurer reviews and pays instructors | Treasurer |
| [W-98](events.md#w-98-an-instructor-checks-what-they-taught-and-were-paid) | An instructor checks what they taught and were paid | Instructor |
| [W-144](events.md#w-144-a-person-asks-for-a-reimbursement) | A person asks for a reimbursement | Member, volunteer, instructor |
| [W-146](events.md#w-146-the-treasurer-answers-a-reimbursement-request-and-pays-it-back) | The treasurer answers a reimbursement request and pays it back | Treasurer |
| [W-147](events.md#w-147-an-approved-reimbursement-is-voided) | An approved reimbursement is voided | Treasurer |
| [W-148](events.md#w-148-connecting-the-books) | Connecting the books | System admin, treasurer |
| [W-149](events.md#w-149-mapping-the-accounts) | Mapping the accounts | Treasurer |
| [W-150](events.md#w-150-a-posting-fails-and-is-retried) | A posting fails, and is retried | Treasurer |
| [W-151](events.md#w-151-year-end) | Year end | Treasurer |
| [W-47](events.md#w-47-a-no-show) | A no-show | System, board |
| [W-48](events.md#w-48-appealing-a-no-show) | Appealing a no-show | Member, board |
| [W-49](events.md#w-49-the-hackerspace-moves-or-cancels-a-session) | The hackerspace moves or cancels a session | Events, instructor |
| [W-50](events.md#w-50-asking-for-a-session) | Asking for a session | Member, nonmember |
| [W-51](events.md#w-51-a-class-needs-a-teacher) | A class needs a teacher | Events, instructors |
| [W-131](events.md#w-131-a-member-applies-to-teach-a-class) | A member applies to teach a class | Member, events |
| [W-52](events.md#w-52-proposing-a-new-class-next) | Proposing a new class (*Next*) | Member |
| [W-53](events.md#w-53-open-make-night) | Open Make Night | Visitors, admin |
| [W-54](events.md#w-54-booking-an-area-for-a-private-session) | Booking an area for a private session | Events |
| [W-55](events.md#w-55-declaring-a-closure) | Declaring a closure | Board |
| **Messages** |  |  |
| [W-56](messages.md#w-56-sending-a-broadcast) | Sending a broadcast | Communications |
| [W-57](messages.md#w-57-joining-and-leaving-a-mailing-list) | Joining and leaving a mailing list | Anyone |
| [W-58](messages.md#w-58-an-email-bounces) | An email bounces | System, admins |
| [W-59](messages.md#w-59-choosing-how-to-be-notified) | Choosing how to be notified | Member |
| [W-118](messages.md#w-118-confirming-a-phone-number-by-a-texted-code) | Confirming a phone number by a texted code | Member |
| [W-60](messages.md#w-60-slack-accounts-matched-and-directory-syncs) | Slack accounts matched, and directory syncs | System, admins |
| [W-61](messages.md#w-61-addressing-a-notification-to-a-slack-channel) | Addressing a notification to a Slack channel | System admin |
| [W-141](messages.md#w-141-an-admin-messages-a-person) | An admin messages a person | Admin |
| [W-142](messages.md#w-142-an-admin-reads-what-was-sent) | An admin reads what was sent | Admin |
| **Sign-in, website directory and pages** |  |  |
| [W-107](portal.md#w-107-signing-in) | Signing in | Member, admin |
| [W-108](portal.md#w-108-an-action-that-asks-for-a-reauthentication) | An action that asks for a reauthentication | Member, admin |
| [W-109](portal.md#w-109-setting-up-losing-and-resetting-a-second-factor) | Setting up, losing and resetting a second factor | Member, admin, system admin |
| [W-145](portal.md#w-145-an-admin-gives-a-person-a-temporary-password) | An admin gives a person a temporary password | Admin, member |
| [W-110](portal.md#w-110-changing-a-sign-in-address) | Changing a sign-in address | Member, admin |
| [W-111](portal.md#w-111-a-member-makes-a-personal-token-for-a-script) | A member makes a personal token for a script | Member |
| [W-79](portal.md#w-79-signing-in-to-a-connected-service-through-the-member-system-future) | Signing in to a connected service through the member system (*Future*) | Member |
| [W-80](portal.md#w-80-registering-a-connected-service-future) | Registering a connected service (*Future*) | System admin |
| [W-81](portal.md#w-81-the-website-directory-being-listed-and-finding-someone) | The website directory: being listed, and finding someone | Member |
| [W-82](portal.md#w-82-publishing-a-members-only-document) | Publishing a members-only document | Admins |
| **Admins** |  |  |
| [W-62](admin.md#w-62-an-admin-sits-down-to-work) | An admin sits down to work | Any admin role |
| [W-63](admin.md#w-63-the-monthly-board-summary) | The monthly board summary | Board |
| [W-64](admin.md#w-64-the-voting-roll) | The voting roll | Board |
| [W-113](admin.md#w-113-the-first-system-admin-and-restoring-access) | The first system admin, and restoring access | System admin |
| [W-114](admin.md#w-114-the-nightly-backup-and-testing-a-restore) | The nightly backup, and testing a restore | System, system admin |
| [W-65](admin.md#w-65-giving-a-person-a-role) | Giving a person a role | System admin |
| [W-88](admin.md#w-88-changing-what-a-role-or-an-age-band-may-do) | Changing what a role or an age band may do | System admin |
| [W-76](admin.md#w-76-someone-shows-up-on-the-night-and-fills-in-their-own-details-future) | Someone shows up on the night and fills in their own details (*Future*) | Admin, person |
| [W-83](admin.md#w-83-who-is-behind-on-what) | Who is behind on what | Membership, treasurer |
| [W-66](admin.md#w-66-adding-a-plugin) | Adding a plugin | Volunteer developer, system admin |
| [W-67](admin.md#w-67-telling-an-outside-system-when-something-happens) | Telling an outside system when something happens | System admin |
| [W-68](admin.md#w-68-a-person-asks-to-be-forgotten) | A person asks to be forgotten | Person, system admin |
| [W-69](admin.md#w-69-someone-is-testing-stolen-cards-on-the-checkout) | Someone is testing stolen cards on the checkout | System, system admin |
| [W-70](admin.md#w-70-a-reader-is-stolen-or-a-key-leaks) | A reader is stolen or a key leaks | System admin |
| [W-112](admin.md#w-112-someone-tries-codes-at-a-reader) | Someone tries codes at a reader | System, admins |
| [W-115](admin.md#w-115-something-has-gone-wrong-the-one-step-responses) | Something has gone wrong: the one-step responses | System admin |
| [W-121](admin.md#w-121-an-admin-checks-how-search-stands-and-rebuilds-its-copy) | An admin checks how search stands and rebuilds its copy | System admin |
| [W-99](admin.md#w-99-a-request-from-outside-the-building) | A request from outside the building | Member, admin |
| [W-106](admin.md#w-106-the-treasurer-sets-what-is-taxed) | The treasurer sets what is taxed | Treasurer |
| **Leaving Wild Apricot** |  |  |
| [W-85](migration.md#w-85-taking-an-inventory-of-what-is-in-wild-apricot) | Taking an inventory of what is in Wild Apricot | System admin |
| [W-104](migration.md#w-104-confirming-the-paypal-fields-and-replacing-the-legacy-program) | Confirming the PayPal fields and replacing the legacy program | System admin, treasurer |
| [W-71](migration.md#w-71-an-import-run-and-its-comparison) | An import run and its comparison | System admin |
| [W-72](migration.md#w-72-a-member-brought-over-sets-a-password) | A member brought over sets a password | Member |
| [W-78](migration.md#w-78-asking-for-a-card-shadow-billing-then-switching-in-groups) | Asking for a card, shadow billing, then switching in groups | Treasurer, membership, system admin |
| [W-73](migration.md#w-73-a-member-gives-a-card-again) | A member gives a card again | Member, membership |
| [W-74](migration.md#w-74-the-last-group-and-the-end-of-billing-in-wild-apricot) | The last group, and the end of billing in Wild Apricot | Board, system admin |
| [W-86](migration.md#w-86-handing-a-membership-back-to-wild-apricot) | Handing a membership back to Wild Apricot | Treasurer |
| [W-75](migration.md#w-75-shutting-wild-apricot-down) | Shutting Wild Apricot down | System admin |
