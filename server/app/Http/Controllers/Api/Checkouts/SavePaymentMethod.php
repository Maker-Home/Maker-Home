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
 * Start a checkout that saves a payment method for a person who has none, and charges nothing
 * (docs/design.md PAY-9, PAY-46): saving where none is saved asks for no reauthentication. The answer is how the
 * checkout is shown and its secret, given this once; completing it saves the method, which a worker
 * carries out at the plugin. A person with a saved method is refused `methodAlreadySaved`, and replaces
 * it with replacePaymentMethod. It is refused without an `Idempotency-Key`.
 */
final readonly class SavePaymentMethod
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
     * @return CheckoutsStarted|Refusal A refusal with code `methodAlreadySaved` for a person with a saved
     *                                  method; `pluginNotOffered` for a plugin not on offer or that saves no
     *                                  method; and each refusal of beginning a checkout.
     */
    public function __invoke(SaveMethodCheckoutRequest $request, Person $personId): CheckoutsStarted|Refusal
    {
        $started = $this->checkouts->start($request, $personId, CheckoutMethodSaving::Save);

        return $started instanceof Refusal ? $started : CheckoutsStarted::of($started);
    }
}
