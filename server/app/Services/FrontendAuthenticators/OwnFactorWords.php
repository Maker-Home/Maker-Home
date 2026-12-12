<?php

declare(strict_types=1);

namespace App\Services\FrontendAuthenticators;

use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;

/**
 * The words the dialog of a reauthentication gives one of a person's own second factors (docs/design.md SEC-59,
 * SEC-10, R129, D200): an authenticator app or a passkey by the name its owner gave it, so a person who
 * confirms the removal of one reads which, and never a random id. Only the person a factor belongs to is
 * given its name, since only they may remove it; for anyone else, and for an id that names no factor of
 * theirs, there are none, and the dialog names the record by its id either way ({@see ReauthenticationWords}).
 */
final readonly class OwnFactorWords
{
    /**
     * @param  PersonRepository  $people  The person the reauthentication is for.
     * @param  SecondFactorService  $factors  Their second factors.
     */
    public function __construct(
        private PersonRepository $people,
        private SecondFactorService $factors,
    ) {}

    /**
     * The words of one of the caller's own authenticator apps; null to name it by its id.
     *
     * @param  string  $authenticatorId  The id the reauthentication names.
     * @param  Caller  $caller  The person the reauthentication is for.
     */
    public function authenticator(string $authenticatorId, Caller $caller): ?string
    {
        $person = $this->personOf($caller);
        $app = $person === null ? null : $this->factors->findAuthenticator($person, $authenticatorId);

        return $app === null ? null : "Your authenticator app \u{201C}{$app->name}\u{201D}";
    }

    /**
     * The words of one of the caller's own passkeys or security keys; null to name it by its id.
     *
     * @param  string  $passkeyId  The id the reauthentication names.
     * @param  Caller  $caller  The person the reauthentication is for.
     */
    public function passkey(string $passkeyId, Caller $caller): ?string
    {
        $person = $this->personOf($caller);
        $passkey = $person === null ? null : $this->factors->findPasskey($person, $passkeyId);

        return $passkey === null ? null : "Your passkey or security key \u{201C}{$passkey->name}\u{201D}";
    }

    /**
     * The person the caller is; null for a caller who is nobody on file.
     *
     * @param  Caller  $caller  The caller.
     */
    private function personOf(Caller $caller): ?Person
    {
        return $caller->personId === null ? null : $this->people->find($caller->personId->value);
    }
}
