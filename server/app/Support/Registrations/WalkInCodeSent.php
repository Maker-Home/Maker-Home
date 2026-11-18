<?php

declare(strict_types=1);

namespace App\Support\Registrations;

/**
 * An event walk-in code as a person sends it to register with (docs/design.md EVT-40): its id and its
 * secret, which together are the credential, as the instructor's card showed them.
 */
final readonly class WalkInCodeSent
{
    /**
     * @param  string  $id  The code's public id.
     * @param  string  $secret  Its secret.
     */
    public function __construct(
        public string $id,
        #[\SensitiveParameter] public string $secret,
    ) {}
}
