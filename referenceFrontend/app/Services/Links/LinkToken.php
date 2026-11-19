<?php

declare(strict_types=1);

namespace App\Services\Links;

use App\Contracts\AccessTokens;
use App\Enums\SignInRefusal;

/**
 * The token a single-purpose link was exchanged for, as the API transport sends it in place of the
 * signed-in person's (docs/design.md SEC-32, decision 57 of the phase 2 plan). It is never renewed: a link's
 * token that the API no longer takes has ended with its link's session, and the answer goes to the page
 * as it came, which says the link no longer works. Nothing the person signed in through this browser holds
 * is read or ended by it.
 */
final readonly class LinkToken implements AccessTokens
{
    /**
     * @param  ?string  $token  The link's token, as the exchange answered it; null for the call that
     *                          exchanges the link, which carries no person's token and no link's.
     */
    public function __construct(#[\SensitiveParameter] private ?string $token) {}

    /**
     * The link's token, always; null before the link is exchanged.
     */
    #[\Override]
    public function current(): ?string
    {
        return $this->token;
    }

    /**
     * The link's token, as {@see current()} gives it: a link's token is never renewed.
     */
    #[\Override]
    public function held(): ?string
    {
        return $this->current();
    }

    /**
     * A link's token is not renewed, so the API's refusal of it stands.
     */
    #[\Override]
    public function notTaken(): SignInRefusal
    {
        return SignInRefusal::Refused;
    }

    /**
     * Nothing to end here: no sign-in rests on a link's token.
     */
    #[\Override]
    public function refused(): void {}
}
