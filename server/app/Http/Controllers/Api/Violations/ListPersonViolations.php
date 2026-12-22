<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Violations\Violation;
use App\Models\People\Person;
use App\Services\Permissions\RecordPermissions;
use App\Services\Violations\PersonViolationsInclude;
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
     * @param  PersonViolationsInclude  $include  The page, built as the include of the person's read builds it.
     */
    public function __construct(private PersonViolationsInclude $include) {}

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
        $page = $this->include->page($personId, $request->page(), Caller::of($request));
        if ($page instanceof Refusal && $page->code === RefusalCode::PermissionMissing) {
            return RecordPermissions::notPermitted($request, Permission::MembersViolationView);
        }

        return $page;
    }
}
