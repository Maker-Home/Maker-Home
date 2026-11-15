<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * How public checkout stands (docs/design.md SEC-12, SEC-15): open, asking a challenge before every
 * checkout, or paused.
 */
enum CheckoutGuardState: string
{
    /** A checkout starts with nothing more asked. */
    case Open = 'open';

    /**
     * The declines of every public form together have reached the challenge's number: every public
     * checkout asks a challenge first (SEC-15).
     */
    case Challenged = 'challenged';

    /**
     * Public checkout is paused: by an admin, by itself past the pause's number, or closed by itself
     * because a challenge is asked and none can be had. Nothing is paid through a public form until an
     * admin resumes it; a signed-in member paying their own invoice still can.
     */
    case Paused = 'paused';
}
