<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading a signature request: a code's secret, in the query (docs/design.md AGR-6). A caller
 * with the emailed link's token, or who reads the session's roster, sends none.
 */
#[Describes('The secret the code was made with, which with its id is the credential: its id alone is none. Left out by a caller whose token the emailed link was exchanged for, and by one who reads the session\'s roster.', field: 'secret')]
final class ReadSignatureRequestRequest extends ApiRequest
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
            'secret' => ['sometimes', 'string', 'min:1', 'max:'.self::SECRET_MAX_LENGTH],
        ];
    }

    /**
     * The code's secret; null where none was sent.
     */
    public function secret(): ?string
    {
        $secret = $this->validated('secret');

        return is_string($secret) ? $secret : null;
    }
}
