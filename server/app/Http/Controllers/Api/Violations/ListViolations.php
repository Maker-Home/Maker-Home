<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Violations\ListViolationsRequest;
use App\Http\Resources\Violations\Violation;
use App\Services\Violations\ViolationAuthorization;
use App\Services\Violations\ViolationResources;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the violations (docs/design.md VIO-10, VIO-9, ADM-1), the newest that happened first: the Violations list
 * under People draws it, with its filters and built-in views. A caller who reads violations for every record is
 * given every one; a steward whose holding is limited to an area, those whose place is under it, and none that
 * names no place. It reads personal data (PRM-12). Read from the one query a violation's place in it is read
 * from too ({@see Violations::neighbors()}).
 */
final readonly class ListViolations
{
    /**
     * @param  Violations  $violations  The violations.
     * @param  ViolationAuthorization  $authorization  What a limited caller reaches.
     * @param  ViolationResources  $resources  Each row.
     */
    public function __construct(
        private Violations $violations,
        private ViolationAuthorization $authorization,
        private ViolationResources $resources,
    ) {}

    /**
     * One page of the violations.
     *
     * @param  ListViolationsRequest  $request  The filters and the page.
     * @return Page<Violation>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListViolationsRequest $request): Page|Refusal
    {
        $filters = $this->violations->filters($request->idOf('personId'), $request->idOf('violationTypeId'), $request->statuses(), $request->atThreshold(), $request->momentOf('occurredFrom'), $request->momentOf('occurredBefore'), $request->idOf('areaId'), $request->idOf('toolId'));
        $page = $this->violations->page($filters, $this->authorization->areaKeys(Caller::of($request), Permission::MembersViolationView), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->of($page->items));
    }
}
