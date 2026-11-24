<?php

declare(strict_types=1);

namespace Tests\Support\Announcements;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The real permission function, but that one permission lapses after a set number of times it is asked: for the
 * tests that an act on an announcement asks its permission again of the broadcast locked, after the layer has
 * asked it of the call, which no role on file can be made to lose between the two (a change of an announcement
 * asks the permission to change it; a closure's declaration and lift ask the permission to send a broadcast). It
 * counts each time that permission is asked, by any of the three questions. Every other question is the real
 * function's answer.
 */
final class LapsingPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** How many times the permission that lapses was asked. */
    public int $asked = 0;

    /** After how many askings it lapses; null while it never does. */
    public ?int $lapsesAfter = null;

    /**
     * @param  PermissionAnswer  $inner  The real permission function.
     * @param  Permission  $lapsing  The permission that lapses.
     */
    public function __construct(private readonly PermissionAnswer $inner, private readonly Permission $lapsing) {}

    /**
     * The real answer, counted for the permission that lapses, and refused once it has lapsed.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->lapsed($permission) ?? $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer, counted for the permission that lapses, and refused once it has lapsed.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->lapsed($permission) ?? $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer, counted for the permission that lapses, and refused once it has lapsed: the act asks it
     * again of the broadcast locked.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->lapsed($permission) ?? $this->inner->holdsForEveryRecord($caller, $permission);
    }

    /**
     * Count an asking of the permission that lapses, and the refusal once it has lapsed; null for any other
     * permission, and while it has not lapsed.
     *
     * @param  Permission  $permission  What is asked.
     */
    private function lapsed(Permission $permission): ?Refusal
    {
        if ($permission !== $this->lapsing) {
            return null;
        }
        $this->asked++;

        return $this->lapsesAfter !== null && $this->asked > $this->lapsesAfter ? StandardRefusals::permissionMissing($permission) : null;
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->inner->visibleClasses($caller, $personId);
    }
}
