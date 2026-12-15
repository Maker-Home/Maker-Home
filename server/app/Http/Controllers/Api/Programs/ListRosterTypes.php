<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Programs;

use App\Http\Resources\Programs\RosterType;
use App\Http\Resources\Programs\RosterTypeList;
use App\Support\Sessions\RosterTypes;

/**
 * List the roster types a program may choose among (docs/design.md EVT-1): each page a session's instructors
 * may use for its people, as the parts declare them, in the order declared, each by its key and its name.
 * Every caller who may read every program is answered the same.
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
