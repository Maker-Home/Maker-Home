<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Http\Requests\RecurringItems\PreviewItemAssignmentRequest;
use App\Http\Resources\RecurringItems\RecurringItemPreview;
use App\Models\People\Person;
use App\Services\Items\ItemAssignments;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Refusal;

/**
 * Ask what assigning an extra item to a person now would charge (docs/design.md SVC-2, SVC-3, PAY-16,
 * PAY-32): the days up to the day before the next billing day, priced by the price quote, the credit of the
 * person who pays that comes off, what their saved method would be charged, and how many units are free;
 * nothing for one given without charge. It finds the person and the price, and asks the caller what the
 * assignment asks, by the assignment's own path, so it refuses what the assignment would refuse and prices
 * what the assignment would charge. Nothing is written, nothing is held and nothing is charged.
 */
final readonly class PreviewItemAssignment
{
    /**
     * @param  ItemAssignments  $assignments  The person, the term and the price, as the assignment finds them.
     */
    public function __construct(
        private ItemAssignments $assignments,
    ) {}

    /**
     * The price.
     *
     * @param  PreviewItemAssignmentRequest  $request  The person, the term, and whether it would be given without charge.
     * @return RecurringItemPreview|Refusal A refusal: `unknownReference`, with `fields`, for a person not on
     *                                      file or whom the caller may not be given, a term not on file, or a
     *                                      price not offered, a donation's or one paid once; `permissionMissing`
     *                                      where the caller may not charge every record where it would charge,
     *                                      or for one given without charge, waive an amount; what the price
     *                                      quote refuses.
     */
    public function __invoke(PreviewItemAssignmentRequest $request): RecurringItemPreview|Refusal
    {
        $priced = $this->assignments->price(Caller::of($request), InputRecords::of($request)->one('personId', Person::class), $request->itemPriceId(), $request->withoutCharge());

        return $priced instanceof Refusal ? $priced : RecurringItemPreview::of($priced[2], $request->withoutCharge());
    }
}
