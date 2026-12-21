<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Support\Sessions\SessionSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What an instructor has read of each thread (docs/design.md EVT-46): opening a thread marks it read to the
 * person who opened it, so the roster counts as unread only the person's side's messages written since, never
 * the reader's own, and another instructor's count is their own. The roster's row says what the newest message's
 * writer was and its first line. And when check-in at a session opens, which its read answers (EVT-9).
 */
final class RegistrationMessageReadMarkTest extends AttendanceTestCase
{
    public function test_opening_a_thread_marks_it_read_to_that_instructor_alone_and_a_repeat_changes_nothing(): void
    {
        $session = $this->aClass();
        [$first, $second] = [$this->people->withSignIn(), $this->people->withSignIn()];
        $this->teach($session, [$first, $second]);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        [, $asPerson] = $this->signedIn(person: $person);
        [, $asFirst] = $this->signedIn(person: $first);
        [, $asSecond] = $this->signedIn(person: $second);
        $this->send($registration, $asPerson, "Can I bring my own wood?\nIt is pine.")->assertStatus(201);
        $this->send($registration, $asFirst, 'Yes, bring it.')->assertStatus(201);

        $row = $this->rowOf($session, $registration, $asFirst);
        $this->assertSame([2, 1, 'instructor', 'Yes, bring it.'], [$row['messageCount'], $row['unreadMessageCount'], $row['lastMessageWrittenAs'], $row['lastMessageExcerpt']], 'The instructor\'s own message is never unread to them.');

        $this->mark($registration, $asFirst)->assertStatus(204);
        $this->mark($registration, $asFirst)->assertStatus(204);

        $this->assertSame(0, $this->rowOf($session, $registration, $asFirst)['unreadMessageCount']);
        $this->assertSame(1, $this->rowOf($session, $registration, $asSecond)['unreadMessageCount'], 'The other instructor has not read it.');
        $this->assertSame(1, DB::table('registration_message_read_marks')->where('registration_id', $registration->id)->count(), 'A repeat keeps one mark.');
        $this->travel(1)->minutes();
        $this->send($registration, $asPerson, str_repeat('Long words ', 20))->assertStatus(201);
        $row = $this->rowOf($session, $registration, $asFirst);
        $this->assertSame([1, 'student'], [$row['unreadMessageCount'], $row['lastMessageWrittenAs']], 'A message written since is unread.');
        $this->assertSame(120, mb_strlen((string) $row['lastMessageExcerpt']));
    }

    public function test_another_person_s_registration_is_answered_as_none_and_a_key_alone_marks_nothing(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->send($registration, $this->signedIn(person: $person)[1], 'Hello?')->assertStatus(201);
        [, $stranger] = $this->signedIn();

        $theirs = $this->mark($registration, $stranger);
        $none = $this->callOperation('PUT', '/api/v1/registrations/'.$this->unknownId()->value.'/messages/readMark', null, $stranger);
        $this->assertSame([$none->status(), $none->json('error.code')], [$theirs->status(), $theirs->json('error.code')], 'Another person\'s registration is answered as one that does not exist.');
        $this->assertGreaterThanOrEqual(400, $theirs->status());
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsRosterView, Permission::EventsRegistrationMessageView]));
        $this->mark($registration, $key)->assertStatus(204);
        $this->assertSame(0, DB::table('registration_message_read_marks')->where('registration_id', $registration->id)->count(), 'Neither marked anything.');
        $this->assertSame(0, $this->rowOf($session, $registration, $key)['unreadMessageCount'], 'Nothing is unread to a key alone.');
        $this->assertSame(1, $this->rowOf($session, $registration, $this->signedIn(person: $teacher)[1])['unreadMessageCount']);
    }

    public function test_check_in_opens_the_organization_s_minutes_before_the_start_whether_an_early_one_is_refused_or_not(): void
    {
        $session = $this->aClass();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $opens = fn (): int => (new \DateTimeImmutable((string) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('checkInOpensAt')))->getTimestamp();

        $this->assertSame($session->starts_at->getTimestamp() - 60 * SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES, $opens());
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_MINUTES, 20);
        $this->assertSame($session->starts_at->getTimestamp() - 20 * 60, $opens());
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_REFUSED, true);
        $this->assertSame($session->starts_at->getTimestamp() - 20 * 60, $opens(), 'Refused outright, it is the moment from which one is taken at all.');
    }

    /**
     * Mark a registration's thread read.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, array $as): TestResponse
    {
        return $this->callOperation('PUT', '/api/v1/registrations/'.$registration->public_id.'/messages/readMark', null, $as);
    }

    /**
     * Write a message about a registration.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $text  What to say.
     * @return TestResponse<Response>
     */
    private function send(Registration $registration, array $as, string $text): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/registrations/'.$registration->public_id.'/messages', ['text' => $text], [...$as, 'Idempotency-Key' => 'message-'.self::idempotencyKey()]);
    }

    /**
     * A registration's row of its session's roster, as a caller is given it.
     *
     * @param  Session  $session  The session.
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function rowOf(Session $session, Registration $registration, array $as): array
    {
        $rows = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');
        foreach ($rows as $row) {
            if (is_array($row) && $row['id'] === $registration->public_id) {
                return $row;
            }
        }
        $this->fail('The roster has no row of the registration.');
    }
}
