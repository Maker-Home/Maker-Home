<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\RecurringItems\TakeItemRequest;
use App\Http\Resources\RecurringItems\RecurringItemPreview;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\RecurringItems;
use App\Support\Refusal;

/**
 * Ask what taking an extra item now would charge a person (docs/design.md SVC-2, SVC-3, PAY-33,
 * PAY-70): the days up to the day before the next billing day, priced by the price quote, and how many
 * units are free. Nothing is written, nothing is held and nothing is charged.
 */
final readonly class PreviewItemTake
{
    /**
     * @param  Items  $items  The term.
     * @param  RecurringItems  $holdings  The price of a take.
     */
    public function __construct(
        private Items $items,
        private RecurringItems $holdings,
    ) {}

    /**
     * The price.
     *
     * @param  TakeItemRequest  $request  The term.
     * @param  Person  $personId  The person who would hold it.
     * @return RecurringItemPreview|Refusal A refusal: `unknownReference` naming `itemPriceId` for a term
     *                                      or an item not offered, or one only admins give;
     *                                      `notInGoodStanding` for a person not in good standing; what the
     *                                      price quote refuses.
     */
    public function __invoke(TakeItemRequest $request, Person $personId): RecurringItemPreview|Refusal
    {
        $found = $this->items->findTerm($request->itemPriceId());
        if ($found === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That service is not offered on that term.', 'itemPriceId names no term.', ['itemPriceId' => 'No such term.']);
        }
        $price = $this->holdings->price($personId, $found[0], false);

        return $price instanceof Refusal ? $price : RecurringItemPreview::of($price);
    }
}
