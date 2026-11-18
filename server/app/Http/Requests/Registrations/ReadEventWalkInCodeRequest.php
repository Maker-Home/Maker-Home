<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading an event walk-in code: its secret, in the query (docs/design.md EVT-40).
 */
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none.', field: 'secret')]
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
        ];
    }

    /**
     * The code's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
