<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Agreements\AgreementBook;
use App\Services\Events\EventBook;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Events\EventInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the calendar answers about registering (docs/design.md EVT-3, EVT-7, EVT-12; proposals N3 and N5 of
 * the plan): every caller is given an event's terms; a signed-in caller is told whether they are registered,
 * whether they may register, and what is missing, in the very code and words registerForEvent then refuses
 * with, so a screen never promises what registering refuses; a visitor is told none of the three; the list
 * keeps to the caller's own where asked; and createEvent and changeEvent take the terms and the moment
 * registration closes, which registering keeps to.
 */
final class CalendarYoursTest extends RegistrationsTestCase
{
    public function test_a_visitor_is_given_the_terms_and_nothing_of_their_own(): void
    {
        $event = $this->twoPriceClass();
        $start = CarbonImmutable::instance($this->at(10));

        $answer = $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200);

        $answer->assertJsonPath('terms.cancelHoursBefore', 24)->assertJsonPath('terms.refundPercentAfter', 0)
            ->assertJsonPath('terms.registrationClosesAt', $start->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('terms.fullRefundUntil', $start->subHours(24)->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('yours', null);
    }

    public function test_a_signed_in_caller_is_told_they_are_registered_or_may_register(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $open = $this->membersClass(price: 0);
        $registered = $this->membersClass(price: 2500);
        $registration = $this->registrations->registered($registered, $member)->registrations[0];

        $this->callOperation('GET', '/api/v1/events/'.$open->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours', ['registrationId' => null, 'registrationState' => null, 'mayRegister' => true, 'missing' => null]);
        $this->callOperation('GET', '/api/v1/events/'.$registered->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours', ['registrationId' => $registration->public_id, 'registrationState' => 'awaitingPayment', 'mayRegister' => false, 'missing' => null]);
        $this->work();
        $this->callOperation('GET', '/api/v1/events/'.$registered->public_id, headers: $as)->assertJsonPath('yours.registrationState', 'confirmed');
    }

    public function test_what_is_missing_is_what_registering_then_refuses_with_in_the_same_words(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $unsigned = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $unsigned);
        $this->savedFake($unsigned, $this->plugin);
        [, $asUnsigned] = $this->signedIn(person: $unsigned);
        $young = $this->people->withSignIn(15);
        [, $asYoung] = $this->signedIn(person: $young);
        $full = $this->membersClass(seats: 1, price: 0);
        $this->registrations->registered($full, $this->member());
        $dropIn = $this->events->event('Open night', [$this->category], EventFixture::room($this->ground->room()), $this->at(5), ['registration' => EventRegistration::None]);
        $canceled = $this->membersClass(price: 0);
        $this->app->make(EventBook::class)->cancel($canceled, 'The instructor is ill.');
        $closed = $this->membersClass(price: 0);
        $this->app->make(EventBook::class)->change($closed, new EventInput(['registrationClosesAt'], registrationClosesAt: CarbonImmutable::now()->subHour()->toDateTimeImmutable()));
        $adults = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $this->at(9));
        $withGuardian = $this->eventWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(11));

        $cases = [
            'eventFull' => [$full, $as],
            'registrationNotHere' => [$dropIn, $as],
            'eventCanceled' => [$canceled, $as],
            'registrationClosed' => [$closed, $as],
            'agreementNeeded' => [$this->membersClass(price: 0), $asUnsigned],
            'ageLineExcludes' => [$adults, $asYoung],
            'guardianNeeded' => [$withGuardian, $asYoung],
        ];
        foreach ($cases as $code => [$event, $headers]) {
            $person = $headers === $as ? $member : ($headers === $asUnsigned ? $unsigned : $young);
            $yours = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $headers)->assertStatus(200)->json('yours');
            $this->assertFalse($yours['mayRegister'], $code);
            $this->assertSame($code, $yours['missing']['code']);
            $refused = $this->register($person, $event, $headers);
            $this->assertSame($code, $refused->json('error.code'), $code);
            $this->assertSame($yours['missing']['words'], $refused->json('error.message'), "The calendar's words for {$code} are registering's.");
            if ($code !== 'agreementNeeded') {
                $this->assertArrayNotHasKey('agreementKey', $yours['missing'], "Nothing is to be signed for {$code}.");
                $this->assertArrayNotHasKey('agreementVersionNumber', $yours['missing'], $code);
            }
        }
    }

    public function test_where_the_waiver_is_missing_the_answer_names_it_by_its_key_and_its_current_version(): void
    {
        $unsigned = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $unsigned);
        [, $as] = $this->signedIn(person: $unsigned);
        $event = $this->membersClass(price: 0);
        $read = fn (): array => (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.missing');

        $missing = $read();
        $this->assertSame(['agreementNeeded', $this->waiver->key, 1], [$missing['code'], $missing['agreementKey'], $missing['agreementVersionNumber']]);
        $this->app->make(AgreementBook::class)->publish($this->waiver, 'The second text.');
        $this->assertSame(2, $read()['agreementVersionNumber'], 'The version named is the one in effect now.');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/events?from='.CarbonImmutable::now()->format('Y-m-d').'&until='.CarbonImmutable::now()->addDays(60)->format('Y-m-d').'&categoryId='.$this->category->id, headers: $as)->json('items'), static fn (array $item): bool => $item['id'] === $event->public_id));
        $this->assertSame($this->waiver->key, $listed[0]['yours']['missing']['agreementKey'], 'The list names it as the read does.');

        $this->signWaiver($unsigned);
        $this->assertNull($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->json('yours.missing'), 'Signed, nothing is missing.');
    }

    public function test_the_list_keeps_to_the_callers_own_where_asked_and_a_visitor_has_none(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $mine = $this->twoPriceClass(member: 0, nonmember: 0, materials: 0);
        $other = $this->twoPriceClass(member: 0, nonmember: 0, materials: 0);
        $canceledMine = $this->twoPriceClass(member: 0, nonmember: 0, materials: 0);
        $this->registrations->registered($mine, $member);
        $this->registrations->canceled($this->registrations->registered($canceledMine, $member)->registrations[0], $member);
        $query = '/api/v1/events?from='.CarbonImmutable::now()->format('Y-m-d').'&until='.CarbonImmutable::now()->addDays(20)->format('Y-m-d').'&categoryId='.$this->category->id;

        $ids = array_column((array) $this->callOperation('GET', $query.'&mine=true', headers: $as)->assertStatus(200)->json('items'), 'id');
        $all = array_column((array) $this->callOperation('GET', $query, headers: $as)->json('items'), 'id');

        $this->assertSame([$mine->public_id], $ids);
        $this->assertContains($other->public_id, $all);
        $this->assertSame([], $this->callOperation('GET', $query.'&mine=true')->assertStatus(200)->json('items'));
    }

    public function test_an_event_takes_its_terms_and_closing_moment_and_registering_keeps_to_them(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsEventManage, Permission::EventsEventViewAll]);
        $this->settings->set(EventTermsSettings::CANCEL_HOURS_BEFORE, 48);
        $closes = CarbonImmutable::instance($this->at(6))->subDay();
        $course = $this->ground->membersCourse($this->money(0), 4);
        $made = $this->callOperation('POST', '/api/v1/events', [
            'title' => 'Sample class with terms', 'categoryIds' => [$this->category->id], 'courseId' => $course->id,
            'place' => ['kind' => 'room', 'roomId' => $this->ground->room()->id], 'meetings' => [['startsAt' => CarbonImmutable::instance($this->at(6))->format('Y-m-d\TH:i:s\Z')]],
            'refundPercentAfter' => 50, 'registrationClosesAt' => $closes->format('Y-m-d\TH:i:s\Z'),
        ], [...$admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $id = (string) $made->json('event.id');
        $made->assertJsonPath('event.terms.cancelHoursBefore', 48)->assertJsonPath('event.terms.refundPercentAfter', 50)
            ->assertJsonPath('event.terms.registrationClosesAt', $closes->format('Y-m-d\TH:i:s\Z'));
        $this->settings->set(EventTermsSettings::CANCEL_HOURS_BEFORE, 12);

        $this->callOperation('PATCH', '/api/v1/events/'.$id, ['refundPercentAfter' => 30, 'registrationClosesAt' => null], $admin)->assertStatus(200)
            ->assertJsonPath('event.terms.cancelHoursBefore', 48)->assertJsonPath('event.terms.refundPercentAfter', 30)
            ->assertJsonPath('event.terms.registrationClosesAt', CarbonImmutable::instance($this->at(6))->format('Y-m-d\TH:i:s\Z'));
        $this->callOperation('PATCH', '/api/v1/events/'.$id, ['refundPercentAfter' => 101], $admin)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $stored = $this->stored(Event::class)->where('public_id', $id)->sole();
        $this->assertSame(48, $stored->cancel_hours_before, 'A later change to the setting changes no event already made.');
    }

    /**
     * Register a person for an event through the operation.
     *
     * @param  Person  $person  Who is registered.
     * @param  Event  $event  The event.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Event $event, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/eventRegistrations', ['eventId' => $event->public_id], [...$headers, 'Idempotency-Key' => 'register-'.$this->unknownId()->value]);
    }
}
