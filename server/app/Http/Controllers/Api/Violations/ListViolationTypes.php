<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Violations;

use App\Http\Requests\Violations\ListViolationTypesRequest;
use App\Http\Resources\Violations\ViolationType;
use App\Services\Violations\ViolationTypes;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the violation types (docs/design.md VIO-1): by name, those offered, or the retired ones alone where
 * asked. The Violation types page reads it, and so does the form that records a violation, which offers only
 * those offered.
 */
final readonly class ListViolationTypes
{
    /**
     * @param  ViolationTypes  $types  The types.
     */
    public function __construct(private ViolationTypes $types) {}

    /**
     * One page of the types.
     *
     * @param  ListViolationTypesRequest  $request  The filter and the page.
     * @return Page<ViolationType>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListViolationTypesRequest $request): Page|Refusal
    {
        $page = $this->types->page($request->retired(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(ViolationType::of(...), $page->items));
    }
}
