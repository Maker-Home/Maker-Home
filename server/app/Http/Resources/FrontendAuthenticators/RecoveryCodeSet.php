<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendAuthenticators;

use App\Support\Contract\Example;

/**
 * A new set of a person's recovery codes (SEC-2): it replaces the set they had, which stops
 * working, and is answered this once and never again.
 */
#[Example(['codes' => ['7kq2-m9xd', 'p4tw-z8hn', 'c6vr-b3sy', 'h2nf-x5qa']])]
final readonly class RecoveryCodeSet
{
    /**
     * @param  list<string>  $codes  The codes, as they are shown: each good once, in place of a second factor.
     */
    public function __construct(
        #[\SensitiveParameter] public array $codes,
    ) {}
}
