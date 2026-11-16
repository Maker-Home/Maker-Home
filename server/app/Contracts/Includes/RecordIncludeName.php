<?php

declare(strict_types=1);

namespace App\Contracts\Includes;

/**
 * The names of the includes of one kind of record (docs/design.md API-25, R577): a backed enum whose
 * values are what a caller sends in `include`, in the order the reader asks them and the contract lists
 * them. Each enum names the one read of its record that takes them.
 */
interface RecordIncludeName extends \BackedEnum
{
    /**
     * The read of one record that takes these includes, by its operation id.
     */
    public static function read(): string;
}
