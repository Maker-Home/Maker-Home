<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Violations\Violation;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's violations (docs/design.md VIO-7, VIO-9), the newest that happened first: the person page's
 * Violations tab draws it. A caller who reads violations for every record is given every one whole; a steward
 * whose holding is limited to an area, those whose place is under it. The person, and a guardian of a child, are
 * given only the violations whose type told the person, and of each only the fields for the person (the mine key,
 * built in). Anyone else is answered as for a person who does not exist.
 */
final readonly class ListPersonViolations
{
    /**
     * @param  Violations  $violations  The violations.
     * @param  ViolationAuthorization  $authorization  What a limited caller reaches.
     * @param  Authorizer  $permissions  Whether the caller reaches the person as their own or a guardian.
     * @param  ViolationResources  $resources  Each row.
     */
    public function __construct(
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private Authorizer $permissions,
        private ViolationResources $resources,
    ) {}

    /**
     * One page of the person's violations.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<Violation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give, or the
     *                                 missing permission for a person whose violations the caller reaches none of.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $caller = Caller::of($request);
        $areaKeys = $this->authorization->areaKeys($caller, Permission::MembersViolationView);
        $toldOnly = false;
        if ($areaKeys !== null && $this->permissions->checkRecord($caller, Permission::MembersViolationMineView, $personId) === true) {
            [$areaKeys, $toldOnly] = [null, true];
        }
        if ($areaKeys === []) {
            return RecordPermissions::notPermitted($request, Permission::MembersViolationView);
        }
        $page = $this->violations->pageOfPerson($personId, $request->page(), $toldOnly, $areaKeys);
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->of($page->items));
    }
}
