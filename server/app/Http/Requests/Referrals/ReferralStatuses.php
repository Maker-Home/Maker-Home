<?php

declare(strict_types=1);

namespace App\Http\Requests\Referrals;

use App\Enums\Referrals\ReferralStatus;

/**
 * The filter of a list of referrals by where each stands now (docs/design.md REF-4): one or more statuses,
 * with a comma between.
 */
trait ReferralStatuses
{
    /**
     * The rules of the field `status`.
     *
     * @return array<string, list<string>>
     */
    protected function statusRules(): array
    {
        $status = '(?:'.implode('|', array_map(static fn (ReferralStatus $status): string => $status->value, ReferralStatus::cases())).')';

        return ['status' => ['sometimes', 'string', 'max:64', 'regex:/^'.$status.'(?:,'.$status.')*$/']];
    }

    /**
     * The statuses asked for, each once, in the enum's order; none for every referral.
     *
     * @return list<ReferralStatus>
     */
    public function statuses(): array
    {
        $value = $this->validated('status');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(ReferralStatus::cases(), static fn (ReferralStatus $status): bool => in_array($status->value, $named, true)));
    }
}
