<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * What a signed-in browser is to do to make a role's powers live again (docs/design.md SEC-2, SEC-21): the
 * `state` of the answer that begins giving the second factor again.
 */
enum SecondFactorAgainState: string
{
    /** The person gives their second factor again, by one of the ways the answer lists. */
    case Ask = 'ask';

    /** The person holds a role and has no second factor, so they set one up first. */
    case SetUpDue = 'setUpDue';
}
