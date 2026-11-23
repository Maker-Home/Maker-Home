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

/**
 * The real permission function, but that the permission to send a broadcast to every list lapses after a set
 * number of times it is asked: for the test that a change of an announcement asks it again of the broadcast
 * locked, after the layer has asked it of the call, which no role on file can be made to lose between the
 * two. It counts each time that permission is asked. Every other question is the real function's answer.
 */
final class LapsingPermissionAnswer implements PermissionAnswer
{
    /** How many times the permission to send to every list was asked. */
    public int $asked = 0;

    /** After how many askings it lapses; null while it never does. */
    public ?int $lapsesAfter = null;

    /**
     * @param  PermissionAnswer  $inner  The real permission function.
     */
    public function __construct(private readonly PermissionAnswer $inner) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer, counted for the permission to send, and refused once it has lapsed.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        if ($permission === Permission::MessagesBroadcastSend) {
            $this->asked++;
            if ($this->lapsesAfter !== null && $this->asked > $this->lapsesAfter) {
                return StandardRefusals::permissionMissing($permission);
            }
        }

        return $this->inner->holdsForEveryRecord($caller, $permission);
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
