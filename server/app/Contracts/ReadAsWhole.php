<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Permissions\PersonReads;

/**
 * A person's record read whole, the person themselves (docs/design.md SEC-10, PRM-15): the answer writer gives
 * it only to a caller who reaches the person as the list of people does, by the permission to view people or
 * a relationship ({@see PersonReads}), and refuses it otherwise, as an id of none is
 * refused. A record that only mentions a person is never one.
 */
interface ReadAsWhole extends PersonRecordResource {}
