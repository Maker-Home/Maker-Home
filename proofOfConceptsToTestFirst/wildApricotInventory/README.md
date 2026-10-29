# TEST ONLY: Wild Apricot account inventory

**This directory is a test. It is not part of the member system, nothing depends on it, and it is deleted once its findings are written into `docs/design.md` section 16.**

Getting data out of Wild Apricot is well understood. This test answers what the documentation cannot: what is in this particular account. Its findings shape the importer (MIG-2), the comparison every import run must produce (MIG-3), and the matching of saved cards to members (MIG-13).

## What it answers

1. **Volumes.** How many contacts, how many are members, members by membership level and by status, and how many are archived.
2. **The field inventory.** Every contact field, system and custom, with its name, type, who may see it, and its fill rate (the share of contacts with a value). It then lists the fields whose names look like:
   - email or text-message consent or opt-out;
   - directory visibility or privacy choices;
   - recurring payment, card, token or payment profile (the key question: is each member's link to their saved card at the payment processor exposed?);
   - terms or waiver acceptance;
   - tool certifications or sign-offs;
   - an access card or badge number;
   - an identity check.

   It also counts, per field, the privacy level each contact has set on their own value, which the API documents as part of every contact field value.
3. **Memberships.** Each membership level with its renewal period and whether the level charges automatically; members on levels that charge automatically versus those that do not; renewal due dates by month; and bundles (family memberships) by size.
4. **Money.** Invoices by year and order type, payments by year, type and tender, and every key a payment carries with its fill count, so it is clear whether a payment holds a reference to the processor's own transaction. It also reads the last 35 days of the audit log and lists the keys of its "technical details" with value shapes only.

   **4a. The PayPal link field.** Legacy members pay dues through PayPal subscriptions; a small legacy program receives PayPal's payment notifications, finds the member by a PayPal value kept in a field on the member's record, falls back to the email address when there is none, and records the payment. Nobody remembers the field's name, so this section finds it and checks it, in counts only:
   - **Candidates by name:** fields whose name or system code holds paypal, pay pal, subscr, profile, payer, recurring or ipn.
   - **Candidates by value shape:** text fields where at least 3 values are filled and a quarter or more of them fit a known PayPal shape: `I-` and 12 capital letters or digits (a subscription or recurring payments profile id), `S-` and 17 (an older subscription id), or 13 capital letters or digits that are not all digits (a payer id).
   - **For each candidate:** its type and access settings, how many contacts have a value, how many distinct values, how many values more than one contact holds, counts by shape, a skeleton of the values (each run of letters and digits shown only by its length, such as `I-X{12}` or `x{3}@x{7}.x{4}`), and the contacts with a value by membership status and level.
   - **The cross-check:** payments that look like PayPal ones (a tender named with "paypal", or a comment holding 17 capital letters or digits with a digit among them, the shape of a PayPal transaction id), and per candidate, contacts with a value and such payments, with a value and none, and with such payments and no value. No date filter is sent for payments, so this is every payment the server lists; the PayPal-like payments are counted by year to show how far back that is.
   - **The email fallback:** of the contacts with such payments and no value, how many share their email address with another contact (the fallback cannot tell them apart) and how many have none.

   It is the field when nearly every contact with PayPal-like payments has a value in it, no value is held by more than one contact, and the values fit one shape.

   **4b. Sales tax charged today.** Wild Apricot lets an admin set up to two tax rates and apply them to membership, event, online store and manual invoices, never to donations. Nobody is sure whether this account charges tax, or on what; the new system has to know before tax is designed. The section answers it from each invoice line's documented tax details (`OrderDetails`, `Taxes`), in counts and totals only:
   - **Where the details came from:** the invoice list already read for section 4 when its rows carry their lines (the specification says they do), with no further request; otherwise the most recent invoices fetched one at a time, at most `--max-invoices` of them, paced like every other request, with how many were read out of how many are listed.
   - **Counts:** invoices examined (voided ones counted and left out), invoices with tax information on any line, invoices with tax charged; the invoices with tax by kind (membership, event, online store, donation, manual or other, from `OrderType`), each out of the invoices examined of that kind, and by year.
   - **The taxes:** each tax named on a line, as Tax 1 or Tax 2 with its name and rate (the account's own settings), whether a public tax id is set (the id itself is not printed), the lines naming it and the lines it was charged on, and whether one or two taxes are charged.
   - **Totals:** the tax charged and the net amount it was charged on, per tax and per year. These are the organization's own totals; no single invoice's amount is printed.
   - **One line in plain words**, such as "No invoice examined carries tax" or "Tax is charged on event invoices only", and the latest year examined beside the latest year with tax.

   Section 5 adds how many event registration types are set to use the account's tax settings (`UseTaxScopeSettings`), from the registration types it already reads.
5. **Events.** Events by year and type, registrations, how often check-in is recorded, waitlist entries, guests, registrants who are members versus not, and which registration types are limited to members.
6. **What the key could read.** Every resource tried, with its outcome: readable, refused, not found or not understood, and the HTTP status. A resource it cannot read is a finding, not a failure.
7. **Rate limits.** How many requests were made, and whether Wild Apricot ever answered "too many requests".

## What it does

- It first obtains an access token. Wild Apricot requires this to be a POST to its token address, `https://oauth.wildapricot.org/auth/token`, with the API key. **That request obtains a token and changes nothing in the account.** It is in its own function and can go to that one address only.
- Every other request is a GET to `api.wildapricot.org`, and only to a fixed list of addresses: the version list, the account, contacts, contact fields, membership levels, bundles, member groups, saved searches, invoices, payments, refunds, donations, tenders, events, event registrations, event registration types, the audit log and continuing-education records, and, only for section 4b when the invoice list carries no invoice lines, single invoices by id. The one function that reads data refuses any other address before a request is made.
- It reads lists a page of 100 at a time, waits between requests (at least 1.6 seconds between pages of contacts, 0.3 seconds otherwise), stops at a fixed number of pages, and says so in the report when a list was not read whole. If Wild Apricot says "too many requests", it waits a minute, tries once more, and reports it.
- A full run takes several minutes, mostly for the contact list.

## What it cannot do

- The script contains no code that creates, changes or deletes anything. The token request is the only request that is not a GET.
- It writes no file and stores nothing.
- It never prints the key, a name, an email address, a phone number, an address, an id, or any field value. The organization's own name is not printed either. What it prints are counts, field names, types, fill rates, month and year buckets, the names of membership levels and tenders and the names and rates of the account's taxes (which the organization's admins set, like field names), the organization's own tax totals, and value "shapes", in which every run of letters is shown as `a` and every run of digits as `9`. For a yes-or-no field or a choice field flagged in section 2a, it counts how many contacts gave each answer. The output can be shared as it is.

## What is needed to run it

- PHP 8.3 or later with the curl extension.
- An API key from Wild Apricot. Only a full account administrator can create one. In the admin view: **Apps**, then **Authorized applications**, then **Authorize application**, choose **Server application**, give it a name such as "Inventory test", copy the API key shown under the name, choose the **Read only** access setting, and **Save**. Wild Apricot's help says a read-only application "will not be able to update or add to your WildApricot database", which is what this test wants.
- Once the findings are written up, remove the application again with **Deauthorize** on the same screen.

## How to run it

First check the script itself, with no key and no network:

```
php testInventoryReadOnly.php --self-test
```

Then the real run. The key is read from the environment so it is not typed on the command line. The leading space on the first line keeps it out of most shells' history, and the last line clears the variable:

```
 export WILD_APRICOT_API_KEY='paste the key here'
php testInventoryReadOnly.php > inventory.txt
unset WILD_APRICOT_API_KEY
```

Redirecting into `inventory.txt` is your choice; the script itself writes nothing. Options: `--max-events=N` reads registrations for the N most recent events (default 300). `--max-invoices=N` caps the invoices section 4b fetches one at a time when the invoice list carries no invoice lines (default 200, at most 1500, 0 for none); each takes one request at the usual 0.3-second pace, so 200 add about a minute. When the list carries the lines it is unused and nothing extra is fetched. `--paypal-field="Exact field name"` is for once section 4a has found the PayPal field: the section then reports on that field alone, as the answer rather than a candidate, and adds how many of its values fit no known shape and the shortest and longest value length. The name must match the field name in section 2 exactly. `--help` prints the usage.

## How to read the result

The report is numbered like the list above and ends with its own short guide.

| Look at | What it tells the migration |
|---|---|
| Section 0, the operations listed for each resource | A read-only key should show GET only. If it shows more, the key was made with full access; make a read-only one. |
| Section 1 against what the admin screens show | The counts should match. A large gap means filters or paging did not work as documented (see "Unverified" below). |
| Section 2, fill rates | Fields that are empty or nearly empty need not be brought across. Fields that are well filled must be. |
| Section 2a, the recurring-payment heading | A well-filled field here may hold each member's link to their saved card. None found means the link is not in the contact record and has to come from the payment company. |
| Section 2b | Which privacy choices members have actually made, so they can be honored after the move. |
| Section 3 | How many members renew automatically by level, when renewals fall, and how many family bundles exist. |
| Section 4, payment keys and audit keys | Whether a payment can be tied to the processor's own transaction (needed to match cards to members). |
| Section 4a | Which field holds the legacy members' PayPal value. It is the field when "such payments and no value" is near 0, no value is held by more than one contact, and the skeletons show one shape; then run again with `--paypal-field` to confirm. Otherwise look further: the field may be named and shaped otherwise, or the legacy program matches most members by email. |
| Section 4b | "No invoice examined carries tax", with the latest year examined the current one, means no tax is charged today; when fewer invoices were examined than are listed, that holds for the recent ones only. "Tax is charged on ..." with the latest year with tax the current one means tax is charged today: the new system must carry it on, or the treasurer must decide to stop. A latest year with tax well before the latest year examined means tax was charged once and has stopped. "No invoice examined carries tax information at all" means this run cannot tell; see "Unverified". |
| Section 5 | Whether check-in and waitlists are used enough to need importing. |
| Section 6 | Anything refused or not found. |
| "stopped early" or "the server ignored paging" | That list was not read whole and its counts are a floor. |

## What to send back

The whole output, and the number of contacts and members the Wild Apricot admin screens show, to compare with section 1. If only the PayPal question is being answered, section 4a on its own is enough; it holds counts, field, tender, level and status names and skeletons only, and is safe to paste as it is. Once the field is known, send section 4a from a run with `--paypal-field` as well. For the tax question, section 4b and the registration types line of section 5 are enough; they hold counts, the account's tax names and rates, kinds of invoice, years and totals only, and are safe to paste as they are. Say too whether the admin screens show any tax set up (in Wild Apricot's finance settings), to compare.

## Sources read

| Address | What was taken from it |
|---|---|
| `https://gethelp.wildapricot.com/en/articles/182` (Using WildApricot's API) | Base address `https://api.wildapricot.org`, which lists the available versions; JSON is the default; gzip compression; the limits: 40 requests a minute for the contact list, 120 for a single contact, 400 for anything else. |
| `https://gethelp.wildapricot.com/en/articles/484` (API authentication) | The token request: POST to `https://oauth.wildapricot.org/auth/token`, header `Authorization: Basic` of `APIKEY:` followed by the key, body `grant_type=client_credentials&scope=auto`; the answer holds `access_token`, `expires_in` (1800 seconds in the example), and `permissions` with `accountId` and `availableScopes`; a refused token gives HTTP 401; the token is sent as `Authorization: Bearer`. |
| `https://gethelp.wildapricot.com/en/articles/180` (Authorizing external applications) | Where the key is made, that only a full administrator can make one, and the Read only access setting. |
| `https://gethelp.wildapricot.com/en/articles/502` (Contacts admin API call) | Archived contacts are included unless filtered with `Archived eq false`; the `$filter` syntax; `Renewal due` used as a filter field name; choice fields hold an id and a label. |
| `https://gethelp.wildapricot.com/en/articles/2911` (Updating your API integrations for pagination) | Paging is required for contacts, events, payments, invoices, refunds, donations, event registrations, membership levels, member groups, audit log, bundles and saved searches: `$top` at most 100 and `$skip`, with `$async=false` for contacts, repeated until a page holds fewer than 100. |
| `https://gethelp.wildapricot.com/en/articles/487` (API status codes) | The error format (`code`, `message`, `details`) and the meaning of 400, 401, 403, 404, 429 (too many requests; a client that does not slow down may be blocked) and the 4096-character query limit. |
| `https://gethelp.wildapricot.com/en/articles/501` (EventRegistrations admin API call) | Registrations are listed per event or per contact. |
| `https://gethelp.wildapricot.com/en/articles/503` and `504` (ContactFields, Bundles) | Fetched; the article text could not be extracted, so nothing was taken from them. |
| `https://api.swaggerhub.com/apis/WildApricot` | The published API descriptions: the admin API and a separate member API. |
| `https://api.swaggerhub.com/apis/WildApricot/wild-apricot_public_api/9.6.1-oas3?resolved=true` (the admin API description) | Server `https://api.wildapricot.org/v2.3`; every path, parameter and response field the script uses: contacts (`$async`, `resultId`, `$filter`, `$top`, `$skip`, `$count`; `Contacts`, `MembershipEnabled`, `Status`, `MembershipLevel`, `FieldValues` with `CustomAccessLevel`, `TermsOfUseAccepted`), the asynchronous answer (`ResultId`, `ProcessingState`, checked every 5 seconds), contact fields (`FieldName`, `SystemCode`, `FieldType`, `IsSystem`, `Access`, `RulesAndTermsInfo`), membership levels (`Type`, `RenewalPeriod.Kind`, `RenewalPeriod.AutomaticRecurringPayments`), bundles (`ParticipantsCount`), invoices (`includeVoided`, `OrderType`, `DocumentDate`, `IsPaid`, `VoidedDate`), payments (`Type`, `Tender`, `PaymentMethodID`, `FieldValues`), tenders, refunds, events (`$sort=ByStartDate desc`, `EventType`, `ConfirmedRegistrationsCount`, `PendingRegistrationsCount`, `CheckedInAttendeesNumber`), event registrations (`eventId`, `includeWaitlist`, `includeDetails`, `IsCheckedIn`, `OnWaitlist`, `IsGuestRegistration`, `Status`), event registration types (`Availability`, `IsWaitlistEnabled`), the audit log (`StartDate`, `EndDate`, `Items`, `DocumentType`, `DocumentAction`, `Properties`), and HTTP 429 "Wait for a minute and try again". |
| `https://api.swaggerhub.com/apis/WildApricot/wild-apricot_public_api/9.14.0-oas3` (the newest admin API description, marked unpublished; read unresolved, as the resolved form of this version is refused by the site) | The continuing-education records resource `ceuRecords` with `ReturnCount`, and an `includeCanceled` option on event registrations (not used). For section 4b: the invoice list answers `Invoices`, a list of `Invoice`, and `Invoice` holds `OrderDetails` (a list of `OrderDetailRecord` with `Value`, `OrderDetailType`, `Notes` and `Taxes`); `Taxes` is `SalesTaxInfo` with `NetAmount`, `CalculatedTax1`, `CalculatedTax2`, `Amount`, `RoundedAmount`, `Tax1` and `Tax2`, each a `SalesTax` with `Name`, `PublicId` and `Rate`; the list has no parameter that asks for or leaves out the lines; a single invoice is `GET /accounts/{accountId}/invoices/{invoiceId}`; `OrderType` is one of `Undefined`, `MembershipApplication`, `MembershipRenewal`, `MembershipLevelChange`, `EventRegistration`, `Donation`, `OnlineStore`; an event registration type has `UseTaxScopeSettings`; store orders (`/store/orders`) carry `isTaxesApplied` and `isTaxesIncludedTotal`. No resource and no account property holds the tax settings themselves. The same tax fields are in 9.6.1-oas3. |
| `https://raw.githubusercontent.com/WildApricot/ApiSamples/master/PHP/sampleApplication.php` | The official PHP sample's token request (same as article 484) and contact paging with `$async=false`, `$top` and `$skip`; a filter `Member eq true`; and that the contact list may come back either as a list or wrapped under `Contacts`. |

## Unverified

Each of these is handled so that a wrong guess shows in the report as "not found", "not understood" or "refused", or as a list marked as not read whole, and never as a crash or a silently wrong count.

- **API version v2.3.** It comes from the API description; the help articles show v2 and v2.1 in examples. The script first asks the base address for the versions it lists and uses v2.3 if it is listed, or the newest one listed otherwise. The shape of that answer is not documented.
- **The filters `Member eq true` and `Archived eq true`.** The first appears only in a commented line of the official sample; the article documents `Archived eq false`. Each is asked as a count only.
- **Whether the contact list returns every field** when no `$select` is given. A field that never appears on any contact is marked "never returned on a contact".
- **The renewal date field.** It is found by the system code `RenewalDue` or the name "Renewal due"; the name is in the article, the system code is a guess.
- **Paging on bundles and event registrations.** The pagination article says they require `$top` and `$skip`, but the API description does not list those parameters for them. If the server ignores them, the script notices the repeated page, stops, and says "the server ignored paging". Tenders and contact fields are read without paging, as the description shows.
- **The audit log's `Properties`.** Documented only as an object holding the technical details of the transaction; read both as an object and as a list of name and value pairs.
- **Continuing-education records (`ceuRecords`).** Only in the newest, unpublished description; probed for a count only.
- **What a read-only key may read.** The help says a read-only application cannot change data; it does not say whether it may read finances or the audit log. Section 6 answers it.
- **The asynchronous contact search.** The script asks for the synchronous form, as the pagination article does. If the server answers asynchronously anyway, it follows the documented second step.
- **The PayPal value shapes.** `I-` and 12, `S-` and 17, and 13 characters for a payer id are assumptions until real values confirm them; so is the 17-character transaction id looked for in payment comments, and that the legacy program's payments carry a tender named with "paypal" or such an id in their comment. The skeletons are printed so that a shape not on the list still shows.
- **Where a payment's tender and comment are.** The script reads the tender's name from the payment's `Tender.Name`, or from the tender list by `Tender.Id` when the payment carries only the id; the comment from `Comment` and `PublicComment`; the payer from `Contact.Id`. A contact's email address is read from `Email`, or from the field whose system code is `Email`.
- **Whether the invoice list really returns each invoice's lines.** The specification puts `OrderDetails` on every `Invoice`, list included, but does not say the list fills it. When no listed invoice carries lines, section 4b fetches the most recent ones one at a time and says so; if those carry none either, it says "No invoice examined carries tax information at all", which means this run cannot tell.
- **How the tax fields are filled.** Whether a line without tax carries a `Taxes` object of zeros, carries none, or carries the account's taxes with nothing calculated is not documented. The section counts a tax as named when `Tax1` or `Tax2` has a name or a rate, and as charged only when its calculated amount is not zero, so none of these readings can show tax that was not charged.
- **The rate's unit.** `Rate` is documented only as "Tax rate value"; whether 7 means 7 percent or 0.07 does is not said. It is printed as given.
- **Whether `NetAmount` is before tax when prices include it.** Documented as the "net amount from invoice items"; a store order's `isTaxesIncludedTotal` suggests prices can include tax. The net totals are printed as summed.
- **The kind of a manual invoice.** No order type names one; the section takes `Undefined` to be a manual invoice and shows it as "manual or other".
- **Where tax is set up.** The API exposes no tax settings, only the taxes applied on invoice lines and, per event registration type, whether the account's tax settings are used. A tax set up and never charged shows only through that count and the admin screens.
- A forum post reports a limit of 200 requests a minute that is not in the documentation; the script's pacing stays well under it.

## What the documentation says the API does not expose

- **Saved card references.** No field in the admin API description holds a payment processor's token, customer, profile or vault reference. A payment's `PaymentMethodID` is documented as "last digits of a credit card or cheque number". Automatic renewal is documented only per membership level (`AutomaticRecurringPayments`), not per member. Unless this account has a custom field for it, or the audit log's technical details carry one (sections 2a and 4 check both), the link from a member to their saved card has to come from the payment company.
- **Passwords.** A contact's password can be set through the API but never read.
- **Email opt-outs.** There is no documented property for them; if the account keeps them, they are contact fields, and section 2a finds them by name. Sent emails and their recipients have their own resources, which this test does not read.
- **Directory privacy.** This one is exposed: each field has an access setting, and each contact's value carries the level that contact chose (section 2b).
- **Website page content.** The admin API has no resource for the site's pages.
- **Files.** Pictures and attachments can be downloaded one at a time by id, and the attachments resource can describe given ids, but there is no list of the site's files or document library. This test does not read them.
