<?php

declare(strict_types=1);

namespace App\Support\Includes;

use App\Contracts\Includes\RecordIncludeName;
use App\Services\Includes\IncludeReader;

/**
 * What a read gives beside its record for the includes a caller named (docs/design.md API-25, R579), as
 * {@see IncludeReader} reads it: each include given, every include the caller may be given, and those
 * named that wait until the caller confirms it is them. An include the caller may not see is in none.
 */
final readonly class Included
{
    /**
     * @param  array<string, object>  $values  Each include given, by its name, in the order of its enum.
     * @param  list<RecordIncludeName>  $includable  Every include the caller may be given, named or not, a waiting one among them.
     * @param  list<RecordIncludeName>  $waiting  Those named that are held back until the caller confirms it is them.
     */
    public function __construct(
        public array $values,
        public array $includable,
        public array $waiting,
    ) {}

    /**
     * The names of the includes given, in their order.
     *
     * @return list<string>
     */
    public function givenNames(): array
    {
        return array_keys($this->values);
    }
}
