<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Registrations\SignatureRequest;

/**
 * A signature request's code just made (docs/design.md AGR-6), with its secret, which is shown this once
 * and kept nowhere.
 */
final readonly class MadeSignatureRequest
{
    /**
     * @param  SignatureRequest  $request  The request.
     * @param  string  $secret  Its secret, 256 random bits.
     */
    public function __construct(
        public SignatureRequest $request,
        #[\SensitiveParameter] public string $secret,
    ) {}
}
