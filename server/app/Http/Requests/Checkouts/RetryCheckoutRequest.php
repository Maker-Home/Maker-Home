<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of trying a declined checkout again (PAY-2, SEC-12): its secret, and the answer
 * to the checkout guard's challenge where one is asked.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE'])]
#[Describes('The secret the checkout was started with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The answer to the challenge checkoutState gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
final class RetryCheckoutRequest extends ApiRequest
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
            'challengeAnswer' => ['sometimes', 'string', 'max:'.StartCheckoutRequest::CHALLENGE_MAX_LENGTH],
        ];
    }

    /** The checkout's secret. */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /** The answer to the guard's challenge; null where none is sent. */
    public function challengeAnswer(): ?string
    {
        $value = $this->validated('challengeAnswer');

        return is_string($value) ? $value : null;
    }
}
