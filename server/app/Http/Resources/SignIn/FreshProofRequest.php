<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A fresh proof asked for (docs/design.md SEC-59): where to send the person's browser to give it, and
 * until when it can be given.
 */
final readonly class FreshProofRequest
{
    /**
     * @param  PublicId  $id  The proof's id.
     * @param  string  $proofAddress  The address on the sign-in pages to send the browser to.
     * @param  \DateTimeInterface  $expiresAt  When it can no longer be given.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Uri)] public string $proofAddress,
        public \DateTimeInterface $expiresAt,
    ) {}
}
