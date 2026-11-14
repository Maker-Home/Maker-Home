<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * A one-time code issued for a browser's sign-in session, as a first-party frontend is given it
 * (docs/design.md API-13, API-14, D199): the code it exchanges at the token address with the verifier
 * its challenge was made from, and whether the person is to be led to set up a second factor first.
 *
 * The code is a secret shown once: it is answered and never logged or kept.
 */
final readonly class IssuedSignInCode
{
    /**
     * @param  string  $code  The one-time code, as the authorization address would send it back.
     * @param  bool  $secondFactorSetUpDue  Whether the person holds a role and has no second factor, so a
     *                                      role's powers are live only once they set one up (SEC-2, SEC-21).
     */
    public function __construct(
        #[\SensitiveParameter] public string $code,
        public bool $secondFactorSetUpDue,
    ) {}
}
