<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Courses;

use App\Http\Resources\Courses\RosterType;
use App\Http\Resources\Courses\RosterTypeList;
use App\Support\Events\RosterTypes;

/**
 * List the roster types a course may choose among (docs/design.md EVT-1): each page a class's instructors
 * may use for its people, as the parts declare them, in the order declared, each by its key and its name.
 * Every caller who may read every course is answered the same.
 */
final readonly class ListRosterTypes
{
    /**
     * @param  RosterTypes  $types  The roster types declared.
     */
    public function __construct(private RosterTypes $types) {}

    /**
     * The roster types declared now.
     */
    public function __invoke(): RosterTypeList
    {
        return new RosterTypeList(array_map(RosterType::of(...), $this->types->all()));
    }
}
