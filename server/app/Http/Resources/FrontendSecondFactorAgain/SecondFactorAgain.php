<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSecondFactorAgain;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorAgainState;

/**
 * What a signed-in browser's person is to do to bring a role's powers back (docs/design.md SEC-21, SEC-2,
 * R127): give their second factor again in one of the ways listed, or set one up first.
 */
final readonly class SecondFactorAgain
{
    /**
     * @param  SecondFactorAgainState  $state  `ask`: the person gives their second factor again, by one of
     *                                         the `ways`. `setUpDue`: the person holds a role or teaches a
     *                                         class and has no second factor, so they set one up, which brings
     *                                         the powers back.
     * @param  list<AuthenticationWay>  $ways  The ways the person can give it at this frontend's address, for `ask`;
     *                                         empty for `setUpDue`, and for `ask` where the person's only factors
     *                                         are passkeys of another address and no recovery code is left. On a
     *                                         developer's machine the sample admin's one way is `password`.
     * @param  ?array<string, mixed>  $passkeyOptions  The options of the passkey challenge for the
     *                                                 browser's passkey call, where `ways` holds
     *                                                 `passkeyOrSecurityKey`; null otherwise. The challenge is
     *                                                 kept for this browser for its one answer, and
     *                                                 beginning again replaces it.
     * @param  bool  $elsewhere  Whether the person has passkeys and none of this frontend's address, so a
     *                           page says that theirs belong to the sign-in pages at another address.
     */
    public function __construct(
        public SecondFactorAgainState $state,
        public array $ways,
        public ?array $passkeyOptions,
        public bool $elsewhere,
    ) {}
}
