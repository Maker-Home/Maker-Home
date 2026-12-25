<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\InstructorPay\PersonPaymentDue;
use App\Services\InstructorPay\PersonPaymentResources;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what each instructor is owed and not paid yet (INS-5, INS-6): for each instructor with an
 * approved line on no payment that stands whose amount is not nothing, one item for each currency, with
 * those lines in full and their total, and whether a payment can be recorded for it, which it can only
 * where the total is above nothing. By the instructor's name, then the currency, read in a fixed number of
 * statements, held whole and paged by the shared pager. Given to a role that sees money.
 */
final readonly class ListPersonPaymentsDue
{
    /**
     * @param  PersonPaymentResources  $resources  What is owed.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private PersonPaymentResources $resources,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the items.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<PersonPaymentDue>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        return $this->pager->slice($this->resources->due(), $request->page(), static fn (PersonPaymentDue $due): string => $due->person->id->value.':'.$due->amount->currency, boundTo: 'personPaymentsDue');
    }
}
