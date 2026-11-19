<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whom a test of a message goes to (docs/design.md MSG-4, API-22): the person named, to their own
 * addresses as a caller's own test would go to theirs, where the caller may see them and holds the
 * permission that sends the message to other people; and where nobody is named, or the caller names
 * themselves, the caller's own person, as before. A key that calls alone has no address of its own, so it
 * always names another person, and holds that permission or is refused. Nothing is ever sent to an address
 * typed into the call.
 */
final readonly class TestRecipients
{
    /**
     * @param  PersonRecords  $people  The person named, and the caller's own.
     * @param  PermissionAnswer  $permissions  Whether the caller may send to another person and see them.
     */
    public function __construct(
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Whom the test goes to.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?string  $toPersonId  The public id of the person named; null where none was.
     * @param  Permission  $toAnother  The permission that sends the message to other people, asked where
     *                                 the person named is not the caller.
     * @return Person|Refusal A refusal: `malformed` naming `toPersonId` where nobody was named and no person
     *                        calls; `permissionMissing` for another person named by a caller without the
     *                        permission; `unknownReference` naming `toPersonId` for a person not on file
     *                        or one the caller may not see.
     */
    public function of(Caller $caller, ?string $toPersonId, Permission $toAnother): Person|Refusal
    {
        if ($toPersonId === null || ($caller->personId !== null && $caller->personId->value === $toPersonId)) {
            $own = $caller->personId === null ? null : $this->people->find($caller->personId->value);

            return $own ?? new Refusal(RefusalCode::Malformed, 'Name the person the test goes to.', 'A caller with no person has no address; toPersonId names the person the test goes to.', ['toPersonId' => 'Needed where no person is signed in.']);
        }
        $mayReach = $this->permissions->holdsForEveryRecord($caller, $toAnother);
        if ($mayReach !== true) {
            return $mayReach;
        }
        $person = $this->people->find($toPersonId);
        if ($person === null || ! in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That person was not found.', 'toPersonId names no person the caller may see.', ['toPersonId' => 'No such person.']);
        }

        return $person;
    }
}
