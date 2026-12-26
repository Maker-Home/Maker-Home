<?php

declare(strict_types=1);

namespace App\Http\Requests\Referrals;

use App\Enums\Referrals\ReferralState;

/**
 * The filter of a list of referrals by where each stands now (REF-4): one or more statuses,
 * with a comma between.
 */
trait ReferralStatuses
{
    /**
     * The rules of the field `state`.
     *
     * @return array<string, list<string>>
     */
    protected function stateRules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (ReferralState $status): string => $status->value, ReferralState::cases())).')';

        return ['state' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/']];
    }

    /**
     * The statuses asked for, each once, in the enum's order; none for every referral.
     *
     * @return list<ReferralState>
     */
    public function states(): array
    {
        $value = $this->validated('state');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(ReferralState::cases(), static fn (ReferralState $status): bool => in_array($status->value, $named, true)));
    }
}
