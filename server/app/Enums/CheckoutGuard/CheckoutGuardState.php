<?php

declare(strict_types=1);

namespace App\Enums\CheckoutGuard;

/**
 * How public checkout stands (docs/design.md SEC-12): open or paused.
 */
enum CheckoutGuardState: string
{
    /** A checkout starts, with the challenge answered where one is asked of the caller (SEC-15). */
    case Open = 'open';

    /**
     * Public checkout is paused: by an admin, or by itself past the pause's number. Nothing is paid through a public form until an
     * admin resumes it; a signed-in member paying their own invoice still can.
     */
    case Paused = 'paused';
}
