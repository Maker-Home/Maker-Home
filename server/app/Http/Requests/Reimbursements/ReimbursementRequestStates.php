<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Enums\Reimbursements\ReimbursementRequestState;

/**
 * The filter of a list of reimbursement requests by where each stands (docs/design.md PAY-76, PAY-78): one or
 * more states, with a comma between.
 */
trait ReimbursementRequestStates
{
    /**
     * The rules of the field `state`.
     *
     * @return array<string, list<string>>
     */
    protected function stateRules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (ReimbursementRequestState $state): string => $state->value, ReimbursementRequestState::cases())).')';

        return ['state' => ['sometimes', 'string', 'max:64', 'regex:/^'.$state.'(?:,'.$state.')*$/']];
    }

    /**
     * The states asked for, each once, in the enum's order; none for every request.
     *
     * @return list<ReimbursementRequestState>
     */
    public function states(): array
    {
        $value = $this->validated('state');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(ReimbursementRequestState::cases(), static fn (ReimbursementRequestState $state): bool => in_array($state->value, $named, true)));
    }
}
