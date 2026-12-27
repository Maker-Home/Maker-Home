<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Support\Api\InputIdNames;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which orders to give money back the list of them keeps (ADM-1,
 * PAY-10, PAY-16): the states, whether stuck and the payment, each optional, as the list and an order's place in it
 * both read them.
 */
trait RefundOrderListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (PaymentReportsRefundState $state): string => $state->value, PaymentReportsRefundState::cases())).')';

        return [
            'state' => ['sometimes', 'string', 'max:256', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'stuck' => ['sometimes', new QueryBoolean],
            'paymentId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * The states asked for, each once, in the order of the states; none for every state.
     *
     * @return list<PaymentReportsRefundState>
     */
    public function states(): array
    {
        $states = $this->validated('state');
        if (! is_string($states)) {
            return [];
        }
        $named = explode(',', $states);

        return array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => in_array($state->value, $named, true)));
    }

    /** The public id of the payment the orders are kept to; null for every payment. */
    public function paymentId(): ?string
    {
        $id = $this->validated('paymentId');

        return is_string($id) ? $id : null;
    }

    /** Whether only refunds stuck, or only those not; null for both. */
    public function stuck(): ?bool
    {
        return $this->has('stuck') ? $this->boolean('stuck') : null;
    }
}
