<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Tasks\TaskRecordType;
use App\Support\PublicId;

/**
 * The record a task's fact is about, as the API gives it (docs/design.md QUE-2): what type of
 * record, and its id.
 */
final readonly class TaskRecord
{
    /**
     * @param  TaskRecordType  $type  What type of record.
     * @param  PublicId  $id  Its id.
     */
    public function __construct(
        public TaskRecordType $type,
        public PublicId $id,
    ) {}
}
