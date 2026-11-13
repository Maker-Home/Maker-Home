<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use Illuminate\Http\Request;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's consent screen, which does not exist (docs/design.md API-14): a registered client skips
 * it, because a system admin registered it, and asking a person's consent comes with members' apps.
 * Passport's authorization takes one as a parameter, so this stands in, and is never shown.
 */
final readonly class NoConsentScreen implements AuthorizationViewResponse
{
    /**
     * Never reached: every client skips the screen.
     *
     * @param  array<string, mixed>  $parameters  What Passport would show.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function withParameters(array $parameters = []): static
    {
        throw new \LogicException('No client is asked for a person\'s consent: every registered client skips it.');
    }

    /**
     * Never reached: every client skips the screen.
     *
     * @param  Request  $request  The request.
     *
     * @throws \LogicException Always.
     */
    #[\Override]
    public function toResponse(mixed $request): Response
    {
        throw new \LogicException('No client is asked for a person\'s consent: every registered client skips it.');
    }
}
