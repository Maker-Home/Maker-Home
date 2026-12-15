<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Support\Payments\ShownChallenge;

/**
 * The check a sign-in page's form draws (docs/design.md SEC-15): whether the check is asked of the visitor,
 * as the organization's answer says, and the challenge to draw where the server gave one this page can
 * draw. A check that is asked and cannot be drawn leaves the form's button switched off, and the page
 * says so.
 */
final readonly class SignInCheck
{
    /**
     * @param  bool  $asked  Whether the check is asked of the visitor.
     * @param  ?ShownChallenge  $challenge  The challenge to draw; null where none is asked or none can be drawn.
     */
    public function __construct(
        public bool $asked,
        public ?ShownChallenge $challenge,
    ) {}

    /**
     * Whether the check is asked and this page cannot draw it, so the form cannot be sent.
     */
    public function blocked(): bool
    {
        return $this->asked && $this->challenge === null;
    }
}
