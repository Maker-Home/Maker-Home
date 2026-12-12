<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\ResolveInputIds;
use App\Models\People\Person;
use App\Services\Permissions\PersonReads;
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
     * @param  PersonRepository  $people  The person named, and the caller's own.
     * @param  Authorizer  $permissions  Whether the caller may send to another person and see them.
     * @param  PersonReads  $reads  Whether the caller may address the person the call names.
     */
    public function __construct(
        private PersonRepository $people,
        private Authorizer $permissions,
        private PersonReads $reads,
    ) {}

    /**
     * Whom the test goes to.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?Person  $named  The person the input named, as the step that resolves input ids found them;
     *                          null where none was.
     * @param  Permission  $toAnother  The permission that sends the message to other people, asked where
     *                                 the person named is not the caller.
     * @return Person|Refusal A refusal: `invalidArgument` naming `toPersonId` where nobody was named and no person
     *                        calls; `permissionMissing` for another person named by a caller without the
     *                        permission; `unknownReference` naming `toPersonId` for a person the caller may
     *                        not read, answered as the step answers an id of none.
     */
    public function of(Caller $caller, ?Person $named, Permission $toAnother): Person|Refusal
    {
        if ($named === null || ($caller->personId !== null && $caller->personId->value === $named->publicId()->value)) {
            $own = $named ?? ($caller->personId === null ? null : $this->people->find($caller->personId->value));

            return $own ?? new Refusal(RefusalCode::InvalidArgument, 'Name the person the test goes to.', 'A caller with no person has no address; toPersonId names the person the test goes to.', ['toPersonId' => 'Needed where no person is signed in.']);
        }
        $mayReach = $this->permissions->checkAllRecords($caller, $toAnother);
        if ($mayReach !== true) {
            return $mayReach;
        }

        return $this->reads->isAuthorized($caller, $named) ? $named : ResolveInputIds::unknown('toPersonId');
    }
}
