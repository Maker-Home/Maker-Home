<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

/**
 * A person's own second factors, as their security page on a first-party frontend shows them
 * (docs/design.md SEC-2, SEC-21, R274): their authenticator apps and their passkeys and security keys, each
 * by id and name, how many of their recovery codes are still unused, and whether they are to set one up
 * now. No secret and no code is in it.
 */
final readonly class OwnSecondFactors
{
    /**
     * @param  list<AuthenticatorApp>  $authenticators  The authenticator apps, the oldest first.
     * @param  list<ListedPasskey>  $passkeys  The passkeys and security keys, the oldest first, whatever address each belongs to.
     * @param  int  $unusedRecoveryCodes  How many of the person's recovery codes are still unused; 0 for a person with no second factor.
     * @param  bool  $setUpDue  Whether the person holds a role and has no second factor, so their role's powers start only once one is set up.
     */
    public function __construct(
        public array $authenticators,
        public array $passkeys,
        public int $unusedRecoveryCodes,
        public bool $setUpDue,
    ) {}
}
