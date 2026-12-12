<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * The two questions of a test's permission function that an operation asks with one key or with an every-record
 * key and its mine twin (docs/design.md PRM-1): each key is answered in turn, as the test's function answers one,
 * the first yes stands and no key after it is asked, and where none is yes the first key's refusal stands. The
 * class answers one key by {@see AnswersOneKey}.
 *
 * @phpstan-require-implements AnswersOneKey
 */
trait AnswersEachKey
{
    /**
     * Whether the caller may use an operation that asks these keys: the first yes, or the first key's refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  One key, or the every-record key first and its mine twin.
     *
     * @throws \LogicException When no key is asked, which no operation does.
     */
    #[\Override]
    public function checkOperation(Caller $caller, Permission ...$permissions): true|Refusal
    {
        return $this->firstYes($caller, array_values($permissions), null);
    }

    /**
     * Whether the caller holds these keys for one record: the first yes, or the first key's refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  One key, or the every-record key first and its mine twin.
     * @param  object  $record  The record the path named.
     *
     * @throws \LogicException When no key is asked, which no operation does.
     */
    #[\Override]
    public function checkRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        $keys = is_array($permission) ? $permission : [$permission];
        $result = $this->firstYes($caller, $keys, $record);
        if ($result === true || $result->code === RefusalCode::SecondFactorNeeded) {
            return $result;
        }

        // As the permission function refuses a record: the first key not held for every record names it.
        return RecordPermissions::refusedAtRecords($keys, [], self::checkerForEveryRecord($this, $caller)) ?? $result;
    }

    /**
     * Whether a caller holds a key for every record, as a permission function answers it.
     *
     * @param  Authorizer  $authorizer  The test's function.
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Permission): (true|Refusal)
     */
    private static function checkerForEveryRecord(Authorizer $authorizer, Caller $caller): \Closure
    {
        return static fn (Permission $key): true|Refusal => $authorizer->checkAllRecords($caller, $key);
    }

    /**
     * No relationship is held: a test's function gives a record by its own answers alone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return list<Relationship>
     */
    #[\Override]
    public function listGrantingRelationships(Caller $caller, Permission|array $permission, object $record): array
    {
        return [];
    }

    /**
     * The record question, as {@see self::checkRecord()} answers it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordUnstamped(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        return $this->checkRecord($caller, $permission, $record);
    }

    /**
     * The every-record question, as the test's function answers it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecordsUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->checkAllRecords($caller, $permission);
    }

    /**
     * No caller of a test's function is hardware pointed at an event.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function isPointedAt(Caller $caller, Permission $permission, object $record): bool
    {
        return false;
    }

    /**
     * The first yes among the keys' answers, each asked in turn and none after a yes; else the first refusal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Permission>  $permissions  The keys, in the order asked.
     * @param  ?object  $record  The record the path named; null for the operation's question.
     *
     * @throws \LogicException When no key is asked.
     */
    private function firstYes(Caller $caller, array $permissions, ?object $record): true|Refusal
    {
        $refused = null;
        foreach ($permissions as $permission) {
            $given = $record === null ? $this->checkOperationKey($caller, $permission) : $this->checkRecordKey($caller, $permission, $record);
            if ($given === true) {
                return true;
            }
            $refused ??= $given;
        }

        return $refused ?? throw new \LogicException('An operation asks at least one permission.');
    }
}
