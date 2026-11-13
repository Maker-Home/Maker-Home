<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\AccessTokens;

/**
 * A token a test chooses, which records whether the API refused it.
 */
final class FakeAccessTokens implements AccessTokens
{
    /** Whether {@see refused()} was called. */
    public bool $wasRefused = false;

    /**
     * @param  ?string  $token  The token to send; null for nobody signed in.
     */
    public function __construct(private ?string $token = null) {}

    /**
     * The token chosen.
     */
    #[\Override]
    public function current(): ?string
    {
        return $this->token;
    }

    /**
     * Record the refusal and drop the token.
     */
    #[\Override]
    public function refused(): void
    {
        $this->wasRefused = true;
        $this->token = null;
    }
}
