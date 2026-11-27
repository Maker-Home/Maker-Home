<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of changing the pricing level of a registration (docs/design.md EVT-44): the level it changes
 * to, by its id.
 */
#[Describes('The pricing level the registration changes to, by its id: one the event offers, not the one it holds, and not sold out. A level the event does not offer is refused with unknownReference.', field: 'pricingLevelId')]
#[Example(['pricingLevelId' => 'Kt3Lw8NzVb6QxR2mHc9JdF'])]
final class ChangeRegistrationPricingLevelRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pricingLevelId' => ['required', 'string', 'regex:/^[A-Za-z0-9]{22}$/'],
        ];
    }

    /**
     * The level it changes to.
     */
    public function pricingLevelId(): string
    {
        return (string) $this->validated('pricingLevelId');
    }
}
