<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who calls a purchase's operations (docs/design.md PAY-2, SEC-12): the reauthentication of a purchase's secret, the
 * person calling, and whether the caller is the buyer signed in and buying for themselves. A wrong secret
 * is written as a refused credential against the caller's address, and answered exactly as a purchase that
 * does not exist; the rate limit step counts that answer once, as a failure of the operation's class.
 */
final readonly class PurchaseCallers
{
    /**
     * @param  Purchases  $purchases  The secret's check.
     * @param  PersonRepository  $people  The person calling.
     * @param  FailureLimit  $failures  Records a wrong secret.
     */
    public function __construct(
        private Purchases $purchases,
        private PersonRepository $people,
        private FailureLimit $failures,
    ) {}

    /**
     * Whether a call holds a purchase's secret: true, or the refusal `notFound`, as for a purchase that does
     * not exist, once the wrong secret is recorded.
     *
     * @param  Request  $request  The call.
     * @param  Purchase  $purchase  The purchase its path names.
     * @param  string  $secret  The secret sent.
     */
    public function proven(Request $request, Purchase $purchase, #[\SensitiveParameter] string $secret): true|Refusal
    {
        if ($this->purchases->holdsSecret($purchase, $secret)) {
            return true;
        }
        $this->failures->recordRefusedCredential(AddressDetails::of($request)->callerAddress());

        return StandardRefusals::notFound();
    }

    /**
     * The person calling; null for a caller with no person.
     *
     * @param  Request  $request  The call.
     */
    public function personOf(Request $request): ?Person
    {
        $caller = Caller::of($request);

        return $caller->personId === null ? null : $this->people->find($caller->personId->value);
    }

    /**
     * Whether the caller is the buyer of a purchase, signed in, buying for themselves: a hand-over's token
     * or an admin who started it is not.
     *
     * @param  Request  $request  The call.
     * @param  Purchase  $purchase  The purchase.
     */
    public function isBuyerSignedIn(Request $request, Purchase $purchase): bool
    {
        if ($purchase->buyer_person_id === null || $purchase->started_by_person_id !== $purchase->buyer_person_id) {
            return false;
        }
        $signedIn = Caller::of($request)->signedInPersonId()?->value;
        $buyer = $signedIn === null ? null : $this->people->find($signedIn);

        return $buyer !== null && $buyer->id === $purchase->buyer_person_id;
    }

    /**
     * Whether the caller is somebody, never asked a challenge before a checkout ({@see Caller::isSomebody()}).
     *
     * @param  Request  $request  The call.
     */
    public function isSomebody(Request $request): bool
    {
        return Caller::of($request)->isSomebody(AddressDetails::of($request));
    }

    /**
     * The caller's address, as the rate limits count it: canonical, an IPv6 address by its /64, so every
     * count of a purchase's by address counts one caller once.
     *
     * @param  Request  $request  The call.
     */
    public function addressOf(Request $request): string
    {
        return SourceLimiter::countedAs(trim(AddressDetails::of($request)->callerAddress()));
    }
}
