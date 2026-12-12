<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * A test's own answers to the permission function's two questions for one key (docs/design.md PRM-1), which
 * {@see AnswersEachKey} asks of each key an operation names in turn. Such a function is asked, too, what the
 * real one is asked of a record's reach and of every record ({@see RecordAuthorization}), which {@see AnswersEachKey}
 * answers from its own answers: the test case puts it in that place wherever a test puts it in the permission
 * function's, so an id that names nothing is answered by what the test's function holds for every record.
 */
interface AnswersOneKey extends RecordAuthorization
{
    /**
     * The test's own answer for an operation that asks one key.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The key.
     */
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal;

    /**
     * The test's own answer for one key and one record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The key.
     * @param  object  $record  The record the path named.
     */
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal;
}
