<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\SignIn\SignInFactor;

/**
 * When and how one factor was last proven in a sign-in session (docs/design.md API-15).
 */
final readonly class FactorProof
{
    /**
     * @param  SignInFactor  $factor  The factor.
     * @param  \DateTimeInterface  $provenAt  When it was last proven.
     */
    public function __construct(
        public SignInFactor $factor,
        public \DateTimeInterface $provenAt,
    ) {}
}
