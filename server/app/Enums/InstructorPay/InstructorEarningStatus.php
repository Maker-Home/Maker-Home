<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * Where a line of what an instructor earned stands (docs/design.md INS-5, P6): worked out from its
 * approval each time, never stored.
 */
enum InstructorEarningStatus: string
{
    /** Waiting for the treasurer's approval. */
    case Waiting = 'waiting';

    /** Approved by the treasurer. */
    case Approved = 'approved';
}
