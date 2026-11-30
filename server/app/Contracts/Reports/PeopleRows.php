<?php

declare(strict_types=1);

namespace App\Contracts\Reports;

use App\Services\Permissions\PersonReads;

/**
 * A report whose rows are people (docs/design.md SEC-10, REP-7): each row is a person read whole, so a row is
 * kept only for a caller who reaches its person as the list of people does, by the permission to view people
 * or a relationship ({@see PersonReads}), beside what the report's own permission
 * gives. A report whose rows are other records, which only mention a person, is not one.
 */
interface PeopleRows {}
