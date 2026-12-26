<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Tasks\UnitToClearDetails;

/**
 * The unit a task of the list of expired tasks is about, as the API gives it (SVC-15,
 * QUE-3): its number, where it is, and the day it was to be cleared by.
 */
#[Example(['unitNumber' => '12', 'location' => 'Wood shop, east wall', 'clearBy' => '2030-05-20'])]
final readonly class TaskUnitToClear
{
    /**
     * @param  string  $unitNumber  The unit's number.
     * @param  string  $location  Where it is.
     * @param  string  $clearBy  The day it was to be cleared by.
     */
    public function __construct(
        public string $unitNumber,
        public string $location,
        #[Format(StringFormat::Date)] public string $clearBy,
    ) {}

    /**
     * The answer for the unit.
     *
     * @param  UnitToClearDetails  $facts  What the task list found.
     */
    public static function of(UnitToClearDetails $facts): self
    {
        return new self($facts->unitNumber, $facts->location, $facts->clearBy);
    }
}
