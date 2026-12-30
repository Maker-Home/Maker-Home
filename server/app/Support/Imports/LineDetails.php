<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;

/**
 * What a line of an import run says beside its reason (MIG-3, INT-6): the record's name and moment as the source
 * gives them, the record here it is about, the step that settles it and where that step is done, and the fields
 * that differ. A line written without it says none of them.
 */
final readonly class LineDetails
{
    /** The most fields a line lists as differing. */
    public const int MOST_DIFFERENCES = 100;

    /**
     * @param  ?string  $name  The record's name as the source gives it; null where it gives none, and for a line
     *                         about a person here, who is named by the line's person.
     * @param  ?\DateTimeImmutable  $at  The moment that tells the record apart from others of its name; null for none.
     * @param  ?PluginReferenceType  $recordType  The type of the record here the line is about; null for none.
     * @param  ?int  $recordId  The row key of that record; null for none and for a person, whose row key is the line's person.
     * @param  ?string  $step  What an admin does to settle the line, one short sentence; "Nothing to do" where the line is information.
     * @param  ?ImportStepPlace  $stepAt  Where the step is done; null where it is done on a settings page, on another
     *                                    line or nowhere in particular.
     * @param  list<array{field: string, source: ?string, here: ?string}>  $differences  Each field that differs, in
     *                                                                                   the order the record's own answer gives them, its values in words, both null where the line withholds them.
     */
    public function __construct(
        public ?string $name = null,
        public ?\DateTimeImmutable $at = null,
        public ?PluginReferenceType $recordType = null,
        public ?int $recordId = null,
        public ?string $step = null,
        public ?ImportStepPlace $stepAt = null,
        public array $differences = [],
    ) {}
}
