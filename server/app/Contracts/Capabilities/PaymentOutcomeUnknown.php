<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * The answer of a call that acts at a payment company when the provider was asked and its answer cannot
 * be used (docs/design.md PAY-16, INT-11): it threw, it went past its time limit with no answer the
 * contract allows, or it answered nonsense. Money may have moved, so this is a state of its own and never
 * a refusal: a refusal says nothing was done, and is answered only by a provider, for a call it did not
 * carry out, or by the guarded wrapper, before the provider was asked. The guarded wrapper answers this;
 * a provider never does.
 *
 * A charge or a refund that comes back so stays as it was sent, and is settled only by reading it at the
 * provider by the system's own id, or by asking again with the same key; a removed method, a hold, a
 * capture, a release and an ended subscription are asked again the same way. The fault is recorded
 * against the provider.
 */
final readonly class PaymentOutcomeUnknown
{
    /**
     * @param  string  $action  What the provider was asked to do, as `paymentProvider.<call>`.
     */
    public function __construct(public string $action) {}
}
