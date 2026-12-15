<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * The approval, the decline and the withdrawal of a request to move or cancel a class take its tag
 * (docs/design.md API-26, EVT-11), the clock stopped: each is refused from a tag another's change moved past,
 * with nothing written and no audit entry, and taken from the current one, answering the request with its new
 * tag. The instructor who asked withdraws it.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SessionChangeRequestTagsTest extends SessionChangeRequestsTestCase
{
    use GuardedWrites;

    public function test_each_decision_on_a_request_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn([Permission::EventsSessionChangeRequestApprove, Permission::EventsSessionChangeRequestDecline, Permission::EventsSessionChangeRequestView, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $asked = function (string $method, string $suffix, ?array $body, bool $byTeacher = false): \Closure {
            return function () use ($method, $suffix, $body, $byTeacher): array {
                [$session, $teacher] = $this->taughtClass();
                [, $asTeacher] = $this->signedIn(person: $teacher);
                $id = (string) $this->ask($session, ['type' => 'cancel', 'reason' => 'I am away.'], [...$asTeacher, 'Idempotency-Key' => 'ask-'.$this->unknownId()->value])->assertStatus(201)->json('id');

                return [
                    'method' => $method,
                    'uri' => '/api/v1/sessionChangeRequests/'.$id.$suffix,
                    'body' => $body,
                    'meanwhile' => function () use ($teacher): void {
                        DB::transaction(function () use ($teacher): void {
                            $person = $this->stored(Person::class)->whereKey($teacher->id)->firstOrFail();
                            $person->display_name = 'Renamed '.bin2hex(random_bytes(3));
                            $person->save();
                        });
                    },
                    'stored' => static fn (): mixed => DB::table('session_change_requests')->where('public_id', $id)->first(),
                    ...($byTeacher ? ['as' => $asTeacher] : []),
                ];
            };
        };

        $this->assertStaleRefusedAndCurrentTakenAsSent([
            'approveSessionChangeRequest' => $asked('POST', '/approve', []),
            'declineSessionChangeRequest' => $asked('POST', '/decline', ['reason' => 'We need the class that week.']),
            'withdrawSessionChangeRequest' => $asked('DELETE', '', null, true),
        ], $as);
    }
}
