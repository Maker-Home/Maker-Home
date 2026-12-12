<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * A permission function for tests of a person's files: any caller may use any operation and reaches
 * every record, and sees of every person the classes the test gives.
 */
final class SeenFilesAuthorizer implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /**
     * @param  list<VisibilityClass>  $visible  The classes every caller sees of every person.
     */
    public function __construct(public array $visible = []) {}

    /**
     * Yes, for every operation.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * Yes, for every record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The operation's permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return true;
    }

    /**
     * Yes, for every permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * The classes the test gives.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->visible;
    }
}
