<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Http\Resources\Reference;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Imports\LineDetails;
use App\Support\Imports\UnplacedEntry;

/**
 * A record an import run could not place, or a difference it listed beside one placed, as the API gives
 * it (MIG-3): what names it, the record here it is about, what differs, the step that settles it and its
 * address at the source. A record here is named as it stands when the line is read.
 */
#[Example(['type' => 'events', 'sourceReference' => 'SRC-55102', 'reason' => 'It gives no place.', 'name' => 'Example Event', 'at' => '2030-05-04T18:00:00Z', 'recordType' => null, 'record' => null, 'person' => null, 'differences' => [], 'step' => 'Give it a place at the source', 'stepAt' => 'source', 'sourceUrl' => null, 'settled' => false, 'linkable' => false])]
final readonly class UnplacedRecord
{
    /**
     * @param  string  $type  The type of record at the source.
     * @param  string  $sourceReference  The source's own reference for the record.
     * @param  string  $reason  Why it could not be placed, or what differs.
     * @param  ?string  $name  The record's name as the source gives it: an event's title, an invoice's or a payment's number, a membership's plan, a plan's name, a program's title, a group's name, and for a person's record that leads to no person here, the person's name at the source. Null where the source gives none, where the line is about a person here, who is `person`, and for a line written before this field existed.
     * @param  ?\DateTimeInterface  $at  The moment that tells the record apart from others of its name: an event's start; an invoice's day raised and a payment's day received, each as the moment that day begins in the organization's time. Null where there is none.
     * @param  ?PluginReferenceType  $recordType  The type of the record here the line is about, where there is one. For a person it is `person`, and the record is `person`. Null for none.
     * @param  ?Reference  $record  The record here the line is about, of the type `recordType` names, where there is one and it is not a person: its id and its name here. Null where there is none, where the record is a person, and where it is gone.
     * @param  ?Reference  $person  The person here the line is about: the person a record of people leads to, a membership's holder, a payer, a registrant, a household's payer. Given as every mention of a person is (SEC-10). Null for none.
     * @param  list<ImportRecordDifference>  $differences  For a record the import left because it differs from what the source gives, each field that differs, in the order the record's own answer gives them; empty for any other line.
     * @param  ?string  $step  What an admin does to settle the line, as one short sentence; "Nothing to do" where the line is information. Where the step is at the source, it names the source by its plugin's name. Null only for a line written before this field existed.
     * @param  ?ImportStepPlace  $stepAt  Where the step is done: `here`, on the page of `record` or `person`, or `source`, at the record in the source's own system. Null where the step is done on a settings page, on another line of this list or nowhere in particular, and for "Nothing to do".
     * @param  ?string  $sourceUrl  The address of the record in the source's own admin screens, given by the source's plugin. Null where the plugin gives none. Derived.
     * @param  bool  $settled  Whether an admin has since linked it: a person's record not placed linked to a person by hand. Derived.
     * @param  bool  $linkable  Whether linkImportedRecord takes it now: a person's record the run read and could match to nobody, not linked since. Only a line of the newest finished run of the whole source is linked. Derived.
     */
    public function __construct(
        public string $type,
        public string $sourceReference,
        public string $reason,
        public ?string $name,
        public ?\DateTimeInterface $at,
        public ?PluginReferenceType $recordType,
        #[References(References::RECORD_TYPE)] public ?Reference $record,
        #[References(References::PERSON)] public ?Reference $person,
        #[AtMost(LineDetails::MOST_DIFFERENCES)] public array $differences,
        public ?string $step,
        public ?ImportStepPlace $stepAt,
        #[Derived] public ?string $sourceUrl,
        #[Derived] public bool $settled,
        #[Derived] public bool $linkable,
    ) {}

    /**
     * The answer for a record as stored.
     */
    public static function of(UnplacedEntry $record): self
    {
        return new self(
            $record->type,
            $record->sourceReference,
            $record->reason,
            $record->name,
            $record->at,
            $record->recordType,
            $record->record,
            $record->person,
            array_map(static fn (array $one): ImportRecordDifference => new ImportRecordDifference($one['field'], $one['source'], $one['here']), $record->differences),
            $record->step,
            $record->stepAt,
            $record->sourceUrl,
            $record->settled,
            $record->linkable,
        );
    }
}
