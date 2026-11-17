<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of assigning a held payment (docs/design.md PAY-55): the membership it was for.
 */
#[Describes('The membership the payment was for, one in force and billed here. Its subscription pays for it from now on.', field: 'membershipId')]
#[Example(['membershipId' => 'Mb7mZx2NvR9tLb4WpY8sHd'])]
final class AssignHeldPaymentRequest extends ApiRequest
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
