<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\SignIn\SignInFactor;
use App\Support\Contract\Example;

/**
 * When and how one factor was last proven in a sign-in session (API-15).
 */
#[Example(['factor' => 'password', 'provenAt' => '2030-05-04T18:30:00Z'])]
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
