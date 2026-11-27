<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading an event walk-in code: its secret, in the query, and the pricing level its price is
 * for (docs/design.md EVT-40, EVT-43).
 */
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none.', field: 'secret')]
#[Describes('The pricing level whose seat the price is for, by its id, where the event offers several (EVT-43). Left out, the price is for its first level offered. An id that is not one of the event\'s levels offered is the same as one left out.', field: 'pricingLevelId')]
final class ReadEventWalkInCodeRequest extends ApiRequest
{
    /** The most characters a secret has. */
    public const int SECRET_MAX_LENGTH = 200;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.self::SECRET_MAX_LENGTH],
            'pricingLevelId' => ['sometimes', 'string', 'max:64'],
        ];
    }

    /**
     * The pricing level the price is for; null for the event's first offered.
     */
    public function pricingLevelId(): ?string
    {
        $id = $this->validated('pricingLevelId');

        return is_string($id) ? $id : null;
    }

    /**
     * The code's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
