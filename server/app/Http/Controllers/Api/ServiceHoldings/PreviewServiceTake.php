<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceHoldings;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\ServiceHoldings\TakeServiceRequest;
use App\Http\Resources\ServiceHoldings\ServiceHoldingPreview;
use App\Models\People\Person;
use App\Services\Services\ServiceHoldings;
use App\Services\Services\Services;
use App\Support\Refusal;

/**
 * Ask what taking an extra service now would charge a person (docs/design.md SVC-2, SVC-3, PAY-33,
 * PAY-70): the days up to the day before the next billing day, priced by the price quote, and how many
 * units are free. Nothing is written, nothing is held and nothing is charged.
 */
final readonly class PreviewServiceTake
{
    /**
     * @param  Services  $services  The term.
     * @param  ServiceHoldings  $holdings  The price of a take.
     */
    public function __construct(
        private Services $services,
        private ServiceHoldings $holdings,
    ) {}

    /**
     * The price.
     *
     * @param  TakeServiceRequest  $request  The term.
     * @param  Person  $personId  The person who would hold it.
     * @return ServiceHoldingPreview|Refusal A refusal: `unknownReference` naming `serviceTermId` for a term
     *                                       or a service not offered, or one only admins give;
     *                                       `notInGoodStanding` for a person not in good standing; what the
     *                                       price quote refuses.
     */
    public function __invoke(TakeServiceRequest $request, Person $personId): ServiceHoldingPreview|Refusal
    {
        $found = $this->services->findTerm($request->serviceTermId());
        if ($found === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That service is not offered on that term.', 'serviceTermId names no term.', ['serviceTermId' => 'No such term.']);
        }
        $price = $this->holdings->price($personId, $found[0], false);

        return $price instanceof Refusal ? $price : ServiceHoldingPreview::of($price);
    }
}
