<?php

declare(strict_types=1);

namespace App\Enums\InstructorPay;

/**
 * What a set amount of a pay arrangement is for (docs/design.md INS-3).
 */
enum FlatPayPer: string
{
    /** The whole class, however many meetings it has. */
    case WholeClass = 'class';

    /** Each meeting of the class. */
    case Meeting = 'meeting';
}
