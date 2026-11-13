<?php

declare(strict_types=1);

namespace Tests\Support\SignIn;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The permission function for the sign-in part's tests, standing in for the permissions part: a person
 * holds `members.signIn.own` for themselves, their own sign-in sessions and their own personal tokens,
 * and sees their own sign-in fields; the test says who holds the client permissions. Anything else is
 * refused, and nobody sees another person's fields.
 */
final class SignInPermissions implements PermissionAnswer
{
    /** @var array<string, list<Permission>> A person's public id to the permissions the test gave them. */
    private array $held = [];

    /**
     * Give a person a permission.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  $permission  The permission.
     */
    public function hold(PublicId $personId, Permission $permission): void
    {
        $this->held[$personId->value][] = $permission;
    }

    /**
     * Whether the caller may use an operation: `members.signIn.own` for any person, a client permission
     * for one the test gave it to.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission $permission): true|Refusal
    {
        if ($caller->personId === null) {
            return StandardRefusals::permissionMissing($permission);
        }
        if ($permission === Permission::MembersSignInOwn || in_array($permission, $this->held[$caller->personId->value] ?? [], true)) {
            return true;
        }

        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller reaches a record: their own person, session or personal token, or a client
     * when they hold the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission $permission, object $record): bool
    {
        $personId = $caller->personId?->value;

        return match (true) {
            $record instanceof Person => $record->public_id === $personId,
            $record instanceof SignInSession => $record->person->public_id === $personId,
            $record instanceof Client => $this->forOperation($caller, $permission) === true,
            default => false,
        };
    }

    /**
     * Whether the caller was given the permission: signing in as oneself is a relationship, held for one's own records alone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): bool
    {
        return $caller->personId !== null && in_array($permission, $this->held[$caller->personId->value] ?? [], true);
    }

    /**
     * A person sees their own sign-in fields, and nobody else's.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $caller->personId?->value === $personId->value ? [VisibilityClass::SignIn] : [];
    }
}
