<?php

declare(strict_types=1);

namespace App\Http\Resources\FrontendClaims;

use App\Support\Contract\Example;
use App\Support\SignInPages\ClaimLinkFacts;

/**
 * A claim's link a browser opened on a first-party frontend and has not pressed (docs/design.md MIG-4,
 * W-72, SEC-20): nothing of the record, which is shown only once the sign-in is set, and only what the
 * first password must be. Opening a link changes nothing.
 */
#[Example(['minPasswordLength' => 8, 'suggestedPasswordLength' => 15])]
final readonly class OpenedClaimLink
{
    /**
     * @param  int  $minPasswordLength  The least length of the password, in characters.
     * @param  ?int  $suggestedPasswordLength  The length suggested beside it; null where the least already asks as much.
     */
    public function __construct(
        public int $minPasswordLength,
        public ?int $suggestedPasswordLength,
    ) {}

    /**
     * The answer for what the flow says of a claim's link opened.
     *
     * @param  ClaimLinkFacts  $facts  What it says.
     */
    public static function of(ClaimLinkFacts $facts): self
    {
        return new self($facts->minPasswordLength, $facts->suggestedPasswordLength);
    }
}
