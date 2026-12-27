<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Charges;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Payments\PaymentsChargeLine;
use App\Models\Payments\Charge;
use App\Services\Payments\ChargeLinesInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what a charge pays (PAY-16), in order: each invoice line and the amount of it the charge pays. The charge's
 * read gives the first page as an include, and an admin's page of the charge goes on from its cursor.
 */
final readonly class ListChargeLines
{
    /**
     * @param  ChargeLinesInclude  $lines  The lines, paged as the charge's include pages them.
     */
    public function __construct(private ChargeLinesInclude $lines) {}

    /**
     * One page of the lines.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Charge  $chargeId  The charge the path named.
     * @return Page<PaymentsChargeLine>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Charge $chargeId): Page|Refusal
    {
        return $this->lines->page($chargeId, $request->page());
    }
}
