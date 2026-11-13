<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a change entry did to its record.
 */
enum AuditAction: string
{
    /** The record was made: each field has a value after and none before. */
    case Created = 'created';

    /** Fields of the record changed: only those fields are listed. */
    case Updated = 'updated';

    /** The record was removed: each field has a value before and none after. */
    case Deleted = 'deleted';

    /** The values kept apart from the record's earlier entries were removed (AUD-8); the entries stay. */
    case SensitiveValuesRemoved = 'sensitiveValuesRemoved';

    /** The record was read where reading it is recorded (AUD-2): the entry names no field and no value. */
    case Read = 'read';

    /**
     * Personal data in or about the record left the system (AUD-2, REP-7): the entry names no field of the
     * record, and carries what was sent and where, as facts of its own.
     */
    case Exported = 'exported';
}
