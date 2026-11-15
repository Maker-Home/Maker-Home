<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of reading a checkout (decision 24 of the plan): its secret, in the query, since a read has no
 * body and the path names only the checkout. The web server's log writes the path and never the query
 * (LOG-3).
 */
#[Describes('The secret the checkout was started with, which is its credential: its id alone is none.', field: 'secret')]
final class ReadCheckoutRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.CompleteCheckoutRequest::SECRET_MAX_LENGTH],
        ];
    }

    /**
     * The checkout's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }
}
