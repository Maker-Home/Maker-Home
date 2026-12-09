<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use Carbon\CarbonImmutable;

/**
 * A temporary password just set for a person (docs/design.md SEC-69): the password, handed back this once,
 * and when it ends.
 */
final readonly class MadeTemporaryPassword
{
    /**
     * @param  string  $password  The password, kept nowhere.
     * @param  CarbonImmutable  $until  When it ends.
     */
    public function __construct(
        #[\SensitiveParameter] public string $password,
        public CarbonImmutable $until,
    ) {}
}
