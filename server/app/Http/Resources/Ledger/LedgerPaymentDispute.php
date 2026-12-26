<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Integrations\PaymentDisputeState;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The dispute of a payment's charge, as the payment names it (PAY-11): its id, which its
 * own read takes, and where it stands now.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'opened'])]
final readonly class LedgerPaymentDispute
{
    /**
     * @param  PublicId  $id  The dispute's id.
     * @param  PaymentDisputeState  $state  Where it stands now, as the payment company's newest report of it says.
     */
    public function __construct(
        public PublicId $id,
        public PaymentDisputeState $state,
    ) {}
}
