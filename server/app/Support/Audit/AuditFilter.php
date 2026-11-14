<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditEntryKind;

/**
 * Which entries a read of the trail asks for (docs/design.md AUD-7): every condition given must hold.
 *
 * The three common reads have makers: one record's history, one person's (what was done to their
 * record, what they did, and what was done for them), and a span of time.
 */
final readonly class AuditFilter
{
    /**
     * @param  ?\DateTimeImmutable  $from  Only entries at or after this moment.
     * @param  ?\DateTimeImmutable  $to  Only entries before this moment.
     * @param  ?string  $actorPersonId  Only what this person did.
     * @param  ?string  $integrationKeyId  Only what was done with this key.
     * @param  ?string  $recordKind  Only entries about this kind of record.
     * @param  ?string  $recordId  Only entries about this record; used with the kind.
     * @param  ?AuditEntryKind  $kind  Only entries of this kind.
     * @param  ?string  $operationId  Only entries made through this operation.
     * @param  ?string  $requestId  Only entries this request led to (LOG-2).
     * @param  ?string  $aboutPersonId  Only entries about this person: done to their record (of kind `$personRecordKind`), by them, or for them.
     * @param  string  $personRecordKind  The kind of record a person is.
     * @param  list<string>  $mergedPersonIds  The ids of the records merged into that person, whose entries are theirs too (MEM-14, R73).
     * @param  list<string>  $mergedActorIds  The ids of the records merged into the person `$actorPersonId` names, whose doings are theirs too.
     * @param  list<string>  $mergedRecordIds  Where the record asked for is a person, the ids of the records merged into theirs, whose history is theirs too.
     * @param  ?array{kind: string, field: string, value: string}  $recordNamed  Only entries about records of this kind that this naming field named, before or after, in any of their entries: one record's history across the rows that replaced one another, such as a setting's by its key.
     */
    public function __construct(
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?string $actorPersonId = null,
        public ?string $integrationKeyId = null,
        public ?string $recordKind = null,
        public ?string $recordId = null,
        public ?AuditEntryKind $kind = null,
        public ?string $operationId = null,
        public ?string $requestId = null,
        public ?string $aboutPersonId = null,
        public string $personRecordKind = 'person',
        public array $mergedPersonIds = [],
        public array $mergedActorIds = [],
        public array $mergedRecordIds = [],
        public ?array $recordNamed = null,
    ) {}

    /**
     * One record's history.
     *
     * @param  string  $recordKind  The kind of record.
     * @param  string  $recordId  Its public id.
     */
    public static function forRecord(string $recordKind, string $recordId): self
    {
        return new self(recordKind: $recordKind, recordId: $recordId);
    }

    /**
     * Everything about one person: done to their record, done by them, and done for them, under their
     * own id or under the id of a record merged into theirs, which the people part answers.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $personRecordKind  The kind of record a person is.
     * @param  list<string>  $mergedPersonIds  The ids of the records merged into theirs.
     */
    public static function forPerson(string $personId, string $personRecordKind = 'person', array $mergedPersonIds = []): self
    {
        return new self(aboutPersonId: $personId, personRecordKind: $personRecordKind, mergedPersonIds: $mergedPersonIds);
    }

    /**
     * Everything in a span of time.
     *
     * @param  \DateTimeImmutable  $from  From this moment.
     * @param  \DateTimeImmutable  $to  To before this one.
     */
    public static function between(\DateTimeImmutable $from, \DateTimeImmutable $to): self
    {
        return new self(from: $from, to: $to);
    }
}
