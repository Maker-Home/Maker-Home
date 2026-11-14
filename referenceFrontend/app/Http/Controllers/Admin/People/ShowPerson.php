<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\AuditEntryKind;
use App\ApiClient\ListedCapability;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\PersonSummary;
use App\ApiClient\Provider;
use App\ApiClient\ProviderList;
use App\ApiClient\ProviderState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Contracts\RandomSource;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}`: one person's page (docs/design.md ADM-2, readPerson), with only the
 * fields the API answers for this caller, and beside them what the API gives of the person to a caller
 * who may see it: the people they look like (listPossibleDuplicates), their household (readHousehold),
 * their memberships (listPersonMemberships), roles (listPersonGivenRoles) and messages
 * (listPersonMessages), each paged by its own cursor. Each part is asked only of a person who holds its
 * permission, and a part the API refuses shows its refusal in its place.
 *
 * The actions are offered as the person's permissions allow: their details changed, their name and date
 * of birth changed, suspending and reinstating, guardians added and removed, a merge reviewed and a
 * membership assigned, a sign-in address given after a photo ID is checked (MEM-21), with the
 * idempotency key the page draws, a chat account tied and untied (SLK-2), and the person brought up to
 * date from the import source (MIG-29). The API still answers each. What the import source is in charge
 * of (the name, the date of birth, the email address and the phone) is shown read-only with the reason,
 * and the postal address and the emergency contact are still entered (MIG-25). `find` in the query
 * searches the roll (listPeople) for a guardian to add or a record to merge, a page at a time by its
 * own cursor, each person found shown with their email address where the API answers it.
 *
 * The page leads to what is kept on other screens (ADM-2, AUD-7): the newest changes to the person's
 * record (listAuditEntries on that record, changes only, so the page's own reads and what the person did
 * to other records are left to the whole trail) with the way to the whole of it and to what the person
 * did, their roles, and resetting their second factor. The chat transports a tie can name are the
 * message transports in use that carry chat (listProviders), asked only of a person who may see providers.
 * Times are shown in the organization's time zone.
 *
 * The sign-in address form's idempotency key is drawn anew for each view, but for the view after a
 * sending whose outcome is not known (`unavailable`, `unexpected`, `idempotencyKeyInFlight`): there the
 * key that was sent is put back, so that pressing again repeats that sending and is answered with its
 * first result (API-4, R64).
 */
final readonly class ShowPerson
{
    /** The query's names of the parts' cursors. */
    public const array CURSORS = ['memberships' => 'membershipsCursor', 'roles' => 'rolesCursor', 'messages' => 'messagesCursor'];

    /** The query's name of the search's cursor. */
    public const string FIND_CURSOR = 'findCursor';

    /** The refusals after which a sending's outcome is not known, so its idempotency key is kept for a repeat. */
    private const array UNSURE = [RefusalCode::Unavailable, RefusalCode::Unexpected, RefusalCode::IdempotencyKeyInFlight];

    /** How many people the duplicates and the search show. */
    private const int FEW = 10;

    /** How many of the newest changes to the record the page shows; its reads are left to the whole trail. */
    public const int HISTORY = 5;

    /** The kind of record a person is in the audit trail. */
    public const string PERSON_RECORD = 'person';

    /** The ability a message transport declares when it carries chat. */
    public const string CARRIES_CHAT = 'carriesChat';

    /** How many random bytes an idempotency key is made of. */
    private const int IDEMPOTENCY_BYTES = 16;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  RandomSource  $random  The idempotency key of the sign-in address form.
     * @param  OrganizationTime  $time  The organization's time zone, which times are shown in.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private RandomSource $random,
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
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Person');
        }
        $cursors = [];
        foreach (self::CURSORS as $part => $name) {
            $value = $request->query($name);
            $cursors[$part] = is_string($value) && $value !== '' ? $value : null;
        }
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

        return new Response($this->views->make('admin.people.show', [
            'person' => $person,
            'may' => $may,
            'cursors' => $cursors,
            'find' => $find,
            'findCursor' => $findCursor,
            'looksLike' => self::looksLike($request),
            'duplicates' => $listsPeople
                ? $this->part($this->api->listPossibleDuplicates($personId, null, self::FEW), 'listPossibleDuplicates') : null,
            'found' => $find !== null && $listsPeople
                ? $this->part($this->api->listPeople($find, cursor: $findCursor, limit: self::FEW), 'listPeople') : null,
            'household' => $person->householdId !== null && $seesMemberships
                ? $this->part($this->api->readHousehold($person->householdId), 'readHousehold') : null,
            'memberships' => $seesMemberships
                ? $this->part($this->api->listPersonMemberships($personId, $cursors['memberships']), 'listPersonMemberships') : null,
            'roles' => $this->access->holds(PermissionKey::SystemRoleView)
                ? $this->part($this->api->listPersonGivenRoles($personId, $cursors['roles']), 'listPersonGivenRoles') : null,
            'messages' => $this->access->holds(PermissionKey::MessagesRecordView)
                ? $this->part($this->api->listPersonMessages($personId, $cursors['messages']), 'listPersonMessages') : null,
            'history' => $this->access->holds(PermissionKey::SystemAuditView)
                ? $this->part($this->api->listAuditEntries(recordKind: self::PERSON_RECORD, recordId: $personId, kind: AuditEntryKind::Change, limit: self::HISTORY), 'listAuditEntries') : null,
            'chatTransports' => $this->chatTransports($person),
            'signInKey' => $this->signInKey($request),
            'zone' => $this->time->zone(),
        ])->render());
    }

    /**
     * The idempotency key of the sign-in address form: the one last sent, where its outcome is not known,
     * and otherwise a new one.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    private function signInKey(Request $request): string
    {
        $refused = $request->session()->get(FormFaults::REFUSAL_KEY);
        $sent = $request->old('idempotencyKey');
        if (is_array($refused) && ($refused['form'] ?? null) === 'signInAddress' && is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1
            && in_array(RefusalCode::tryFrom(is_string($refused['code'] ?? null) ? $refused['code'] : ''), self::UNSURE, true)) {
            return $sent;
        }

        return bin2hex($this->random->bytes(self::IDEMPOTENCY_BYTES));
    }

    /**
     * The chat transports a tie can name: null when the person may not tie one or cannot see the
     * person's contact points, and otherwise the message transports in use that carry chat, as far as the
     * person may see providers.
     *
     * @param  Person  $person  The person as read.
     * @return list<Provider>|ShownRefusal|null
     */
    private function chatTransports(Person $person): array|ShownRefusal|null
    {
        if ($person->contactPoints === null || ! $this->access->holds(PermissionKey::MessagesChatAccountTie)) {
            return null;
        }
        if (! $this->access->holds(PermissionKey::SystemProviderView)) {
            return [];
        }
        $listed = $this->part($this->api->listProviders(ListedCapability::MessageTransport, ProviderState::InUse), 'listProviders');
        if (! $listed instanceof ProviderList) {
            return $listed;
        }

        return array_values(array_filter($listed->items, static fn (Provider $provider): bool => in_array(self::CARRIES_CHAT, $provider->abilities, true)));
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
