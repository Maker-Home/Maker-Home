<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a recorded deferred step of a migration stands for: one of its deferred steps, or its cleanup.
 */
enum DeferredStepType: string
{
    /** A deferred step, at its position in the migration's list. */
    case Step = 'step';

    /** The migration's cleanup, run only after every step succeeded. */
    case Cleanup = 'cleanup';
}
