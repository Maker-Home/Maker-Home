<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * A permission function for the API layer's question for every record: it lets any caller use any
 * operation and reach any record, as a relationship might, answers the question for every record as it
 * was told, and keeps each time it was asked.
 */
final class EveryRecordAuthorizer implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /** @var list<Permission> What it was asked for every record, in order. */
    public array $askedForEveryRecord = [];

    /**
     * @param  bool  $forEveryRecord  What it answers for every record.
     */
    public function __construct(private readonly bool $forEveryRecord) {}

    /**
     * Yes: the caller could hold it through a relationship.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * The record question, as the permission function answers it: yes, or refused at the records, as for a record not reached.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->isAuthorized($caller, $permission, $record) ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Yes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        return true;
    }

    /**
     * The every-record question, as the permission function answers it: yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->isGrantedEverywhere($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * As told, keeping what was asked.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function isGrantedEverywhere(Caller $caller, Permission $permission): bool
    {
        $this->askedForEveryRecord[] = $permission;

        return $this->forEveryRecord;
    }

    /**
     * None.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
