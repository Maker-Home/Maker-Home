<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

/**
 * A new set of a person's recovery codes (docs/design.md SEC-2): it replaces the set they had, which stops
 * working, and is answered this once and never again.
 */
final readonly class RecoveryCodeSet
{
    /**
     * @param  list<string>  $codes  The codes, as they are shown: each good once, in place of a second factor.
     */
    public function __construct(
        #[\SensitiveParameter] public array $codes,
    ) {}
}
