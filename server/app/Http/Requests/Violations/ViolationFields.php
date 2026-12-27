<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

/**
 * The bounds the input of recording and changing a violation shares (VIO-2, VIO-8), which a read of one states
 * as well.
 */
final class ViolationFields
{
    /** The most links to evidence a violation holds. */
    public const int MOST_LINKS = 10;
}
