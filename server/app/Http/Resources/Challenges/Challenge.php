<?php

declare(strict_types=1);

namespace App\Http\Resources\Challenges;

/**
 * A challenge to draw on a public form before it is sent (docs/design.md SEC-15): a checkout's, or a step
 * of signing in.
 */
final readonly class Challenge
{
    /**
     * @param  string  $challengeId  The challenge's id. The form is sent with the answer
     *                               `<challengeId>.<response>`: this id, a full stop, and the response
     *                               the challenge gave on the page. The id holds no full stop.
     * @param  array<string, string>  $parameters  What the page needs to show the challenge, by the
     *                                             names of the service behind it.
     */
    public function __construct(
        public string $challengeId,
        public array $parameters,
    ) {}
}
