<?php

declare(strict_types=1);

namespace Tests\Support\Activity;

/**
 * What happened, for the lines of a test's own sources of activity.
 */
enum SampleActivityWhat: string
{
    /** Something that happened. */
    case Happened = 'happened';

    /** Something else that happened. */
    case AlsoHappened = 'alsoHappened';
}
