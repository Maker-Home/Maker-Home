<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsCheckout;
use App\ApiClient\PaymentsCharge;
use App\ApiClient\Refusal;
use App\Contracts\Pause;

/**
 * The wait for a payment to settle before the page says what came of it (docs/design.md D222, PAY-16,
 * PAY-24). A worker carries the charge out after the request that ordered it, so the page reads it again a
 * few times, a moment apart, and shows the result the first time it is settled. Where it is still not
 * settled after those reads, the page says so with a link that checks again, which public/assets/checkAgain.js
 * follows by itself. A read never charges anything.
 */
final readonly class CheckoutWait
{
    /** How many times one page reads a payment before it says it is still waiting. */
    public const int READS = 8;

    /** How long it pauses between two reads, in milliseconds. */
    public const int PAUSE_MILLISECONDS = 500;

    /**
     * @param  Pause  $pause  The pause between two reads.
     */
    public function __construct(private Pause $pause) {}

    /**
     * Read a checkout until it is settled, or until the reads are used up.
     *
     * @param  ApiClient  $api  The API.
     * @param  KeptCheckout  $kept  The checkout, with its secret.
     * @return CheckoutsCheckout|Refusal The checkout as last read; the refusal of a read, which ends the wait.
     */
    public function checkout(ApiClient $api, KeptCheckout $kept): CheckoutsCheckout|Refusal
    {
        $read = $api->readCheckout($kept->id, $kept->secret);
        for ($count = 1; $count < self::READS && $read instanceof CheckoutsCheckout && CheckoutWords::waiting($read); $count++) {
            $this->pause->for(self::PAUSE_MILLISECONDS);
            $read = $api->readCheckout($kept->id, $kept->secret);
        }

        return $read;
    }

    /**
     * Read a charge to a saved method until it is settled, or until the reads are used up.
     *
     * @param  ApiClient  $api  The API.
     * @param  string  $chargeId  The charge's id.
     * @return PaymentsCharge|Refusal The charge as last read; the refusal of a read, which ends the wait.
     */
    public function charge(ApiClient $api, string $chargeId): PaymentsCharge|Refusal
    {
        $read = $api->readCharge($chargeId);
        for ($count = 1; $count < self::READS && $read instanceof PaymentsCharge && CheckoutWords::chargeWaiting($read->state); $count++) {
            $this->pause->for(self::PAUSE_MILLISECONDS);
            $read = $api->readCharge($chargeId);
        }

        return $read;
    }
}
