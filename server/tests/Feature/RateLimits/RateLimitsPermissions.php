<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\RateLimits\BlockedAddress;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\RateLimits\SecurityEventFold;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for the rate limits part's tests: the test says which permissions a person or
 * a key holds, and which blocks a person reaches. Anything not said is refused, and no field of a person
 * is shown. A permission for a person only (PRM-14) is refused to a caller with no person, whatever the
 * test gave the key, as the permission function refuses it.
 */
final class RateLimitsPermissions implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /** @var array<string, list<Permission>> A person's or a key's public id to what it holds. */
    private array $granted = [];

    /** @var array<string, list<string>> A person's public id to the blocks they reach. */
    private array $authorized = [];

    /** @var list<Permission> The permissions for a person only, which no key alone holds (PRM-14). */
    private const array PERSON_ONLY = [Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete];

    /**
     * Give a person or a key a permission.
     *
     * @param  PublicId  $holderId  The person's or the key's id.
     * @param  Permission  $permission  The permission.
     */
    public function grant(PublicId $holderId, Permission $permission): void
    {
        $this->granted[$holderId->value][] = $permission;
    }

    /**
     * Let a person reach a block.
     *
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $blockId  The block's id.
     */
    public function authorize(PublicId $personId, PublicId $blockId): void
    {
        $this->authorized[$personId->value][] = $blockId->value;
    }

    /**
     * Whether the caller holds the permission: the person's, for a token, otherwise the key's.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        if ($caller->personId === null && in_array($permission, self::PERSON_ONLY, true)) {
            return StandardRefusals::permissionMissing($permission);
        }
        $holder = $caller->personId->value ?? $caller->integrationKeyId->value ?? '';

        return in_array($permission, $this->granted[$holder] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or the permission is missing for that record.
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
     * Whether the caller reaches the block or the task of the security events list.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        $id = match (true) {
            $record instanceof BlockedAddress => $record->public_id,
            $record instanceof SecurityEventFold => $record->id->value,
            default => null,
        };

        return $id !== null && in_array($id, $this->authorized[$caller->personId->value ?? ''] ?? [], true);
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
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function isGrantedEverywhere(Caller $caller, Permission $permission): bool
    {
        return $this->checkOperation($caller, $permission) === true;
    }

    /**
     * No field of a person is shown.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
