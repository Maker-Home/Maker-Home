<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChatTransport;
use App\ApiClient\ChatTransportList;
use App\ApiClient\ImportRun;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\IncludeStatus;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}`: one person's page (docs/design.md ADM-2, API-25, readPerson), with only
 * the fields the API answers for this caller, among them the household, the memberships not ended and the
 * roles the person holds now, which the record carries. The record is read with two includes beside it,
 * the first ten of the person's messages and where they stand in each agreement with each signature
 * (AGR-2, AGR-7), and the page names them and asks no permission of its own for them: the answer says
 * whether this caller may be given each. Given, it is drawn; where it waits for the caller to confirm it
 * is them, or the server could not read it just then, its card says so; where the caller may not be given
 * it, no card is drawn, but for the agreements' head where the caller may record a paper waiver. A later page of the messages (`messagesCursor`) is read
 * from listPersonMessages, ten at a time, where the read says the caller may be given them. The people a person looks like are
 * not read here: they are asked for where a person is added and where two records are merged. Every membership ever held (listPersonMemberships) is read only when the page is opened to show
 * the memberships that have ended (`memberships=all`), or at a later page of them. The extra services the
 * person holds, ended ones among them (listPersonServiceHoldings), are read where the caller may see
 * holdings (docs/design.md SVC-12). A part the API refuses shows its refusal in its place.
 *
 * The actions are offered as the person's permissions allow: their details changed, the link that
 * confirms their email address sent again while it is not confirmed (SEC-14), their name and date
 * of birth changed, suspending and reinstating, guardians added and removed, a merge reviewed and a
 * membership assigned, a sign-in address given after a photo ID is checked (MEM-21), with the
 * idempotency key the page draws, a chat account tied and untied (SLK-2), and the person brought up to
 * date from the import source (MIG-29), with the state of the run that was started and, beside each
 * membership the source keeps, when the source last brought it. The API still answers each. What the
 * import source is in charge of (the name, the date of birth, the email address and the phone) is shown
 * read-only with the reason, and the postal address and the emergency contact are still entered (MIG-25). `find` in the query
 * searches the roll (listPeople) for a guardian to add or a record to merge, a page at a time by its
 * own cursor, each person found shown with their email address where the API answers it.
 *
 * The page leads to what is kept on other screens (ADM-2, AUD-7, W-110): the person's history and what
 * they did, on the audit trail's screen, which reads them when it is opened, so the page reads no entry
 * of the trail when it opens (R582); their roles; and resetting their second factor. The chat transports a tie can name are
 * those listChatTransports gives a holder of the permission to tie one, and only those that take a tie
 * now are offered. Times are shown in the organization's time zone.
 *
 * The sign-in address form and the form that sends the confirming link again each carry an idempotency
 * key ({@see IdempotencyKeys}), so a press repeated after an unsure answer is answered with the first.
 */
final readonly class ShowPerson
{
    /** The query's names of the parts' cursors. */
    public const array CURSORS = ['memberships' => 'membershipsCursor', 'messages' => 'messagesCursor'];

    /** The query's name of the search's cursor. */
    public const string FIND_CURSOR = 'findCursor';

    /** The query's name of the run a refresh from the import source started, to show its state. */
    public const string REFRESH_RUN = 'refreshRun';

    /** How many chat transports one call of the list reads: the largest page the API gives. */
    private const int TRANSPORTS = 200;

    /** How many people the search shows, and how many messages a page of them shows. */
    private const int FEW = 10;

    /** The query's name of the choice that shows every membership, ended ones among them, and its value. */
    public const array ALL_MEMBERSHIPS = ['memberships' => 'all'];

    /** The type of record a person is in the audit trail. */
    public const string PERSON_RECORD = 'person';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  IdempotencyKeys  $keys  The idempotency keys of the forms that take one.
     * @param  OrganizationTime  $time  The organization's time zone, which times are shown in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the parts' cursors and a search in its query.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $cursors = [];
        foreach (self::CURSORS as $part => $name) {
            $value = $request->query($name);
            $cursors[$part] = is_string($value) && $value !== '' ? $value : null;
        }
        $person = $this->api->readPerson($personId, PersonInclude::Messages->value.','.PersonInclude::Agreements->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Person');
        }
        $allMemberships = $request->query(array_key_first(self::ALL_MEMBERSHIPS)) === self::ALL_MEMBERSHIPS['memberships'] || $cursors['memberships'] !== null;
        $find = $request->query('find');
        $find = is_string($find) && $find !== '' ? $find : null;
        $findCursor = $request->query(self::FIND_CURSOR);
        $findCursor = is_string($findCursor) && $findCursor !== '' ? $findCursor : null;
        $may = [];
        foreach (PermissionKey::cases() as $permission) {
            $may[$permission->value] = $this->access->holds($permission);
        }
        $seesMemberships = $this->access->holds(PermissionKey::MembersMembershipView);
        $listsPeople = $this->access->holds(PermissionKey::MembersPersonList);
        $messages = self::included($person, PersonInclude::Messages, $person->included?->messages);
        if ($cursors['messages'] !== null && $messages !== null) {
            $messages = $this->part($this->api->listPersonMessages($personId, $cursors['messages'], self::FEW), 'listPersonMessages');
        }

        return new Response($this->views->make('admin.people.show', [
            'person' => $person,
            'may' => $may,
            'cursors' => $cursors,
            'find' => $find,
            'findCursor' => $findCursor,
            'looksLike' => self::looksLike($request),
            'found' => $find !== null && $listsPeople
                ? $this->part($this->api->listPeople($find, cursor: $findCursor, limit: self::FEW), 'listPeople') : null,
            'household' => $person->household,
            'allMemberships' => $allMemberships,
            'memberships' => $allMemberships && $seesMemberships
                ? $this->part($this->api->listPersonMemberships($personId, $cursors['memberships']), 'listPersonMemberships') : null,
            'membershipsNow' => $person->memberships,
            'serviceHoldings' => $this->access->holds(PermissionKey::MembersServiceHoldingView)
                ? $this->part($this->api->listPersonServiceHoldings($personId), 'listPersonServiceHoldings') : null,
            'roles' => $person->roles,
            'messages' => $messages,
            'agreements' => self::included($person, PersonInclude::Agreements, $person->included?->agreements),
            'showsMoney' => $this->access->holds(PermissionKey::MoneyAccountView),
            'showsHistory' => $this->access->holds(PermissionKey::SystemAuditView),
            'chatTransports' => $this->chatTransports($person),
            'refreshRun' => $this->refreshRun($request, $personId),
            'signInKey' => $this->keys->forForm($request, 'signInAddress'),
            'emailLinkKey' => $this->keys->forForm($request, 'emailLink'),
            'zone' => $this->time->zone(),
        ])->render());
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
    private static function included(Person $person, PersonInclude $include, ?object $given): ?object
    {
        if ($given !== null) {
            return $given;
        }
        if (self::among($person->includeWaiting ?? [], $include)) {
            return IncludeStatus::Waiting;
        }

        return self::among($person->includable ?? [], $include) ? IncludeStatus::Failed : null;
    }

    /**
     * Whether a list of includes, as the read answered it, holds one.
     *
     * @param  list<PersonInclude|string>  $includes  The list.
     * @param  PersonInclude  $include  The include.
     */
    private static function among(array $includes, PersonInclude $include): bool
    {
        foreach ($includes as $named) {
            if ($named === $include || $named === $include->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * The chat transports a tie can name: null when the person may not tie one or cannot see the
     * person's contact points, and otherwise every transport listChatTransports gives, read to the end of
     * its pages, each with whether it takes a tie now.
     *
     * @param  Person  $person  The person as read.
     * @return list<ChatTransport>|ShownRefusal|null
     */
    private function chatTransports(Person $person): array|ShownRefusal|null
    {
        if ($person->contactPoints === null || ! $this->access->holds(PermissionKey::MessagesChatAccountTie)) {
            return null;
        }
        $transports = [];
        $cursor = null;
        do {
            $listed = $this->part($this->api->listChatTransports($cursor, self::TRANSPORTS), 'listChatTransports');
            if (! $listed instanceof ChatTransportList) {
                return $listed;
            }
            $transports = [...$transports, ...$listed->items];
            $cursor = $listed->nextCursor;
        } while ($cursor !== null);

        return $transports;
    }

    /**
     * The run a refresh from the import source started, as the API answers it now: null where no run is
     * named, or the person may not refresh people.
     *
     * @param  Request  $request  The request, with the run's id in its query where a refresh just started one.
     * @param  string  $personId  The person's id.
     */
    private function refreshRun(Request $request, string $personId): ImportRun|ShownRefusal|null
    {
        $runId = $request->query(self::REFRESH_RUN);
        if (! is_string($runId) || $runId === '' || ! $this->access->holds(PermissionKey::MembersPersonRefresh)) {
            return null;
        }

        return $this->part($this->api->readPersonImportRefresh($personId, $runId), 'readPersonImportRefresh');
    }

    /**
     * One part of the page as the API answered it: the answer, or its refusal fit to show.
     *
     * @template T of object
     *
     * @param  T|Refusal  $answer  The API's answer.
     * @param  string  $operation  The operation, for the log.
     * @return T|ShownRefusal
     */
    private function part(object $answer, string $operation): object
    {
        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation) : $answer;
    }

    /**
     * The people a person just made looks like, as the making flashed them.
     *
     * @param  Request  $request  The request.
     * @return list<PersonSummary>
     */
    private static function looksLike(Request $request): array
    {
        $flashed = $request->session()->get(CreatePerson::LOOKS_LIKE_KEY);
        if (! is_array($flashed)) {
            return [];
        }
        $people = [];
        foreach ($flashed as $summary) {
            if (is_array($summary) && is_string($summary['id'] ?? null) && is_string($summary['name'] ?? null)) {
                $people[] = new PersonSummary($summary['id'], $summary['name']);
            }
        }

        return $people;
    }
}
