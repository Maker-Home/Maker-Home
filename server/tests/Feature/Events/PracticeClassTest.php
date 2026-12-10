<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Requests\Calendar\ListEventsRequest;
use App\Http\Requests\EventChangeRequests\RequestEventChangeRequest;
use App\Http\Requests\EventRegistrationMessages\SendRegistrationMessageRequest;
use App\Http\Requests\Events\ResetPracticeClassRequest;
use App\Http\Requests\Registrations\ChangeEventCheckInRequest;
use App\Http\Requests\Registrations\CheckInRegistrationRequest;
use App\Http\Requests\Registrations\CreateSignatureRequestRequest;
use App\Http\Requests\Registrations\ListEventCheckInsRequest;
use App\Http\Requests\Registrations\SetRegistrationCompletionRequest;
use App\Http\Requests\Reimbursements\CreateReimbursementRequestRequest;
use App\Http\Requests\Reimbursements\ListPersonReimbursementRequestsRequest;
use App\Http\Requests\TimeEntries\ListEventTimeEntriesRequest;
use App\Http\Requests\TimeEntries\StartClassRequest;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\Practice\PracticeRoster;
use App\Services\Events\Practice\PracticeState;
use App\Services\InstructorPay\PayArrangements;
use App\Support\Events\PracticeIds;
use App\Support\InstructorPay\PayTerms;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Registrations\RegistrationSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Events\PracticeCalls;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The practice class the server serves each instructor (docs/design.md EVT-48), through the API: the full set
 * on who reaches it, as permissions are. An instructor and a person who may schedule a class each reach their
 * own; a member who teaches nothing, a key and a call with no credential are answered as an id that names
 * nothing, on a read and on a write; two instructors' presses never meet. It is listed in the list of events
 * filtered to its instructor on today, and in no other list. A practice write changes no table but the cache.
 * Each operation the card makes answers on the practice class as on a real class with the same inputs, shape
 * for shape and refusal for refusal. Then one test for each behavior: the scan's round, the walk-in code's steps,
 * a code to sign signed at the next press, a practice code's address not known, Start over and the tour, and a
 * practice id beside a real one answered as an id of none.
 */
