<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\People\PersonRecords;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Who calls a purchase's operations (docs/design.md PAY-2, SEC-12): the reauthentication of a purchase's secret, the
 * person calling, and whether the caller is the buyer signed in and buying for themselves. A wrong secret
 * is counted as a refused credential against the caller's address, and answered exactly as a purchase that
 * does not exist.
 */
final readonly class PurchaseCallers
{
    /**
     * @param  Purchases  $purchases  The secret's check.
     * @param  PersonRecords  $people  The person calling.
     * @param  RefusedCredentialLimit  $refused  Counts a wrong secret.
     */
    public function __construct(
        private Purchases $purchases,
        private PersonRecords $people,
        private RefusedCredentialLimit $refused,
    ) {}

    /**
     * Whether a call holds a purchase's secret: true, or the refusal `notFound`, as for a purchase that does
     * not exist, once the wrong secret is counted; `overLimit` once the caller's address is past its number
     * of refused credentials.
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
        $over = $this->refused->refusedCredential(AddressFacts::of($request)->callerAddress());

        return $over === null ? StandardRefusals::notFound() : StandardRefusals::overLimit();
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
     * The caller's address, as the rate limits count it: canonical, an IPv6 address by its /64, so every
     * count of a purchase's by address counts one caller once.
     *
     * @param  Request  $request  The call.
     */
    public function addressOf(Request $request): string
    {
        return SourceLimiter::countedAs(trim(AddressFacts::of($request)->callerAddress()));
    }
}
