<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * The types of public form a challenge is drawn on (docs/design.md SEC-15). A challenge is issued for one
 * of them, and its answer passes only for the type it was drawn on: a plugin gives the service the value
 * as the check's action and demands it back.
 */
enum ChallengeForm: string
{
    /** A form that starts or retries a checkout. */
    case Checkout = 'checkout';

    /** A step of signing in by which a caller who is nobody sends a secret or asks for one. */
    case SignIn = 'signIn';
}
