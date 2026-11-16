<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Checkouts;

use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Http\Requests\Checkouts\SaveMethodCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsStarted;
use App\Models\People\Person;
use App\Services\Checkouts\MethodCheckouts;
use App\Support\Refusal;

/**
 * Start a checkout that replaces a person's saved payment method in one step, and charges nothing
 * (docs/design.md PAY-9, PAY-46, PAY-47): the new method is saved, and the old one is ended with its
 * removal at its own payment company ordered, once the checkout is completed. Replacing a method asks a
 * standing reauthentication; under a pay link's token the method entered at the checkout of what is overdue
 * replaces it with none (startCheckout, D130). With none saved it saves the new one. It is refused without
 * an `Idempotency-Key`.
 */
final readonly class ReplacePaymentMethod
{
    /**
     * @param  MethodCheckouts  $checkouts  Starts it.
     */
    public function __construct(private MethodCheckouts $checkouts) {}

    /**
     * Start it.
     *
     * @param  SaveMethodCheckoutRequest  $request  The plugin, and a redirect's addresses.
     * @param  Person  $personId  The person the path named, whose method it is.
     * @return CheckoutsStarted|Refusal A refusal with code `pluginNotOffered` for a plugin not on offer or
     *                                  that saves no method; and each refusal of beginning a checkout.
     */
    public function __invoke(SaveMethodCheckoutRequest $request, Person $personId): CheckoutsStarted|Refusal
    {
        $started = $this->checkouts->start($request, $personId, CheckoutMethodSaving::Replace);

        return $started instanceof Refusal ? $started : CheckoutsStarted::of($started);
    }
}
