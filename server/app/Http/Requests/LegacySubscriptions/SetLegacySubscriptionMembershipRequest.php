<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of linking a legacy subscription to another membership (docs/design.md PAY-53, PAY-55): the
 * membership.
 */
#[Describes('The membership it pays for from now on, one in force.', field: 'membershipId')]
#[Example(['membershipId' => 'Mb7mZx2NvR9tLb4WpY8sHd'])]
final class SetLegacySubscriptionMembershipRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['membershipId' => ['required', 'string', LedgerFields::ID_PATTERN]];
    }

    /**
     * The membership's public id.
     */
    public function membershipId(): string
    {
        return (string) $this->validated('membershipId');
    }
}
