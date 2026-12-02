<?php

declare(strict_types=1);

namespace Tests\Support\Includes;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * A permission function scripted by permission key, for the reader of includes: each permission is held
 * for every record, held by a role whose powers are not live, or not held, whoever calls. Every caller
 * sees every class of every person but those hidden, and holds nothing apart from a record.
 */
final class RecordPermissionsByKey implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var array<string, true|Refusal> A permission's key to the answer for any record. */
    private array $answers = [];

    /** @var list<VisibilityClass> The classes no caller is shown. */
    private array $hidden = [];

    /** How many times the classes were asked. */
    public int $classesAsked = 0;

    /**
     * Show no caller a class of any person.
     *
     * @param  VisibilityClass  $class  The class.
     */
    public function hideClass(VisibilityClass $class): void
    {
        $this->hidden[] = $class;
    }

    /**
     * Hold a permission for every record.
     *
     * @param  Permission  $permission  The permission.
     */
    public function hold(Permission $permission): void
    {
        $this->answers[$permission->value] = true;
    }

    /**
     * Hold a permission only by a role whose powers are not live.
     *
     * @param  Permission  $permission  The permission.
     */
    public function holdNotLive(Permission $permission): void
    {
        $this->answers[$permission->value] = new Refusal(RefusalCode::SecondFactorNeeded, 'Give your second factor to use this role.', 'Only a role gives it, and its powers are not live.');
    }

    /**
     * Not held, as for every caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): Refusal
    {
        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * The answer scripted for the permission; refused at the records where none was.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->answers[$permission->value] ?? StandardRefusals::recordRefused($permission);
    }

    /**
     * Not held, as for every caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): Refusal
    {
        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * Every class but those hidden.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        $this->classesAsked++;

        return array_values(array_filter(VisibilityClass::cases(), fn (VisibilityClass $class): bool => ! in_array($class, $this->hidden, true)));
    }
}
