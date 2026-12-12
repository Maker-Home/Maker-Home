<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\People\PersonRepository;
use App\Support\ActedBy;
use App\Support\Api\Caller;

/**
 * Who a call acts as, where a record keeps who did it (docs/design.md API-22): the person a token names,
 * alone or beside a key, as that person; a key that calls alone, as the key; and nobody for a call that
 * is neither, which an operation that records its actor refuses. The one place an operation's actor is
 * made from its caller. {@see of()} takes the person any token names, a link's and a hand-over's among them;
 * {@see signedIn()} takes only the person signed in. An operation uses the one that matches what its own
 * code read before it recorded a key: `personId` or `signedInPersonId()`.
 */
final readonly class ActedByCaller
{
    /**
     * @param  PersonRepository  $people  The person a token names.
     * @param  IntegrationKeyService  $keys  The key that calls alone.
     */
    public function __construct(
        private PersonRepository $people,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * Who the caller acts as.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?ActedBy Null for a caller that is neither a person nor a key alone, or whose record is not on file.
     */
    public function of(Caller $caller): ?ActedBy
    {
        if ($caller->personId !== null) {
            $person = $this->people->find($caller->personId->value);

            return $person === null ? null : ActedBy::person($person);
        }
        if ($caller->hasToken() || $caller->integrationKeyId === null) {
            return null;
        }
        $key = $this->keys->find($caller->integrationKeyId->value);

        return $key === null ? null : ActedBy::key($key);
    }

    /**
     * Who the caller acts as, where only a person signed in acts for themselves: the person of a token of
     * everything they may do or of a personal token, alone or beside a key, as that person; a key that calls
     * alone, as the key; nobody for a link's or a hand-over's token, which signs nobody in (SEC-32, SEC-33).
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?ActedBy Null for a caller that is neither a person signed in nor a key alone, or whose record is not on file.
     */
    public function signedIn(Caller $caller): ?ActedBy
    {
        $signedIn = $caller->signedInPersonId();
        if ($signedIn !== null) {
            $person = $this->people->find($signedIn->value);

            return $person === null ? null : ActedBy::person($person);
        }

        return $caller->hasToken() ? null : $this->of($caller);
    }
}
