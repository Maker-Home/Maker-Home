<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\InstructorPay\PersonPaymentList;
use App\Models\People\Person;
use App\Services\InstructorPay\PersonPaymentReader;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Support\Refusal;

/**
 * List the payments made to one instructor (docs/design.md INS-6): each, the newest day paid first, voided
 * ones among them, with the lines it covers. A person reads their own; a role that sees money reads
 * anyone's. A person the caller may not be given is refused exactly as an id that names nobody is refused
 * them (SEC-10, R129).
 */
final readonly class ListPersonPersonPayments
{
    /**
     * @param  PersonPaymentReader  $reader  The payments.
     * @param  PersonPaymentResources  $resources  The answer for each.
     */
    public function __construct(
        private PersonPaymentReader $reader,
        private PersonPaymentResources $resources,
    ) {}

    /**
     * One page of the person's payments.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return PersonPaymentList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): PersonPaymentList|Refusal
    {
        $page = $this->reader->page($personId->public_id, null, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PersonPaymentList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
