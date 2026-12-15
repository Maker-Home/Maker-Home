<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Models\Programs\Program;

/**
 * The programs an import made, for the one-off that has their classes ask for a review (docs/design.md
 * EVT-47, MIG-6): each program in use that a live link of type `program` from any source leads to.
 */
final readonly class ImportedProgramReviews
{
    /**
     * @param  ImportLinks  $links  The sources' links to programs.
     */
    public function __construct(private ImportLinks $links) {}

    /**
     * The programs an import made that are in use, in name order.
     *
     * @return list<Program>
     */
    public function of(): array
    {
        $programs = [];
        foreach (array_chunk($this->links->linkedOfTypeFromAnySource(ImportLinkType::Program), 1000) as $chunk) {
            array_push($programs, ...Program::query()->whereIn('id', $chunk)->whereNull('retired_at')->get()->all());
        }
        usort($programs, static fn (Program $one, Program $other): int => [$one->name, $one->id] <=> [$other->name, $other->id]);

        return $programs;
    }
}
