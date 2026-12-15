<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * A change and a withdrawal of a request for a class take the tag of its row in its person's requests
 * (docs/design.md API-26, EVT-17), the clock stopped: each is refused from a tag another's change moved past,
 * with nothing written and no audit entry, and taken from the current one, answering the request with its new
 * version. Its person withdraws it.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SessionRequestTagsTest extends SessionRequestsTestCase
{
    use GuardedWrites;

    public function test_each_write_of_a_request_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $asAdmin] = $this->sessionsAdmin();
        $asked = function (string $method, ?array $body, bool $byPerson = false): \Closure {
            return function () use ($method, $body, $byPerson): array {
                [$person, $as] = $this->signedIn();
                $id = (string) $this->ask($person, ['programId' => $this->program()->id, 'weekdays' => ['monday']], $as)->assertStatus(201)->json('id');

                return [
                    'method' => $method,
                    'uri' => '/api/v1/sessionRequests/'.$id,
                    'body' => $body,
                    'meanwhile' => function () use ($person): void {
                        DB::transaction(function () use ($person): void {
                            $stored = $this->stored(Person::class)->whereKey($person->id)->firstOrFail();
                            $stored->display_name = 'Renamed '.bin2hex(random_bytes(3));
                            $stored->save();
                        });
                    },
                    'stored' => static fn (): mixed => DB::table('session_requests')->where('public_id', $id)->first(),
                    ...($byPerson ? ['as' => $as] : []),
                ];
            };
        };

        $this->assertStaleRefusedAndCurrentTakenAsSent([
            'changeSessionRequest' => $asked('PATCH', ['weekdays' => ['friday']]),
            'withdrawSessionRequest' => $asked('DELETE', null, true),
        ], $asAdmin);
    }
}
