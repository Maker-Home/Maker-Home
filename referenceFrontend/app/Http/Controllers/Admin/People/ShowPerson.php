<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Household;
use App\ApiClient\PermissionKey;
use App\ApiClient\PersonSummary;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminPages;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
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
 * membership assigned. The API still answers each. Details the import source is in charge of are shown
 * read-only with the reason (MIG-25). `find` in the query searches the roll (listPeople) for a guardian
 * to add or a record to merge.
 */
final readonly class ShowPerson
{
    /** The query's names of the parts' cursors. */
    public const array CURSORS = ['memberships' => 'membershipsCursor', 'roles' => 'rolesCursor', 'messages' => 'messagesCursor'];

    /** How many people the duplicates and the search show. */
    private const int FEW = 10;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminPages  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes a part's refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminPages $pages,
        private RefusalsForPeople $refusals,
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
            return $this->pages->refused($person, 'readPerson', 'Person');
        }
        $cursors = [];
        foreach (self::CURSORS as $part => $name) {
            $value = $request->query($name);
            $cursors[$part] = is_string($value) && $value !== '' ? $value : null;
        }
        $find = $request->query('find');
        $find = is_string($find) && $find !== '' ? $find : null;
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
            'looksLike' => self::looksLike($request),
            'duplicates' => $listsPeople
                ? $this->part($this->api->listPossibleDuplicates($personId, null, self::FEW), 'listPossibleDuplicates') : null,
            'found' => $find !== null && $listsPeople
                ? $this->part($this->api->listPeople($find, limit: self::FEW), 'listPeople') : null,
            'household' => $person->householdId !== null && $seesMemberships
                ? $this->part($this->api->readHousehold($person->householdId), 'readHousehold') : null,
            'memberships' => $seesMemberships
                ? $this->part($this->api->listPersonMemberships($personId, $cursors['memberships']), 'listPersonMemberships') : null,
            'roles' => $this->access->holds(PermissionKey::SystemRoleView)
                ? $this->part($this->api->listPersonGivenRoles($personId, $cursors['roles']), 'listPersonGivenRoles') : null,
            'messages' => $this->access->holds(PermissionKey::MessagesRecordView)
                ? $this->part($this->api->listPersonMessages($personId, $cursors['messages']), 'listPersonMessages') : null,
        ])->render());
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
