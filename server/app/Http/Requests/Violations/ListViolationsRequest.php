<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;

/**
 * The input of listing the violations (docs/design.md VIO-10, ADM-1): the filters, each optional, as
 * {@see ViolationListFields} reads them, and the page.
 */
#[Describes('Only the violations of this person.', field: 'personId')]
#[Describes('Only the violations of this type.', field: 'violationTypeId')]
#[Describes('Only violations that stand one of these ways now, by their values with a comma between, as `counting,withdrawn`.', field: 'status')]
#[Describes('Only the violations of people whose points are at or over the suspension threshold now. A caller whose holding is limited to an area is given none by it, since a tally reads every violation of the person.', field: 'atThreshold')]
#[Describes('Only violations that happened at or after this time.', field: 'occurredFrom')]
#[Describes('Only violations that happened before this time.', field: 'occurredBefore')]
#[Describes('Only the violations that name this area as where they happened.', field: 'areaId')]
#[Describes('Only the violations that name this tool as where they happened.', field: 'toolId')]
#[Filter('personId')]
#[Filter('violationTypeId', reads: 'violationType')]
#[Filter('status')]
#[Filter('atThreshold', shownWith: new ShownWith(Permission::MembersViolationView))]
#[Filter('occurredFrom', reads: 'occurredAt')]
#[Filter('occurredBefore', reads: 'occurredAt')]
#[Filter('areaId', reads: 'area')]
#[Filter('toolId', reads: 'tool')]
final class ListViolationsRequest extends ApiRequest
{
    use PagedRequest;
    use ViolationListFields;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
