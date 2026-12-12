<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AccountingPayeeLine;
use App\ApiClient\AccountingPayeeLineList;
use App\ApiClient\AccountingPostingList;
use App\ApiClient\AccountingPostingState;
use App\ApiClient\ApiPool;
use App\ApiClient\BillingAccountSummary;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Plugin;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\PersonSections;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}`: the admin's page of one person (docs/design.md ADM-2, API-25, PAY-32),
 * one page in sections under the record head: Overview, Billing, Access, Events, Violations, Messages,
 * Details, Account and Activity ({@see PersonSections}), each with the cards it holds, and everything the page shows
 * is on it when it opens. A section the caller may not open stands with its heading and the kit's sentence,
 * and none of its reads is made. The page is the person's form: the Details section holds their own fields
 * and their two photos open, filled in and ready to change ({@see PersonDetailsReader}), saved by the head's
 * Save ({@see ChangePerson}), with Discard beside it, and it has no Edit.
 *
 * The record is read with the includes its cards draw: where the person stands in each agreement with each
 * signature (AGR-2, AGR-7), their ID checks (MEM-18), their certification holdings, for the card What they
 * can do and the Access section, the first page of their messages, which the Messages card's list goes on
 * from under its bar ({@see PersonMessagesList}), their extra items, their sign-in
 * sessions and personal tokens, their access cards, their badge's phones, their registrations and their
 * no-shows; each of which the answer says whether this caller may be given. A card that pages names its
 * include only for the first page, and asks its list for a later one. The account is read with the first
 * page of its saved methods, invoices and payments. Each section's cards are drawn by a reader of its own
 * ({@see PersonOverviewReader}, {@see PayerBillingReader}, {@see PersonAccessReader},
 * {@see PersonRegistrationsReader}, {@see PersonViolationsReader}, {@see PersonMessagesReader},
 * {@see PersonActivityReader}), each read
 * only where the caller may make it and the record says there is something to read; a part the API
 * refuses shows its refusal in its place, and the rest stands. The account refused draws its refusal in
 * the Billing section, and nothing that waits on it is read. For a person who may read the postings to the
 * books, the Billing section's card Books reads the person's customer and vendor there (listAccountingPayees),
 * whether a posting of theirs waits for a person (listAccountingPostings), and the accounting plugin's name, in
 * the second round.
 *
 * The page asks for its reads at once where they do not depend on each other (docs/codingStandards.md,
 * Pages). The read of who is calling goes first, alone. Then, together, the person ({@see PersonPageRecord})
 * and the organization. Then, once the person is given, together, every read of the open sections that
 * needs only the person: the fields the organization defines, the account with its includes, the open
 * cases, the blocks, the violations with the two thresholds, the activity, a later page the address asks
 * for, and, where the page was opened from
 * a list, the person's neighbors in it: nothing about the person is read before the person is given. Then,
 * once the account is given, each membership billed that the person's read does not carry, and the plan of
 * one it carries with free months left; then the plan of one read then. Opened with nothing more in its
 * address, for a person with no photo, roles or membership read alone, the page makes sixteen calls for a
 * caller who holds every permission: who is calling, the organization, the person, the fields, the note,
 * what entering requires, the account, the open cases, the person's customer and vendor in the books, whether a posting of
 * theirs waits for a person, the accounting plugin that is on, the blocks, the violations, the two thresholds and the activity. What a card needs of its own answer is read as it is drawn: a limited token's words, and the
 * catalogue the powers are counted in.
 *
 * Every list is paged as it was on its own page: each pager keeps the page's other cursors in its link
 * ({@see self::KEPT}), and the paged cards are redrawn together ({@see self::PAGED}), so the address
 * describes the screen. Every act on the page acts in place (public/assets/parts.js) and names the parts
 * that show the same fact. Opened with {@see PersonActivityReader::CONFIRM}, where the activity holds lines
 * back until the caller confirms it is them, the page is drawn under the one dialog that asks it; opened
 * without, it never waits behind the dialog.
 *
 * Each card reads, and its one button opens a form of its own; an act the caller lacks the permission
 * for is drawn disabled, and the API still answers each (docs/codingStandards.md, Pages). The button that
 * sends the confirming link again carries an idempotency key ({@see IdempotencyKeys}), so a press repeated
 * after an unsure answer is answered with the first. Times are shown in the organization's time zone.
 * What keeps a press of its own, and why:
 *
 * - The sign-in email (Add sign-in email, Change email), whose form confirms with Send: it asks the caller to confirm it is them, asks that an
 *   ID was seen, and sends a link to the new address.
 * - Resend confirmation email, in the head's More: it sends a message, and changes nothing of the record.
 * - Check ID, whose form confirms with Record: it makes another record, the ID check.
 * - Suspend, Reinstate, Merge and Reset second factor, in the head's More: acts on the whole person, each
 *   with an effect of its own.
 * - The cards' rows and the other records' cards (memberships, items, agreements, guardians, the badge, chat
 *   accounts, roles, sign-ins and tokens, the import, access cards, renewals): each is another record,
 *   added or removed on its own.
 */
final readonly class ShowPerson
{
    /** The page's route. */
    public const string ROUTE = 'admin.people.show';

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'the list';

    /** The query's name of the memberships' cursor. */
    public const string MEMBERSHIPS_CURSOR = 'membershipsCursor';

    /** The query's name of the run a refresh from the import source started, to show its state. */
    public const string REFRESH_RUN = 'refreshRun';

    /** The query's name of the choice that shows every membership, ended ones among them, and its value. */
    public const array ALL_MEMBERSHIPS = ['memberships' => 'all'];

    /** The head's part. */
    public const string HEAD = 'personHead';

    /**
     * Every query field a pager or a link that narrows a list keeps: each list's cursor, the memberships'
     * choice, the activity's types, and the list the page was opened from with the place in it, so that
     * the address describes the whole screen.
     */
    public const array KEPT = [
        ListAddress::FIELD,
        Stepping::AT,
        'memberships',
        self::MEMBERSHIPS_CURSOR,
        PersonSignIns::SESSIONS_CURSOR,
        PersonSignIns::TOKENS_CURSOR,
        PersonAccessReader::CARDS_CURSOR,
        PersonAccessReader::PHONES_CURSOR,
        PersonRegistrationsReader::CURSOR,
        NoShowHistory::CURSOR,
        PersonViolationsReader::CURSOR,
        ...PersonMessagesReader::FIELDS,
        PersonActivityReader::TYPES,
        PersonActivityReader::CURSOR,
    ];

    /**
     * The paged parts of the page, which each of its pagers and each link that narrows a list redraws
     * together, so the address describes the screen: the Getting started card with the memberships, the sign-ins and tokens, the access
     * cards, the badge's phones, the registrations, the no-shows, the violations, the messages and the activity.
     */
    public const string PAGED = 'personGettingStarted membershipsList personSignIns personAccessCards personBadge personRegistrations noShowHistory personViolations messagesList personActivity';

    /**
     * The parts of the page a press redraws in place (public/assets/parts.js), each drawn always, empty
     * where it shows nothing. Each set names, the part the press is made in first, every part that shows
     * the same fact, and a press that changes the person also every part that holds a form carrying the
     * person's version tag (App\Support\Admin\RecordTags): the head, and the Details section, the part that
     * holds the page's form ({@see self::FORM_PART}), so a second press sends the new tag. A press that
     * redraws the form asks first where it holds changes not saved (public/assets/recordHead.js). A press
     * that redraws the head redraws the refusals under it too, so a refusal never outlives the next press;
     * and each such press goes back to the page with the list it was opened from (ChangeCourse::listOf()),
     * so the head keeps its stepping. Suspend and Reinstate change the standing, in the head and on the
     * memberships, the Getting started card and the Summary of the At a glance column, with their refusal under the head, and the
     * activity, which records the change.
     */
    public const string STANDING = 'personHead personActs personSummary personGettingStarted membershipsList personDetails personActivity';

    /**
     * Reset second factor: the head, the Sign-in card's line, and the Sign-ins and tokens card, since a
     * reset ends the person's other sign-ins, and the form, whose tag it moves.
     */
    public const string SECOND_FACTOR = 'personHead personActs personSignIn personSignIns personDetails';

    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'personForm';

    /** The part that holds the page's form: the Details section. */
    public const string FORM_PART = 'personDetails';

    /** Save and Discard: the head, with the names, the refusals under it, the contact card of the At a glance column, and the form. */
    public const string DETAILS = 'personHead personActs personGlance personDetails';

    /** Resend confirmation email, in More: the head, which draws it again with a new key, and its refusal under it. */
    public const string EMAIL = 'personHead personActs';

    /** Check ID: the ID check card, the legal name in the head, the Summary's ID check line, and the form, whose legal name a check locks. */
    public const string IDENTITY = 'identityChecks personHead personActs personSummary personDetails';

    /** What recording or ending an affiliation for a lower price redraws: the Affiliations card and the Summary's Affiliations line (MEM-23). */
    public const string AFFILIATIONS = 'affiliations personSummary';

    /** Attach the scan: the Agreements card, and the Summary and the Getting started card, which count the agreements not signed. Record a paper signature is a page of its own, which leads back to the person's page. */
    public const string AGREEMENTS = 'personAgreements personSummary personGettingStarted';

    /**
     * Add sign-in email and Change email: the Sign-in card, and the Sign-ins and tokens card, since
     * a change ends the person's other sign-ins; the contact card of the At a glance column; the Getting started card's sign-in line; and the form, whose tag it moves, its email being the
     * address for messages beside the one they sign in with.
     */
    public const string SIGN_IN = 'personSignIn personSignIns personGlance personGettingStarted personDetails';

    /** End, Revoke and Sign out everywhere: the Sign-ins and tokens card. */
    public const string SIGN_INS = 'personSignIns';

    /** Add or remove a guardian: the Guardians card, the Summary's Guardians line, and the form, whose tag it moves. */
    public const string GUARDIANS = 'personGuardians personSummary personDetails';

    /** Import now: the Import card, which shows the run it started. */
    public const string IMPORT = 'personImport';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  PersonDetailsReader  $details  The Details section, the page's form.
     * @param  PersonOverviewReader  $overview  The reads of the Overview's cards.
     * @param  PayerBillingReader  $billing  The reads of the Billing section.
     * @param  PersonAccessReader  $accessCards  The reads of the Access section.
     * @param  PersonRegistrationsReader  $registrations  The reads of the Registrations section.
     * @param  PersonViolationsReader  $violations  The reads of the Violations section.
     * @param  PersonMessagesReader  $messages  A later page of the messages.
     * @param  PersonActivityReader  $activity  The activity.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The account's refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The idempotency keys of the forms that take one.
     * @param  OrganizationTime  $time  The organization's time zone, which times are shown in.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list of people, where Back alone leads by the page's nature.
     * @param  Factory  $views  Blade.
     * @param  AccountingPlugin  $books  The accounting plugin that is on, which the card Books names and picks from.
     */
    public function __construct(
        private ApiPool $pool,
        private PersonPageRecord $record,
        private PersonDetailsReader $details,
        private PersonOverviewReader $overview,
        private PayerBillingReader $billing,
        private PersonAccessReader $accessCards,
        private PersonRegistrationsReader $registrations,
        private PersonViolationsReader $violations,
        private PersonMessagesReader $messages,
        private PersonActivityReader $activity,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
        private AccountingPlugin $books,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with each list's cursor, the activity's types, the run a refresh started, the list's address and the ask to confirm it is you in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        // Who is calling, alone and first: every read after it needs it.
        $this->access->token();
        // Round 1: the person with the includes the cards draw, and the organization. A card that pages
        // names its include for its first page alone, as each reader's opening says.
        $this->record->open($personId);
        $this->record->include(PersonInclude::Agreements, PersonInclude::IdentityChecks, PersonInclude::Affiliations, PersonInclude::Messages);
        $this->details->open();
        $this->overview->open($request, $personId);
        $this->billing->open();
        $this->accessCards->open($request);
        $this->registrations->open($request);
        $this->violations->open($request);
        $this->messages->open($request, $personId);
        $this->activity->open($request);
        $this->record->ask();
        $this->time->ask();
        $this->pool->send();
        $person = $this->record->person();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Person');
        }
        $sections = PersonSections::of($person, $this->access);
        // Round 2: every read of the open sections that needs only the person, and the neighbors where the
        // page was opened from a list: no read about the person is made before the person is given.
        $this->details->ask();
        $this->overview->ask();
        $askedPayees = null;
        $askedWaiting = null;
        if ($sections->opens(PersonSections::BILLING)) {
            $this->billing->ask();
            if ($this->access->mayCall('listAccountingPayees')) {
                $askedPayees = $this->pool->listAccountingPayees($person->id);
                $askedWaiting = $this->pool->listAccountingPostings(state: AccountingPostingState::NeedsPerson, personId: $person->id, limit: 1);
                $this->books->ask();
            }
        }
        if ($sections->opens(PersonSections::ACCESS)) {
            $this->accessCards->ask();
        }
        if ($sections->opens(PersonSections::REGISTRATIONS)) {
            $this->registrations->ask();
        }
        if ($sections->opens(PersonSections::VIOLATIONS)) {
            $this->violations->ask();
        }
        if ($sections->opens(PersonSections::MESSAGES)) {
            $this->messages->ask();
        }
        if ($sections->opens(PersonSections::ACTIVITY)) {
            $this->activity->ask();
        }
        $steps = $this->stepping->ask($request, PeopleList::ROUTE, PeopleList::OPERATION, $person->id, self::ROUTE, 'personId');
        $this->pool->send();
        // Round 3, only once the account is given: each membership billed that the person's read does not
        // carry, and the plan of one it carries with free months left. Round 4: the plan of one read then.
        $account = $sections->opens(PersonSections::BILLING) ? $this->billing->account() : null;
        if ($account instanceof BillingAccountSummary) {
            $this->billing->askAfterAccount($this->overview->recurringItems());
            $this->pool->send();
            $this->billing->askPlans();
            $this->pool->send();
        }
        $confirmed = $sections->opens(PersonSections::ACTIVITY) ? $this->activity->confirm($request) : null;
        if ($confirmed instanceof RedirectResponse) {
            return $confirmed;
        }
        $agreements = self::included($person, PersonInclude::Agreements, $person->included?->agreements);

        return new Response($this->views->make('admin.people.show', [
            'person' => $person,
            'sections' => $sections,
            'signInsRevocable' => PersonSignIns::revocableBy($this->access, $person->id),
            'currentPerson' => $this->access,
            'birthShown' => $person->dateOfBirth !== null || $this->access->mayCall('changePersonDateOfBirth'),
            'signInShown' => $person->secondFactorSetUp !== null || $this->access->mayCall('changeSignInAddressForPerson'),
            'agreementsShown' => $agreements !== null || $this->access->mayCall('recordPaperSignature'),
            'membershipsCursor' => FormInput::query($request, self::MEMBERSHIPS_CURSOR),
            'looksLike' => self::looksLike($request),
            'allMemberships' => $this->overview->allMemberships(),
            'agreements' => $agreements,
            'identityChecks' => self::included($person, PersonInclude::IdentityChecks, $person->included?->identityChecks),
            'affiliations' => self::included($person, PersonInclude::Affiliations, $person->included?->affiliations),
            'ownRecord' => $this->access->id() === $person->id,
            'relationships' => Relationships::toPerson($person, $this->access),
            ...$this->details->shown($request, $person),
            ...$this->overview->shown(),
            ...$this->billingShown($account),
            ...$this->payeesShown($askedPayees?->answer(), $askedWaiting?->answer()),
            ...($sections->opens(PersonSections::ACCESS) ? $this->accessCards->shown() : ['certifications' => null, 'accessCards' => null, 'phones' => null]),
            'mayGrant' => $this->access->mayCall('grantCertification'),
            'mayRevoke' => $this->access->mayCall('revokeCertificationHolding'),
            ...($sections->opens(PersonSections::REGISTRATIONS) ? $this->registrations->shown() : ['registrations' => null, 'noShowHistory' => null]),
            'mayDecide' => $this->access->mayCall('excuseNoShow'),
            ...($sections->opens(PersonSections::VIOLATIONS) ? $this->violations->shown() : PersonViolationsReader::closed()),
            'messages' => $sections->opens(PersonSections::MESSAGES) ? $this->messages->messages() : null,
            'messagesBar' => $sections->opens(PersonSections::MESSAGES) ? $this->messages->bar() : null,
            'messagesKept' => $this->messages->kept(),
            'activity' => $sections->opens(PersonSections::ACTIVITY) ? $this->activity->activity() : null,
            'types' => $this->activity->types(),
            'confirmRefused' => $confirmed,
            'emailLinkKey' => $this->keys->forForm($request, 'emailLink'),
            'zone' => $this->time->zone(),
            'steps' => $this->stepping->drawn($steps) ?? OpenedFrom::backAlone($request, $this->urls->route(PeopleList::ROUTE), self::BACK_TO),
        ])->render());
    }

    /**
     * The query of a link of one list on the page: the fields of the request that every pager and every
     * link that narrows a list keeps ({@see self::KEPT}), with these set or, where null, taken off, so the
     * page's other lists stay as they are.
     *
     * @param  Request  $request  The page's request.
     * @param  array<string, ?string>  $set  The query fields to set, each null to take it off.
     * @return array<string, string>
     */
    public static function kept(Request $request, array $set): array
    {
        $kept = array_filter(array_intersect_key($request->query(), array_flip(self::KEPT)), is_string(...));

        return array_filter([...$kept, ...$set], is_string(...));
    }

    /**
     * What the Billing section's card Books draws (docs/design.md QBO-3, QBO-4): the person's customer and
     * vendor in the books, or the refusal of the read, and the accounting plugin whose lists Set vendor and
     * Set customer pick from, which are offered only while a posting of the person waits for a person to
     * mend it; nothing where the person may not read them.
     *
     * @param  AccountingPayeeLineList|Refusal|null  $payees  The read; null where it was not made.
     * @param  AccountingPostingList|Refusal|null  $waiting  The person's first posting that waits for a person; null where it was not read.
     * @return array{payees: ?list<AccountingPayeeLine>, payeesRefusal: ?ShownRefusal, booksPlugin: ?Plugin, payeeWaits: bool}
     */
    private function payeesShown(AccountingPayeeLineList|Refusal|null $payees, AccountingPostingList|Refusal|null $waiting): array
    {
        return [
            'payees' => $payees instanceof AccountingPayeeLineList ? $payees->items : null,
            'payeesRefusal' => $payees instanceof Refusal ? $this->refusals->forPerson($payees, 'listAccountingPayees') : null,
            'booksPlugin' => $payees === null ? null : $this->books->plugin(),
            'payeeWaits' => $waiting instanceof AccountingPostingList && $waiting->items !== [],
        ];
    }

    /**
     * What the Billing section draws: the account with every list's answer where it was given; its refusal,
     * as a person reads it, where it was not; nothing where the section is closed.
     *
     * @param  BillingAccountSummary|Refusal|null  $account  The account as read; null where the section is closed.
     * @return array<string, mixed>
     */
    private function billingShown(BillingAccountSummary|Refusal|null $account): array
    {
        if ($account instanceof BillingAccountSummary) {
            return ['account' => $account, 'accountRefused' => null, ...$this->billing->shown()];
        }

        return ['account' => null, 'accountRefused' => $account === null ? null : $this->refusals->forPerson($account, 'readAccount')];
    }

    /**
     * One include of the person as the read answered it: what was given, why it was not where the caller
     * may be given it, or null where the caller may not, which draws no card.
     *
     * @template T of object
     *
     * @param  Person  $person  The person as read.
     * @param  PersonInclude  $include  The include.
     * @param  T|null  $given  What the read gave of it; null where it gave none.
     * @return T|IncludeStatus|null
     */
    public static function included(Person $person, PersonInclude $include, ?object $given): ?object
    {
        return $given ?? IncludeStatus::of($person->includable, $person->includeWaiting, $include);
    }

    /**
     * The people a person just made looks like, as the making flashed them.
     *
     * @param  Request  $request  The request.
     * @return list<Reference>
     */
    private static function looksLike(Request $request): array
    {
        $flashed = $request->session()->get(CreatePerson::LOOKS_LIKE_KEY);
        if (! is_array($flashed)) {
            return [];
        }
        $people = [];
        foreach ($flashed as $summary) {
            // One kept before the API gave each record its version tag has none, and is not drawn.
            if (is_array($summary) && is_string($summary['id'] ?? null) && is_string($summary['etag'] ?? null) && is_string($summary['name'] ?? null)) {
                $people[] = new Reference($summary['id'], $summary['etag'], $summary['name']);
            }
        }

        return $people;
    }
}
