<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a `migration_steps` row stands for: one of a migration's deferred steps, or its cleanup.
 */
enum DeferredStepKind: string
{
    /** A deferred step, at its position in the migration's list. */
    case Step = 'step';

    /** The migration's cleanup, run only after every step succeeded. */
    case Cleanup = 'cleanup';
}
