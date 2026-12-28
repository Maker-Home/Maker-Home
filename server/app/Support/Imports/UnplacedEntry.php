<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Http\Resources\Reference;

/**
 * A record a run could not place, or a difference it listed beside one placed (MIG-3): its
 * type at the source, the source's own reference for it and why, so a person settles it and nothing is
 * guessed; the person here it is about, where there is one; whether an admin has since linked it; and what
 * names it and settles it: its name and moment at the source, the record here, the fields that differ, the
 * step and where it is done, and its address at the source.
 */
final readonly class UnplacedEntry
{
    /**
     * @param  string  $type  The type of record at the source.
     * @param  string  $sourceReference  The source's own reference for it.
     * @param  string  $reason  Why it could not be placed, for an admin.
     * @param  ?Reference  $person  The person here it is about; null for none.
     * @param  bool  $settled  Whether an admin has since linked it: a person's record not placed linked by
     *                         hand.
     * @param  bool  $linkable  Whether it can be linked to a person by hand now: a person's record that was
     *                          read and matched nobody, not linked since.
     * @param  ?string  $name  The record's name as the source gave it; null for none.
     * @param  ?\DateTimeImmutable  $at  The moment that tells it apart from others of its name; null for none.
     * @param  ?PluginReferenceType  $recordType  The type of the record here it is about; null for none.
     * @param  ?Reference  $record  That record, where it is not a person and is still there; null otherwise.
     * @param  list<array{field: string, source: ?string, here: ?string}>  $differences  The fields that differ.
     * @param  ?string  $step  What settles it; null for a line written without one.
     * @param  ?ImportStepPlace  $stepAt  Where the step is done; null for no page in particular.
     * @param  ?string  $sourceUrl  Its address in the source's admin screens; null where the source gives none.
     */
    public function __construct(
        public string $type,
        public string $sourceReference,
        public string $reason,
        public ?Reference $person = null,
        public bool $settled = false,
        public bool $linkable = false,
        public ?string $name = null,
        public ?\DateTimeImmutable $at = null,
        public ?PluginReferenceType $recordType = null,
        public ?Reference $record = null,
        public array $differences = [],
        public ?string $step = null,
        public ?ImportStepPlace $stepAt = null,
        public ?string $sourceUrl = null,
    ) {}
}
