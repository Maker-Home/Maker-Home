<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\RecurringItems\PreviewItemTakeRequest;
use App\Http\Resources\RecurringItems\RecurringItemPreview;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\RecurringItems;
use App\Support\Refusal;

/**
 * Ask what taking an item now would charge a person (docs/design.md SVC-2, SVC-3, PAY-18, PAY-33,
 * PAY-70): the days up to the day before the next billing day, or a donation's whole first term, priced by
 * the price quote, or for a price paid once no days and its one line, and how many units are free. Nothing
 * is written, nothing is held and nothing is charged.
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
     * @param  PreviewItemTakeRequest  $request  The term.
     * @param  Person  $personId  The person who would hold it.
     * @return RecurringItemPreview|Refusal A refusal: `unknownReference` naming `itemPriceId` for a price
     *                                      or an item not offered, or one only admins give; `invalidArgument`
     *                                      naming `amount` for an amount missing or given against the price;
     *                                      `notInGoodStanding` for a person not in good standing; what the
     *                                      price quote refuses.
     */
    public function __invoke(PreviewItemTakeRequest $request, Person $personId): RecurringItemPreview|Refusal
    {
        $found = $this->items->findTerm($request->itemPriceId());
        if ($found === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That item is not offered at that price.', 'itemPriceId names no price.', ['itemPriceId' => 'No such price.']);
        }
        $price = $this->holdings->price($personId, $found[0], false, $request->amount());

        return $price instanceof Refusal ? $price : RecurringItemPreview::of($price);
    }
}
