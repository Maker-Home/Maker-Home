<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Who writes a working table.
 */
enum WorkingTableWriter: string
{
    /** Laravel or one of its packages, with its own queries: the guard lets every write to it through. */
    case Framework = 'framework';

    /** This system's code, through the working store and no other way. */
    case Store = 'store';
}
