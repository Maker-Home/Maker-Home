<?php

declare(strict_types=1);

namespace App\Http\Requests\Charges;

use App\Enums\Payments\PaymentsChargeState;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which charges the list of them keeps (docs/design.md ADM-1, PAY-16): the states
 * and whether stuck, each optional, as the list and a charge's place in it both read them.
 */
trait ChargeListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (PaymentsChargeState $state): string => $state->value, PaymentsChargeState::cases())).')';

        return [
            'state' => ['sometimes', 'string', 'max:128', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'stuck' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The states asked for, each once, in the order of the states; none for every state.
     *
     * @return list<PaymentsChargeState>
     */
    public function states(): array
    {
        $states = $this->validated('state');
        if (! is_string($states)) {
            return [];
        }
        $named = explode(',', $states);

        return array_values(array_filter(PaymentsChargeState::cases(), static fn (PaymentsChargeState $state): bool => in_array($state->value, $named, true)));
    }

    /**
     * Whether only charges stuck, or only those not; null for both.
     */
    public function stuck(): ?bool
    {
        return $this->has('stuck') ? $this->boolean('stuck') : null;
    }
}
