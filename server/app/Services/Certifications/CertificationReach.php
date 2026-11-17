<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use Illuminate\Database\Query\Builder;

/**
 * The certifications a caller's limited holdings reach (docs/design.md PRM-5, CERT-1): those managed from
 * the areas of their limits and every area inside them, and those the courses of their limits grant or
 * refresh. Where the limits name nothing it reaches no certification at all.
 */
final readonly class CertificationReach
{
    /**
     * @param  list<int>  $areaKeys  The row keys of the areas reached, each area inside a limit's included.
     * @param  list<int>  $courseKeys  The row keys of the courses reached.
     */
    public function __construct(
        public array $areaKeys,
        public array $courseKeys,
    ) {}

    /**
     * Keep a query to the certifications reached.
     *
     * @param  Builder  $query  A query that reads the table of certifications; changed in place.
     * @param  string  $table  The name the query reads that table by.
     */
    public function keep(Builder $query, string $table): void
    {
        if ($this->areaKeys === [] && $this->courseKeys === []) {
            $query->whereRaw('false');

            return;
        }
        $query->where(function (Builder $reached) use ($table): void {
            if ($this->areaKeys !== []) {
                $reached->orWhereIn("{$table}.area_id", $this->areaKeys);
            }
            if ($this->courseKeys !== []) {
                $reached->orWhereIn("{$table}.course_id", $this->courseKeys)->orWhereIn("{$table}.refresher_course_id", $this->courseKeys);
            }
        });
    }
}
