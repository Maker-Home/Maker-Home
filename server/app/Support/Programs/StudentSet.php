<?php

declare(strict_types=1);

namespace App\Support\Programs;

use App\Models\People\Person;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A set of people as the programs part answers it (docs/design.md EVT-1): the students of an instructor,
 * or the people a program's instructors would see. It is the query of the people who may be in it, which a
 * list keeps to so its pages stay whole, and the rule each of them is then held to, which reads their
 * standing: standing is worked out when asked (MEM-6) and never kept in a column a query could read.
 */
final readonly class StudentSet
{
    /**
     * @param  QueryBuilder  $candidates  The row keys of the people who may be in it (`people.id`); everyone in it is among them.
     * @param  ?\Closure(list<Person>): list<Person>  $keep  Of some candidates, those in it, in their order, in a fixed number of statements; null where every candidate is.
     */
    public function __construct(
        public QueryBuilder $candidates,
        public ?\Closure $keep = null,
    ) {}

    /**
     * Of some candidates, those in the set, in their order.
     *
     * @param  list<Person>  $people  People among the candidates.
     * @return list<Person>
     */
    public function kept(array $people): array
    {
        return $this->keep === null || $people === [] ? $people : ($this->keep)($people);
    }
}
