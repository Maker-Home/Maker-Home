<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendSignIn;

use App\Support\Contract\Example;
use App\Support\SignIn\IssuedSignInCode;

/**
 * The one-time code of a signed-in browser (docs/design.md API-13, API-14): what the frontend exchanges at
 * the token address, with the verifier its challenge was made from and the return address it sent, for the
 * person's token. The code is shown once and works once.
 */
#[Example(['code' => 'def50200a1b2c3d4e5f6', 'secondFactorSetUpDue' => false])]
final readonly class SignInCode
{
    /**
     * @param  string  $code  The one-time code, as the authorization address would send it back to a client.
     * @param  bool  $secondFactorSetUpDue  Whether the person holds a role and has no second factor, so the
     *                                      frontend leads them to set one up first: a role's powers are live
     *                                      only once they have one.
     */
    public function __construct(
        #[\SensitiveParameter] public string $code,
        public bool $secondFactorSetUpDue,
    ) {}

    /**
     * The answer for a code issued.
     *
     * @param  IssuedSignInCode  $issued  The code.
     */
    public static function of(IssuedSignInCode $issued): self
    {
        return new self($issued->code, $issued->secondFactorSetUpDue);
    }
}