final class PracticeClassTest extends InstructorClassActsTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [
        ListEventsRequest::class, RequestEventChangeRequest::class, SendRegistrationMessageRequest::class, ResetPracticeClassRequest::class,
        ChangeEventCheckInRequest::class, CheckInRegistrationRequest::class, CreateSignatureRequestRequest::class, ListEventCheckInsRequest::class,
        SetRegistrationCompletionRequest::class, CreateReimbursementRequestRequest::class, ListPersonReimbursementRequestsRequest::class,
        ListEventTimeEntriesRequest::class, StartClassRequest::class,
    ];

    /** Every practice path the card reads, by the id of its read. */
    private const string EVENT = '/api/v1/events/'.PracticeIds::EVENT;

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    public function test_an_instructor_and_a_person_who_may_schedule_each_reach_the_practice_class_and_nobody_else_does(): void
    {
        [, $teacher] = $this->realClass();
        $scheduler = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->courseOf($this->aClass()), $scheduler));
        foreach (['an instructor' => $teacher, 'a person who may schedule' => $scheduler] as $who => $person) {
            [, $as] = $this->signedIn(person: $person);
            $this->callOperation('GET', self::EVENT, headers: $as)->assertStatus(200)->assertJsonPath('id', PracticeIds::EVENT)->assertJsonPath('title', PracticeRoster::TITLE);
            $this->assertSame(201, $this->scan($as)->getStatusCode(), $who);
        }
        $member = $this->member(null);
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventCheckInCreate, Permission::EventsEventRosterView]);
        $callers = ['a member who teaches nothing' => $this->signedIn(person: $member)[1], 'a key' => KeysAlone::headers($key), 'no credential' => []];
        foreach ($callers as $who => $as) {
            $this->assertSame(404, $this->callOperation('GET', self::EVENT, headers: $as)->getStatusCode(), $who);
            $read = $this->callOperation('GET', self::EVENT.'/registrations', headers: $as);
            $this->assertNotSame(200, $read->getStatusCode(), $who);
            $this->assertNotSame(200, $this->scan($as)->getStatusCode(), $who);
            $this->assertSame($read->json('error.code'), $this->callOperation('GET', '/api/v1/events/'.$this->unknownId()->value.'/registrations', headers: $as)->json('error.code'), $who.' is answered as for an id of none');
        }
    }

    public function test_two_instructors_presses_never_meet(): void
    {
        [, $one] = $this->realClass();
        [, $other] = $this->realClass();
        [, $first] = $this->signedIn(person: $one);
        [, $second] = $this->signedIn(person: $other);

        $this->checkInPractice(PracticeRoster::SAMPLE, $first)->assertStatus(201);

        $this->assertNotNull($this->rowOf($this->callOperation('GET', self::EVENT.'/registrations', headers: $first), PracticeRoster::SAMPLE)['checkedInAt']);
        $this->assertNull($this->rowOf($this->callOperation('GET', self::EVENT.'/registrations', headers: $second), PracticeRoster::SAMPLE)['checkedInAt']);
        $this->checkInPractice(PracticeRoster::SAMPLE, $second)->assertStatus(201);
    }

    public function test_it_is_listed_to_its_instructor_on_today_and_in_no_other_list(): void
    {
        [$event, $teacher, , $meeting] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $today = $meeting->starts_at->format('Y-m-d');
        $mine = '/api/v1/events?instructorId='.$teacher->public_id;

        $listed = $this->callOperation('GET', $mine.'&from='.$today.'&until='.$today.'&returnTotalSize=true', headers: $as)->assertStatus(200);
        $this->assertContains(PracticeIds::EVENT, array_column($listed->json('items'), 'id'));
        $this->assertSame(count($listed->json('items')), $listed->json('totalSize'));

        $tomorrow = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $elsewhere = [
            'another day' => $mine.'&from='.$tomorrow.'&until='.$tomorrow,
            'the calendar' => '/api/v1/events?from='.$today.'&until='.$today,
            'another instructor' => '/api/v1/events?instructorId='.$this->people->withSignIn()->public_id.'&from='.$today,
            'the course\'s classes' => '/api/v1/courses/'.$this->courseOf($event)->public_id.'/events',
            'the classes taught' => '/api/v1/people/'.$teacher->public_id.'/taughtEvents',
            'the search' => '/api/v1/search?search=Practice',
        ];
        foreach ($elsewhere as $what => $uri) {
            $this->assertStringNotContainsString(PracticeIds::EVENT, (string) $this->callOperation('GET', $uri, headers: $as)->getContent(), $what);
        }
    }

    public function test_a_practice_write_changes_no_table_but_the_cache(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperation('GET', self::EVENT, headers: $as)->assertStatus(200);
        $before = $this->counts();

        foreach ($this->everyPracticeWrite($teacher) as $what => [$method, $uri, $body, $status, $list]) {
            $headers = [...$as, 'Idempotency-Key' => 'practice-'.$this->unknownId()->value];
            $answer = $list === null ? $this->callOperationFromRead($method, $uri, $body, $headers) : $this->fromRow($method, $uri, $body, $headers, $list);
            $this->assertSame($status, $answer->getStatusCode(), $what.': '.$answer->getContent());
        }

        $this->assertSame($before, $this->counts(), 'Nothing but the cache changes.');
    }

    public function test_each_operation_answers_on_the_practice_class_as_on_a_real_class(): void
    {
        [$event, $teacher, $people, $meeting] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', false, null));
        $this->ground->relist($made);
        $this->placeAgreement = $made;
        // As on the practice class, the one who waits has the new agreement left to sign, and the others have signed it.
        foreach (['sample', 'other'] as $signs) {
            $this->signAgreement($this->stored(Person::class)->whereKey($people[$signs]->person_id)->sole());
        }
        $real = new PracticeCalls('/api/v1/events/'.$event->public_id, $meeting->public_id, $this->courseOf($event)->public_id, $teacher->public_id, [
            PracticeRoster::SAMPLE => $people['sample']->public_id,
            PracticeRoster::NOT_SIGNED => $people['waiting']->public_id,
            PracticeRoster::GUESTS => $people['other']->public_id,
        ]);
        $practice = new PracticeCalls(self::EVENT, PracticeIds::MEETING, PracticeIds::COURSE, $teacher->public_id, [
            PracticeRoster::SAMPLE => PracticeRoster::registrationId(PracticeRoster::SAMPLE),
            PracticeRoster::NOT_SIGNED => PracticeRoster::registrationId(PracticeRoster::NOT_SIGNED),
            PracticeRoster::GUESTS => PracticeRoster::registrationId(PracticeRoster::GUESTS),
        ]);
        $this->callOperation('GET', self::EVENT, headers: $as)->assertStatus(200);

        foreach ($this->paritySteps() as $what => $step) {
            $realAnswer = $step($real, $as);
            $practiceAnswer = $step($practice, $as);
            $this->assertSame($realAnswer->getStatusCode(), $practiceAnswer->getStatusCode(), $what.': '.$realAnswer->getContent().' / '.$practiceAnswer->getContent());
            if ($realAnswer->getStatusCode() >= 400) {
                $this->assertSame($realAnswer->json('error.code'), $practiceAnswer->json('error.code'), $what);
            }
            $this->assertSameShape($realAnswer->getContent() === '' ? null : $realAnswer->json(), $practiceAnswer->getContent() === '' ? null : $practiceAnswer->json(), $what);
        }
    }

    public function test_the_made_limits_and_the_numbers_of_links_and_messages_refuse_alike_on_either_class(): void
    {
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::EventWalkInCode), 2);
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::RegistrationMessage), 2);
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_PERSON, 5);
        $this->settings->set(RegistrationSettings::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR, 1);
        [$event, $teacher, $people, $meeting] = $this->realClass();
        [, $practiceTeacher] = $this->realClass();
        $made = DB::transaction(fn (): Document => $this->app->make(TestAgreements::class)->create('Liability release', 'The new text.', false, null));
        $this->ground->relist($made);
        $this->placeAgreement = $made;
        $this->travelTo($meeting->starts_at->modify('+5 minutes'));
        $classes = [
            'real' => [$this->signedIn(person: $teacher)[1], '/api/v1/events/'.$event->public_id, $meeting->public_id, $people['waiting']->public_id, $people['sample']->public_id],
            'practice' => [$this->signedIn(person: $practiceTeacher)[1], self::EVENT, PracticeIds::MEETING, PracticeRoster::registrationId(PracticeRoster::NOT_SIGNED), PracticeRoster::registrationId(PracticeRoster::SAMPLE)],
        ];
        $answers = ['real' => [], 'practice' => [], 'real words' => [], 'practice words' => []];
        foreach ($classes as $which => [$as, $class, $meetingId, $waiting, $sample]) {
            $key = fn (): array => [...$as, 'Idempotency-Key' => 'practice-'.$this->unknownId()->value];
            $codes = [];
            for ($press = 0; $press < 3; $press++) {
                $codes[] = $this->callOperation('POST', $class.'/walkInCodes', null, $key());
            }
            $replies = [];
            for ($press = 0; $press < 3; $press++) {
                $replies[] = $this->callOperation('POST', '/api/v1/eventRegistrations/'.$sample.'/messages', ['text' => 'See you there.'], $key());
            }
            $arrived = $this->callOperation('POST', $class.'/checkIns', ['eventRegistrationId' => $waiting, 'meetingId' => $meetingId], $as)->assertStatus(201);
            $links = [];
            for ($press = 0; $press < 2; $press++) {
                $links[] = $this->callOperation('POST', '/api/v1/eventCheckIns/'.$arrived->json('id').'/signatureRequests', ['delivery' => 'email'], $key());
            }
            $answers[$which] = array_map(static fn (TestResponse $answer): array => [$answer->getStatusCode(), $answer->json('error.code'), $answer->headers->has('Retry-After')], [...$codes, ...$replies, ...$links]);
            $answers[$which.' words'] = [$replies[2]->json('error.message'), $links[1]->json('error.message')];
        }

        $this->assertSame([[201, null, false], [201, null, false], [429, 'overLimit', true]], array_slice($answers['practice'], 0, 3), 'The third code is past the instructor\'s number.');
        $this->assertSame($answers['real'], $answers['practice']);
        $this->assertSame($answers['real words'], $answers['practice words']);
    }

    public function test_the_kept_state_holds_its_bounds_and_still_answers_right(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $asks = PracticeState::MOST_REIMBURSEMENTS + 3;

        for ($ask = 1; $ask <= $asks; $ask++) {
            $this->callOperation('POST', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests', ['amount' => ['amount' => $ask, 'currency' => 'USD'], 'description' => 'Glue '.$ask, 'method' => 'paidOut', 'eventId' => PracticeIds::EVENT, 'receiptsBase64' => [base64_encode(self::png())]], [...$as, 'Idempotency-Key' => 'practice-'.$this->unknownId()->value])->assertStatus(201);
        }

        $listed = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests?eventId='.PracticeIds::EVENT.'&returnTotalSize=true', headers: $as)->assertStatus(200);
        $this->assertSame(PracticeState::MOST_REIMBURSEMENTS, $listed->json('totalSize'));
        $this->assertSame('Glue '.$asks, $listed->json('items.0.description'), 'The newest is kept.');
        $this->assertSame('Glue 4', $listed->json('items.'.(PracticeState::MOST_REIMBURSEMENTS - 1).'.description'), 'The oldest are dropped.');
        $kept = Cache::get('practiceClass:'.$teacher->public_id);
        $this->assertIsArray($kept);
        $this->assertCount(PracticeState::MOST_REIMBURSEMENTS, $kept['reimbursements']);
        $this->assertLessThanOrEqual(PracticeState::MOST_BYTES, strlen((string) json_encode($kept)));
        $this->callOperationFromRead('DELETE', '/api/v1/reimbursementRequests/'.$listed->json('items.0.id'), null, [...$as, 'If-Match' => (string) $listed->json('items.0.etag')])->assertStatus(200)->assertJsonPath('state', 'withdrawn');
    }

    public function test_words_shaped_as_a_practice_id_in_a_field_that_names_no_id_are_no_practice_call(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);

        $mine = '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests';

        $this->callOperation('GET', $mine.'?cursor='.PracticeIds::EVENT, headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('GET', $mine.'?eventId='.PracticeIds::EVENT.'&cursor='.PracticeIds::EVENT, headers: $as)->assertStatus(200);
    }

    public function test_a_scan_gives_the_card_s_answers_in_turn_and_round_again(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);

        $answers = [];
        for ($press = 0; $press < 8; $press++) {
            $scanned = $this->scan($as);
            $answers[] = [$scanned->getStatusCode(), $scanned->json('error.code')];
        }

        $this->assertSame([[201, null], [409, 'alreadyCheckedIn'], [201, null], [422, 'registrationNotValid'], [422, 'registrationNotValid'], [422, 'notRegistered'], [422, 'credentialNotAccepted'], [409, 'alreadyCheckedIn']], $answers);
    }

    public function test_an_event_walk_in_code_is_paid_for_at_the_next_press_and_its_person_joins_at_the_one_after(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);

        $made = $this->callOperation('POST', self::EVENT.'/walkInCodes', null, [...$as, 'Idempotency-Key' => 'practice-walk-in-1234'])->assertStatus(201)->assertJsonPath('status', 'open');
        $this->assertIsString($made->json('secret'));
        $this->scan($as);
        $this->callOperation('GET', self::EVENT.'/walkInCodes', headers: $as)->assertJsonPath('items.0.status', 'paying');
        $this->assertNotContains(PracticeRoster::registrationId(PracticeRoster::WALK_IN), array_column($this->callOperation('GET', self::EVENT.'/registrations', headers: $as)->json('items'), 'id'));
        $this->scan($as);

        $this->callOperation('GET', self::EVENT.'/walkInCodes', headers: $as)->assertJsonPath('items.0.status', 'used')->assertJsonPath('items.0.registrations.0.id', PracticeRoster::registrationId(PracticeRoster::WALK_IN));
        $this->assertContains(PracticeRoster::registrationId(PracticeRoster::WALK_IN), array_column($this->callOperation('GET', self::EVENT.'/registrations', headers: $as)->json('items'), 'id'));
    }

    public function test_a_code_to_sign_is_signed_at_the_next_press_and_its_person_is_checked_in(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $arrived = $this->checkInPractice(PracticeRoster::NOT_SIGNED, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);

        $this->callOperation('POST', '/api/v1/eventCheckIns/'.$arrived->json('id').'/signatureRequests', ['delivery' => 'code'], [...$as, 'Idempotency-Key' => 'practice-sign-12345'])->assertStatus(201)->assertJsonPath('status', 'open');
        $waiting = $this->rowOf($this->callOperation('GET', self::EVENT.'/registrations', headers: $as), PracticeRoster::NOT_SIGNED);
        $this->assertNull($waiting['checkedInAt']);
        $this->checkInPractice(PracticeRoster::SAMPLE, $as)->assertStatus(201);

        $row = $this->rowOf($this->callOperation('GET', self::EVENT.'/registrations', headers: $as), PracticeRoster::NOT_SIGNED);
        $this->assertIsString($row['checkedInAt']);
        $this->assertSame([], $row['toSign']);
        $this->callOperation('GET', self::EVENT.'/signatureRequests', headers: $as)->assertJsonPath('items.0.status', 'signed');
    }

    public function test_a_practice_code_s_address_opened_by_anyone_is_a_code_not_known(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $made = $this->callOperation('POST', self::EVENT.'/walkInCodes', null, [...$as, 'Idempotency-Key' => 'practice-walk-in-5678'])->assertStatus(201);
        $unknown = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$this->unknownId()->value.'?secret='.urlencode((string) $made->json('secret')));

        foreach (['nobody' => [], 'its instructor' => $as] as $who => $by) {
            $read = $this->callOperation('GET', '/api/v1/eventWalkInCodes/'.$made->json('id').'?secret='.urlencode((string) $made->json('secret')), headers: $by);
            $this->assertSame([$unknown->getStatusCode(), $unknown->json('error.code')], [$read->getStatusCode(), $read->json('error.code')], $who);
        }
    }

    public function test_start_over_forgets_what_was_pressed_and_the_tour_sets_every_control_on_the_card(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkInPractice(PracticeRoster::SAMPLE, $as)->assertStatus(201);

        $this->callOperation('POST', self::EVENT.'/reset', null, $as)->assertStatus(200)->assertJsonPath('meetings.0.checkedInCount', 0);
        $toured = $this->callOperation('POST', self::EVENT.'/reset', ['forTour' => true], $as)->assertStatus(200);

        $toured->assertJsonPath('meetings.0.checkedInCount', 1)->assertJsonPath('meetings.0.guestsCheckedInCount', 3);
        $roster = $this->callOperation('GET', self::EVENT.'/registrations', headers: $as);
        $this->assertNotNull($this->rowOf($roster, PracticeRoster::GUESTS)['checkedInAt']);
        $this->assertNull($this->rowOf($roster, PracticeRoster::SAMPLE)['checkedInAt']);
        $this->callOperation('GET', self::EVENT.'/checkIns', headers: $as)->assertJsonCount(2, 'items');
        $this->callOperation('GET', self::EVENT.'/walkInCodes', headers: $as)->assertJsonCount(0, 'items');
        $this->callOperation('GET', self::EVENT.'/timeEntries', headers: $as)->assertJsonCount(1, 'items')->assertJsonPath('items.0.startedAt', null);
        $this->scan($as)->assertStatus(422)->assertJsonPath('error.code', 'notRegistered')->assertJsonPath('error.seatFree', true);
        [$other] = $this->realClass();
        $this->callOperation('POST', '/api/v1/events/'.$other->public_id.'/reset', null, $as)->assertStatus(403);
        $this->teach($other, [$teacher]);
        $this->callOperation('POST', '/api/v1/events/'.$other->public_id.'/reset', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_the_state_ends_with_the_day(): void
    {
        [, $teacher] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->checkInPractice(PracticeRoster::SAMPLE, $as)->assertStatus(201);

        $this->travel(1)->days();
        [, $as] = $this->signedIn(person: $teacher);

        $this->assertNull($this->rowOf($this->callOperation('GET', self::EVENT.'/registrations', headers: $as), PracticeRoster::SAMPLE)['checkedInAt']);
    }

    public function test_a_practice_id_beside_a_real_one_is_answered_as_an_id_of_none(): void
    {
        [$event, $teacher, $people, $meeting] = $this->realClass();
        [, $as] = $this->signedIn(person: $teacher);

        $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['eventRegistrationId' => PracticeRoster::registrationId(PracticeRoster::SAMPLE), 'meetingId' => $meeting->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', self::EVENT.'/checkIns', ['eventRegistrationId' => $people['sample']->public_id, 'meetingId' => PracticeIds::MEETING], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields', ['eventRegistrationId' => 'Nothing with this id could be found.']);
        $mixed = $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$people['sample']->public_id.'/noShows/'.PracticeIds::MEETING, null, $as);
        $none = $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$people['sample']->public_id.'/noShows/'.$this->unknownId()->value, null, $as);
        $this->assertSame([$none->getStatusCode(), $none->json('error.code')], [$mixed->getStatusCode(), $mixed->json('error.code')]);
        $this->callOperation('PATCH', self::EVENT, ['title' => 'Mine now'], $as)->assertStatus(403);
    }

    /**
     * A real class today, of a course that grants a certification, for everyone, timed, with its instructor, a
     * member in good standing, and three people registered, the clock five minutes after its meeting starts.
     *
     * @return array{0: Event, 1: Person, 2: array{sample: Registration, other: Registration, waiting: Registration}, 3: EventMeeting}
     */
    private function realClass(): array
    {
        $event = $this->aClass(3);
        $this->certificationOf($this->courseOf($event));
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $this->assertTrue($this->app->make(PayArrangements::class)->setForEvent($event, new PayTerms(PayArrangementType::Hourly, $this->money(2500), hours: PaidHours::Taught), null));
        $people = ['sample' => $this->registered($event), 'other' => $this->registered($event), 'waiting' => $this->registered($event)];
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at->modify('+5 minutes'));

        return [$event, $teacher, $people, $meeting];
    }

    /**
     * Check a person of the practice class in by name.
     *
     * @param  string  $key  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function checkInPractice(string $key, array $as): TestResponse
    {
        return $this->callOperation('POST', self::EVENT.'/checkIns', ['eventRegistrationId' => PracticeRoster::registrationId($key), 'meetingId' => PracticeIds::MEETING], $as);
    }

    /**
     * Press Scan a code on the practice class, with a badge's code.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function scan(array $as): TestResponse
    {
        return $this->callOperation('POST', self::EVENT.'/checkIns', ['credential' => '0004417832', 'meetingId' => PracticeIds::MEETING], $as);
    }

    /**
     * One person's row of the practice class's roster.
     *
     * @param  TestResponse<Response>  $roster  The roster.
     * @param  string  $key  The person.
     * @return array<string, mixed>
     */
    private function rowOf(TestResponse $roster, string $key): array
    {
        foreach ((array) $roster->json('items') as $row) {
            if (is_array($row) && $row['id'] === PracticeRoster::registrationId($key)) {
                return $row;
            }
        }
        $this->fail('The roster has no row of '.$key.'.');
    }

    /**
     * Every write the card makes on the practice class, in an order that each answers as it would on a class,
     * with the status it answers.
     *
     * @param  Person  $teacher  Who teaches.
     * @return array<string, array{0: string, 1: string, 2: ?array<string, mixed>, 3: int, 4: ?string}> Each with the list whose row's tag it sends in `If-Match`, where it takes one of a record with no read of its own.
     */
    private function everyPracticeWrite(Person $teacher): array
    {
        $sample = PracticeRoster::registrationId(PracticeRoster::SAMPLE);
        $waiting = PracticeRoster::checkInId(PracticeRoster::NOT_SIGNED);

        return [
            'Check in' => ['POST', self::EVENT.'/checkIns', ['eventRegistrationId' => $sample, 'meetingId' => PracticeIds::MEETING], 201, null],
            'arrive waiting' => ['POST', self::EVENT.'/checkIns', ['eventRegistrationId' => PracticeRoster::registrationId(PracticeRoster::NOT_SIGNED), 'meetingId' => PracticeIds::MEETING], 201, null],
            'Late' => ['PATCH', '/api/v1/eventCheckIns/'.PracticeRoster::checkInId(PracticeRoster::SAMPLE), ['late' => true], 200, self::EVENT.'/checkIns'],
            'Show code to sign' => ['POST', '/api/v1/eventCheckIns/'.$waiting.'/signatureRequests', ['delivery' => 'code'], 201, null],
            'No-show' => ['PUT', '/api/v1/eventRegistrations/'.PracticeRoster::registrationId(PracticeRoster::PHOTO).'/noShows/'.PracticeIds::MEETING, null, 200, null],
            'Clear the no-show' => ['DELETE', '/api/v1/eventRegistrations/'.PracticeRoster::registrationId(PracticeRoster::PHOTO).'/noShows/'.PracticeIds::MEETING, null, 200, null],
            'Mark completed' => ['PUT', '/api/v1/eventRegistrations/'.$sample.'/completion', ['status' => 'completed'], 200, self::EVENT.'/registrations'],
            'Undo completed' => ['DELETE', '/api/v1/eventRegistrations/'.$sample.'/completion', null, 200, self::EVENT.'/registrations'],
            'Add a walk-in' => ['POST', self::EVENT.'/walkInCodes', null, 201, null],
            'Start class' => ['POST', '/api/v1/eventMeetings/'.PracticeIds::MEETING.'/timeEntries/'.$teacher->public_id.'/start', null, 200, null],
            'Ask to cancel' => ['POST', self::EVENT.'/changeRequests', ['type' => 'cancel', 'reason' => 'Practice'], 201, null],
            'Withdraw' => ['DELETE', '/api/v1/eventChangeRequests/'.PracticeIds::numbered('Change', 1), null, 200, self::EVENT.'/changeRequests'],
            'Message the class' => ['POST', self::EVENT.'/message', ['subject' => 'Practice', 'body' => 'Practice words.', 'channels' => ['email']], 201, null],
            'Reply' => ['POST', '/api/v1/eventRegistrations/'.PracticeRoster::registrationId(PracticeRoster::WROTE).'/messages', ['text' => 'Yes, bring them.'], 201, null],
            'Links' => ['PUT', self::EVENT.'/links', ['links' => [['title' => 'Slides', 'address' => 'https://example.org/slides']]], 200, null],
            'Edit the course' => ['PATCH', '/api/v1/courses/'.PracticeIds::COURSE.'/text', ['description' => 'Practice words.'], 200, null],
            'Ask for a reimbursement' => ['POST', '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests', ['amount' => ['amount' => 100, 'currency' => 'USD'], 'description' => 'Glue', 'method' => 'paidOut', 'eventId' => PracticeIds::EVENT, 'receiptsBase64' => [base64_encode(self::png())]], 201, null],
            'Withdraw the reimbursement' => ['DELETE', '/api/v1/reimbursementRequests/'.PracticeIds::numbered('Reimburse', 1), null, 200, '/api/v1/people/'.$teacher->public_id.'/reimbursementRequests?eventId='.PracticeIds::EVENT],
            'Undo the check-in' => ['DELETE', '/api/v1/eventCheckIns/'.PracticeRoster::checkInId(PracticeRoster::SAMPLE), null, 204, self::EVENT.'/checkIns'],
            'End class' => ['POST', '/api/v1/eventMeetings/'.PracticeIds::MEETING.'/timeEntries/'.$teacher->public_id.'/end', null, 200, null],
            'Submit attendance' => ['POST', self::EVENT.'/submitAttendance', null, 200, null],
            'Start over' => ['POST', self::EVENT.'/reset', ['forTour' => true], 200, null],
        ];
    }

    /**
     * Call a write with `If-Match` set to the tag of its record's row in the list that gives it, as the card
     * sends it for a record with no read of its own: the row whose id is the last id of the write's path.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The write's path.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $list  The list that gives the record's row.
     * @return TestResponse<Response>
     */
    private function fromRow(string $method, string $uri, ?array $body, array $as, string $list): TestResponse
    {
        $id = (string) preg_replace('~^/api/v1/[A-Za-z]+/([A-Za-z0-9]{22}).*$~', '$1', $uri);
        $tag = collect((array) $this->callOperation('GET', $list, headers: $as)->json('items'))->firstWhere('id', $id)['etag'] ?? null;

        return $this->callOperation($method, $uri, $body, [...$as, 'If-Match' => (string) $tag]);
    }

    /**
     * The steps of the comparison, each one call made the same way on either class.
     *
     * @return array<string, \Closure(PracticeCalls, array<string, string>): TestResponse<Response>>
     */
    private function paritySteps(): array
    {
        $key = fn (array $as): array => [...$as, 'Idempotency-Key' => 'practice-'.$this->unknownId()->value];
        $checkIn = fn (PracticeCalls $on, string $who, array $as): TestResponse => $this->callOperation('POST', $on->event.'/checkIns', ['eventRegistrationId' => $on->registrations[$who], 'meetingId' => $on->meeting], $as);
        $checkInOf = fn (PracticeCalls $on, string $who, array $as): string => (string) collect((array) $this->callOperation('GET', $on->event.'/checkIns', headers: $as)->json('items'))->firstWhere('eventRegistrationId', $on->registrations[$who])['id'];

        return [
            'readEvent' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event, headers: $as),
            'listEventRegistrations' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/registrations', headers: $as),
            'checkInRegistration' => fn (PracticeCalls $on, array $as): TestResponse => $checkIn($on, PracticeRoster::SAMPLE, $as),
            'a second check-in' => fn (PracticeCalls $on, array $as): TestResponse => $checkIn($on, PracticeRoster::SAMPLE, $as),
            'malformed input' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', $on->event.'/checkIns', ['eventRegistrationId' => $on->registrations[PracticeRoster::SAMPLE], 'meetingId' => $on->meeting, 'late' => 'often'], $as),
            'a check-in waiting to sign' => fn (PracticeCalls $on, array $as): TestResponse => $checkIn($on, PracticeRoster::NOT_SIGNED, $as),
            'listEventCheckIns' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/checkIns?meetingId='.$on->meeting, headers: $as),
            'createSignatureRequest' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', '/api/v1/eventCheckIns/'.$checkInOf($on, PracticeRoster::NOT_SIGNED, $as).'/signatureRequests', ['delivery' => 'code'], $key($as)),
            'listEventSignatureRequests' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/signatureRequests', headers: $as),
            'createEventWalkInCode' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', $on->event.'/walkInCodes', null, $key($as)),
            'listEventWalkInCodes' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/walkInCodes', headers: $as),
            'startClass' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', '/api/v1/eventMeetings/'.$on->meeting.'/timeEntries/'.$on->teacher.'/start', null, $as),
            'listEventTimeEntries' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/timeEntries', headers: $as),
            'listEventCheckInTablets' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/checkInTablets', headers: $as),
            'requestEventChange' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', $on->event.'/changeRequests', ['type' => 'cancel', 'reason' => 'Ill'], $key($as)),
            'a second change request' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', $on->event.'/changeRequests', ['type' => 'cancel', 'reason' => 'Ill'], $key($as)),
            'listEventChangeRequests' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', $on->event.'/changeRequests', headers: $as),
            'markRegistrationNoShow' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('PUT', '/api/v1/eventRegistrations/'.$on->registrations[PracticeRoster::GUESTS].'/noShows/'.$on->meeting, null, $as),
            'setRegistrationCompletion' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('PUT', '/api/v1/eventRegistrations/'.$on->registrations[PracticeRoster::SAMPLE].'/completion', ['status' => 'completed'], $as, $on->event.'/registrations'),
            'completion of a person not here' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('PUT', '/api/v1/eventRegistrations/'.$on->registrations[PracticeRoster::GUESTS].'/completion', ['status' => 'completed'], $as, $on->event.'/registrations'),
            'changeEventCheckIn' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('PATCH', '/api/v1/eventCheckIns/'.$checkInOf($on, PracticeRoster::SAMPLE, $as), ['leftEarly' => true], $as, $on->event.'/checkIns'),
            'setEventLinks' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperationFromRead('PUT', $on->event.'/links', ['links' => [['title' => 'Slides', 'address' => 'https://example.org/slides']]], $as),
            'changeCourseText' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$on->course.'/text', ['description' => 'New words'], $as),
            'readCourse' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', '/api/v1/courses/'.$on->course, headers: $as),
            'sendEventMessage' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', $on->event.'/message', ['subject' => 'Bring safety glasses', 'body' => 'We start at ten sharp.', 'channels' => ['email']], $key($as)),
            'sendRegistrationMessage' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', '/api/v1/eventRegistrations/'.$on->registrations[PracticeRoster::SAMPLE].'/messages', ['text' => 'Hello'], $key($as)),
            'listEventRegistrationMessages' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', '/api/v1/eventRegistrations/'.$on->registrations[PracticeRoster::SAMPLE].'/messages', headers: $as),
            'createReimbursementRequest' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$on->teacher.'/reimbursementRequests', ['amount' => ['amount' => 100, 'currency' => 'USD'], 'description' => 'Glue', 'method' => 'paidOut', 'eventId' => basename($on->event), 'receiptsBase64' => [base64_encode(self::png())]], $key($as)),
            'listPersonReimbursementRequests' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperation('GET', '/api/v1/people/'.$on->teacher.'/reimbursementRequests?eventId='.basename($on->event), headers: $as),
            'withdrawReimbursementRequest' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('DELETE', '/api/v1/reimbursementRequests/'.$this->callOperation('GET', '/api/v1/people/'.$on->teacher.'/reimbursementRequests?eventId='.basename($on->event), headers: $as)->json('items.0.id'), null, $as, '/api/v1/people/'.$on->teacher.'/reimbursementRequests?eventId='.basename($on->event)),
            'withdrawEventChangeRequest' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('DELETE', '/api/v1/eventChangeRequests/'.$this->callOperation('GET', $on->event.'/changeRequests', headers: $as)->json('items.0.id'), null, $as, $on->event.'/changeRequests'),
            'removeEventCheckIn' => fn (PracticeCalls $on, array $as): TestResponse => $this->fromRow('DELETE', '/api/v1/eventCheckIns/'.$checkInOf($on, PracticeRoster::SAMPLE, $as), null, $as, $on->event.'/checkIns'),
            'submitEventAttendance' => fn (PracticeCalls $on, array $as): TestResponse => $this->callOperationFromRead('POST', $on->event.'/submitAttendance', null, $as),
            'a check-in after Submit' => fn (PracticeCalls $on, array $as): TestResponse => $checkIn($on, PracticeRoster::GUESTS, $as),
        ];
    }

    /**
     * Hold two answers to one shape: the same fields at every depth, and the same type where both hold a value; a
     * list's items are held to each other's shape where both have one.
     *
     * @param  array<mixed>|string|int|float|bool|null  $real  The answer on the real class, as decoded JSON.
     * @param  array<mixed>|string|int|float|bool|null  $practice  The answer on the practice class, as decoded JSON.
     * @param  string  $where  Where in the answer, for the message.
     */
    private function assertSameShape(mixed $real, mixed $practice, string $where): void
    {
        if ($real === null || $practice === null) {
            return;
        }
        if (is_array($real) && is_array($practice) && array_is_list($real) && array_is_list($practice)) {
            if ($real !== [] && $practice !== []) {
                $this->assertSameShape($real[0], $practice[0], $where.'[0]');
            }

            return;
        }
        if (is_array($real) && is_array($practice)) {
            $fields = array_keys($real);
            $theirs = array_keys($practice);
            sort($fields);
            sort($theirs);
            $this->assertSame($fields, $theirs, $where.' has the same fields');
            foreach ($real as $field => $value) {
                if ($field !== 'etag') {
                    $this->assertSameShape($value, $practice[$field], $where.'.'.$field);
                }
            }

            return;
        }
        $this->assertSame(get_debug_type($real), get_debug_type($practice), $where.' has the same type');
    }

    /**
     * How many rows each table of the database holds but the cache's and its locks', and the stored log, which
     * hold working state that every call writes.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND table_name NOT IN ('cache', 'cache_locks', 'log_entries') ORDER BY table_name") as $table) {
            $name = (string) $table->table_name;
            $counts[$name] = (int) DB::table($name)->count();
        }

        return $counts;
    }
}
