<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

/**
 * How far a sketch is, for the contract's tests.
 */
enum SketchType: string
{
    /** Still being drawn. */
    case Draft = 'draft';

    /** Done. */
    case Final = 'final';
}
