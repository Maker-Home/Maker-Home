<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentChargeRequest;
use App\Contracts\Capabilities\PaymentCheckout;
use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Contracts\Capabilities\PaymentCheckoutResult;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\PaymentRefundRequest;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A payment plugin whose every call is made inside a transaction of the database, as the core makes
 * each in a request's or a job's own: so a plugin whose memory keeps a value only once the transaction
 * has ended is tried as it runs in production, and one that reads back what it has just kept is caught.
 */
final readonly class TransactionalPaymentPlugin implements PaymentInterface
{
    /**
     * @param  PaymentInterface  $inner  The plugin.
     * @param  ConnectionInterface  $connection  The database whose transaction each call is made in.
     */
    public function __construct(
        private PaymentInterface $inner,
        private ConnectionInterface $connection,
    ) {}

    /**
     * Its own test, in a transaction.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        /** @var SelfTestOutcome|Refusal */
        return $this->connection->transaction(fn (): SelfTestOutcome|Refusal => $this->inner->selfTest());
    }

    /**
     * Begin a checkout, in a transaction.
     *
     * @param  PaymentCheckoutRequest  $request  What it is for.
     */
    #[\Override]
    public function createCheckout(PaymentCheckoutRequest $request): PaymentCheckout|Refusal
    {
        /** @var PaymentCheckout|Refusal */
        return $this->connection->transaction(fn (): PaymentCheckout|Refusal => $this->inner->createCheckout($request));
    }

    /**
     * Complete a checkout, in a transaction.
     *
     * @param  PaymentCheckoutCompletion  $completion  The checkout and the payer's entry.
     */
    #[\Override]
    public function completeCheckout(PaymentCheckoutCompletion $completion): PaymentCheckoutResult|Refusal
    {
        /** @var PaymentCheckoutResult|Refusal */
        return $this->connection->transaction(fn (): PaymentCheckoutResult|Refusal => $this->inner->completeCheckout($completion));
    }

    /**
     * Charge a saved method, in a transaction.
     *
     * @param  PaymentChargeRequest  $request  The charge.
     */
    #[\Override]
    public function chargePaymentMethod(PaymentChargeRequest $request): PaymentCharge|Refusal
    {
        /** @var PaymentCharge|Refusal */
        return $this->connection->transaction(fn (): PaymentCharge|Refusal => $this->inner->chargePaymentMethod($request));
    }

    /**
     * Give back a charge, in a transaction.
     *
     * @param  PaymentRefundRequest  $request  The refund.
     */
    #[\Override]
    public function refund(PaymentRefundRequest $request): PaymentRefund|Refusal
    {
        /** @var PaymentRefund|Refusal */
        return $this->connection->transaction(fn (): PaymentRefund|Refusal => $this->inner->refund($request));
    }

    /**
     * Remove a saved method, in a transaction.
     *
     * @param  string  $token  The token.
     */
    #[\Override]
    public function deletePaymentMethod(#[\SensitiveParameter] string $token): true|Refusal
    {
        /** @var true|Refusal */
        return $this->connection->transaction(fn (): true|Refusal => $this->inner->deletePaymentMethod($token));
    }

    /**
     * Read a charge, in a transaction.
     *
     * @param  string  $referenceId  The system's own id for the charge.
     */
    #[\Override]
    public function getCharge(string $referenceId): PaymentCharge|Refusal|null
    {
        /** @var PaymentCharge|Refusal|null */
        return $this->connection->transaction(fn (): PaymentCharge|Refusal|null => $this->inner->getCharge($referenceId));
    }
}
