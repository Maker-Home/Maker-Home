<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Support\Sessions\CategoryDetails;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A draft or a private session at its public reads and writes (docs/design.md SEC-10, EVT-2, EVT-26, PAY-67): a
 * caller who does not read every session is refused naming `events.session.view`, by the session's read, buying seats
 * and joining its waitlist alike; the photo of a person who teaches it is not found to them, for a person and
 * for nobody alike, so it tells nothing of a person. A caller who reads every session reads it, and is answered that it is not found where they buy or join
 * it, as before. An id that names no session is not found to everyone, since anyone reads the calendar. On an
 * session the caller may read, a person not named as its instructor is not found. Who may be given a session is
 * a permission, so this part has its full set, the clock stopped.
 */
final class HiddenSessionRefusedTest extends SessionsTestCase
{
    private CategoryDetails $category;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->category = $this->ground->category();
    }

    public function test_a_draft_and_a_private_event_are_refused_at_every_public_read_and_write_naming_the_permission(): void
    {
        $draft = $this->event('Draft night', publish: false);
        $private = $this->event('Private booking', ['private' => true], publish: false);
        [, $member] = $this->signedIn(person: $this->membered());

        foreach (['a visitor' => [], 'a member' => $member] as $who => $headers) {
            foreach (['draft' => $draft, 'private' => $private] as $what => $session) {
                $bodies = [];
                $photo = $this->photo($session, $this->membered()->public_id, $headers);
                $this->assertSame(404, $photo->getStatusCode(), "{$who}, {$what}, a photo of a person: ".$photo->getContent());
                foreach ($this->calls($session, $headers) as $call => $response) {
                    $this->assertSame(403, $response->getStatusCode(), "{$who}, {$what}, {$call}: ".$response->getContent());
                    $response->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionView->value);
                    $bodies[] = json_encode(array_diff_key((array) $response->json('error'), ['requestId' => true]));
                }
                $this->assertCount(1, array_unique($bodies), "{$who}, {$what}: every read and write is refused in the same words.");
            }
        }
    }

    public function test_a_caller_who_reads_every_event_reads_a_draft_and_is_told_its_seats_and_waitlist_are_not_found(): void
    {
        $draft = $this->event('Draft night', publish: false);
        [, $reader] = $this->signedIn([Permission::EventsSessionView]);

        $this->callOperation('GET', '/api/v1/sessions/'.$draft->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('id', $draft->public_id);
        $this->buy($draft, $reader)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->join($draft, $reader)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_an_id_that_names_no_event_is_not_found_to_everyone(): void
    {
        [, $member] = $this->signedIn(person: $this->membered());
        [, $reader] = $this->signedIn([Permission::EventsSessionView]);
        $none = $this->unknownId()->value;

        foreach (['a visitor' => [], 'a member' => $member, 'a reader of every event' => $reader] as $who => $headers) {
            $this->callOperation('GET', '/api/v1/sessions/'.$none, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->callOperation('POST', '/api/v1/sessions/'.$none.'/purchases', $headers === [] ? $this->visitor() : [], [...$headers, 'Idempotency-Key' => 'buy-'.$this->unknownId()->value])->assertStatus(404);
            $this->callOperation('POST', '/api/v1/sessions/'.$none.'/waitlistEntries', $headers === [] ? ['email' => $this->visitor()['email']] : [], [...$headers, 'Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(404);
        }
    }

    public function test_on_an_event_the_caller_may_read_a_person_not_named_as_its_instructor_is_not_found(): void
    {
        $open = $this->event('Open night');
        $person = $this->membered();

        $this->photo($open, $person->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->photo($open, $this->unknownId()->value)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Every public read and write of a session that refuses a caller naming the permission, by one caller.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return array<string, TestResponse<Response>>
     */
    private function calls(Session $session, array $headers): array
    {
        return [
            'the read' => $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers),
            'buying seats' => $this->buy($session, $headers),
            'joining the waitlist' => $this->join($session, $headers),
        ];
    }

    /**
     * A session in the test's category a week on.
     *
     * @param  string  $title  Its title.
     * @param  array<string, mixed>  $details  Any other facts, as the sessions fixture takes them.
     * @param  bool  $publish  Whether it is published.
     */
    private function event(string $title, array $details = [], bool $publish = true): Session
    {
        return $this->sessions->event($title, [$this->category], self::elsewhere(), $this->at(7), ['registration' => SessionRegistration::None, ...$details], publish: $publish);
    }

    /**
     * A member in good standing.
     */
    private function membered(): Person
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);

        return $person;
    }

    /**
     * What a visitor types to buy a seat.
     *
     * @return array{name: string, email: string}
     */
    private function visitor(): array
    {
        $tail = bin2hex(random_bytes(4));

        return ['name' => "Sample Buyer {$tail}", 'email' => "buyer-{$tail}@example.org"];
    }

    /**
     * Read the photo an instructor of a session gave.
     *
     * @param  Session  $session  The session.
     * @param  string  $personId  The person's id.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function photo(Session $session, string $personId, array $headers = []): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/instructors/'.$personId.'/photo', headers: $headers);
    }

    /**
     * Buy a seat at a session, as a visitor or as the person signed in.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function buy(Session $session, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/purchases', $headers === [] ? $this->visitor() : [], [...$headers, 'Idempotency-Key' => 'buy-'.$this->unknownId()->value]);
    }

    /**
     * Join a session's waitlist, as a visitor or as the person signed in.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function join(Session $session, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', $headers === [] ? ['email' => $this->visitor()['email']] : [], [...$headers, 'Idempotency-Key' => 'join-'.$this->unknownId()->value]);
    }
}
