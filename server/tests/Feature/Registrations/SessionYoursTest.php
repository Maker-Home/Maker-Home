<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\SessionRegistration;
use App\Models\People\Person;
use App\Models\Sessions\Session;
use App\Services\Memberships\MembershipDays;
use App\Services\Sessions\SessionRepository;
use App\Support\Memberships\MembershipDetails;
use App\Support\Sessions\SessionTermsSettings;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;

/**
 * What the calendar answers about registering (docs/design.md EVT-3, EVT-7, EVT-12; proposals N3 and N5 of
 * the plan): every caller is given a session's terms; a signed-in caller is told whether they are registered,
 * whether they may register, and what is missing, in the very code and words registerForSession then refuses
 * with, so a screen never promises what registering refuses; apart from all three, the agreement they have
 * still to sign, which holds nothing back (R574); whether they may cancel the registration they hold, until
 * the session starts and so after the full refund has ended, as canceling keeps to; a visitor is told none of it; the list
 * keeps to the caller's own where asked; and createSession and changeSession take the terms and the moment
 * registration closes, which registering keeps to.
 */
final class SessionYoursTest extends RegistrationsTestCase
{
    public function test_a_visitor_is_given_the_terms_and_nothing_of_their_own(): void
    {
        $session = $this->twoPriceClass();
        $start = CarbonImmutable::instance($this->at(10));

        $response = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200);

        $response->assertJsonPath('effectiveTerms.cancelHoursBefore', 24)->assertJsonPath('effectiveTerms.cancellationFeePercent', 100)
            ->assertJsonPath('effectiveTerms.registrationClosesAt', $start->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('effectiveTerms.fullRefundUntil', $start->subHours(24)->format('Y-m-d\TH:i:s\Z'))
            ->assertJsonPath('yours', null);
    }

    public function test_a_signed_in_caller_is_told_they_are_registered_or_may_register(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $open = $this->membersClass(price: 0);
        $registered = $this->membersClass(price: 2500);
        $registration = $this->registrations->registered($registered, $member)->registrations[0];

        $this->callOperation('GET', '/api/v1/sessions/'.$open->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('yours', ['registration' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'others' => [], 'reimbursementRequests' => []]);
        $yours = $this->callOperation('GET', '/api/v1/sessions/'.$registered->public_id, headers: $as)->assertStatus(200);
        $this->assertSame(['mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'others' => [], 'reimbursementRequests' => []], ApiTestCase::withoutTags(array_diff_key((array) $yours->json('yours'), ['registration' => true])));
        $this->assertSame([$registration->public_id, 'awaitingPayment', true, CarbonImmutable::instance($this->at(10))->subHours(24)->format('Y-m-d\TH:i:s\Z'), [], [], null], [
            $yours->json('yours.registration.id'), $yours->json('yours.registration.state'), $yours->json('yours.registration.mayCancel'), $yours->json('yours.registration.fullRefundUntil'),
            $yours->json('yours.registration.restsOn'), $yours->json('yours.registration.linked'), $yours->json('yours.registration.noShow'),
        ]);
        $this->work();
        $this->callOperation('GET', '/api/v1/sessions/'.$registered->public_id, headers: $as)->assertJsonPath('yours.registration.state', 'confirmed');
    }

    public function test_a_registered_caller_is_told_they_may_cancel_until_the_event_starts_as_canceling_keeps_to(): void
    {
        $member = $this->member();
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(0), 4), CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable());
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        $read = function () use ($member, $session): mixed {
            [, $as] = $this->signedIn(person: $member);

            return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.registration.mayCancel');
        };

        $this->assertTrue($read(), 'Before the full refund ends.');
        $this->travelTo(CarbonImmutable::now()->addHours(10));
        $this->assertTrue($read(), 'After the full refund ends, with nothing given back, a cancel is still taken.');
        $this->travelTo(CarbonImmutable::now()->addHours(21));
        $this->assertFalse($read(), 'Once the event has started, it is not.');
        [, $as] = $this->signedIn(person: $member);
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(409)->assertJsonPath('error.code', 'registrationClosed');
    }

    public function test_a_registration_read_says_whether_it_may_be_canceled_as_yours_does_and_until_when(): void
    {
        $member = $this->member();
        $startsAt = CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable();
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(0), 4), $startsAt);
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        $read = function () use ($member, $session, $registration): array {
            [, $as] = $this->signedIn(person: $member);
            $yours = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.registration.mayCancel');
            $own = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200);

            return [$own->json('mayCancel'), $yours, $own->json('mayCancelUntil')];
        };

        [$mayCancel, $yours, $until] = $read();
        $this->assertTrue($mayCancel, 'Before the event starts.');
        $this->assertSame($yours, $mayCancel, 'The same as the event\'s read says.');
        $this->assertEquals($startsAt, new \DateTimeImmutable((string) $until), 'Until the event starts.');
        $this->travelTo(CarbonImmutable::now()->addHours(31));
        [$mayCancel, $yours] = $read();
        $this->assertFalse($mayCancel, 'Once the event has started.');
        $this->assertSame($yours, $mayCancel);
    }

    public function test_a_canceled_registration_may_not_be_canceled(): void
    {
        $member = $this->member();
        $session = $this->sessions->membersClass($this->ground->area(), $this->category, $this->ground->membersProgram($this->money(0), 4), CarbonImmutable::now()->addHours(30)->startOfHour()->toDateTimeImmutable());
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        [, $as] = $this->signedIn(person: $member);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('registration.mayCancel', false);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonPath('mayCancel', false);
    }

    public function test_what_is_missing_is_what_registering_then_refuses_with_in_the_same_words(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $young = $this->people->withSignIn(15);
        [, $asYoung] = $this->signedIn(person: $young);
        $full = $this->membersClass(seats: 1, price: 0);
        $this->registrations->registered($full, $this->member());
        $dropIn = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(5), ['registration' => SessionRegistration::None]);
        $canceled = $this->membersClass(price: 0);
        $this->app->make(SessionRepository::class)->cancel($canceled, 'The instructor is ill.');
        $closed = $this->membersClass(price: 0);
        $this->closeRegistrationAt($closed, CarbonImmutable::now()->subHours(2)->toDateTimeImmutable());
        $adults = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll]], $this->at(9));
        $withGuardian = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian]], $this->at(11));

        $cases = [
            'sessionFull' => [$full, $as],
            'registrationNotHere' => [$dropIn, $as],
            'sessionCanceled' => [$canceled, $as],
            'registrationClosed' => [$closed, $as],
            'ageLineExcludes' => [$adults, $asYoung],
            'guardianNeeded' => [$withGuardian, $asYoung],
        ];
        foreach ($cases as $code => [$session, $headers]) {
            $person = $headers === $as ? $member : $young;
            $yours = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $headers)->assertStatus(200)->json('yours');
            $this->assertFalse($yours['mayRegister'], $code);
            $this->assertSame($code, $yours['missing']['code']);
            $refused = $this->register($person, $session, $headers);
            $this->assertSame($code, $refused->json('error.code'), $code);
            $this->assertSame($yours['missing']['words'], $refused->json('error.message'), "The calendar's words for {$code} are registering's.");
            $this->assertSame(['code', 'words'], array_keys($yours['missing']), "Nothing is to be signed for {$code}.");
        }
    }

    public function test_a_person_who_has_not_signed_may_register_and_is_named_the_agreement_to_sign_before_and_after_until_they_sign(): void
    {
        $unsigned = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $unsigned);
        $this->savedFake($unsigned, $this->plugin);
        [, $as] = $this->signedIn(person: $unsigned);
        $session = $this->membersClass(price: 2500);
        $other = $this->membersClass(price: 0);
        $read = fn (Session $of): array => (array) $this->callOperation('GET', '/api/v1/sessions/'.$of->public_id, headers: $as)->assertStatus(200)->json('yours');

        $before = $read($session);
        $this->assertSame([true, null, [$this->agreementNamed(1)]], ApiTestCase::withoutTags([$before['mayRegister'], $before['missing'], $before['toSign']]), 'Not signed holds nothing back, and the agreement is named to sign.');
        $this->register($unsigned, $session, $as)->assertStatus(201)->assertJsonPath('registrations.0.state', 'awaitingPayment');
        $this->work();
        $after = $read($session);
        $this->assertSame(['confirmed', [$this->agreementNamed(1)]], ApiTestCase::withoutTags([$after['registration']['state'] ?? null, $after['toSign']]), 'Paid and registered, the agreement is still to sign.');
        $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The second text.');
        $this->assertSame(2, $read($session)['toSign'][0]['versionNumber'], 'The version named is the one in effect now.');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/sessions?from='.CarbonImmutable::now()->format('Y-m-d').'&until='.CarbonImmutable::now()->addDays(60)->format('Y-m-d').'&categoryId='.$this->category->id, headers: $as)->json('items'), static fn (array $item): bool => $item['id'] === $other->public_id));
        $this->assertSame($this->placeAgreement->public_id, $listed[0]['yours']['toSign'][0]['documentId'], 'The list names it as the read does.');

        $this->signAgreement($unsigned);
        $this->assertSame([], $read($session)['toSign'], 'Signed, nothing is named for the event registered for.');
        $this->assertSame([], $read($other)['toSign'], 'One signature counts for every event.');
    }

    public function test_a_signature_that_has_run_out_is_named_again(): void
    {
        $unsigned = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $unsigned);
        [, $as] = $this->signedIn(person: $unsigned);
        $session = $this->membersClass(price: 0, days: 60);
        $this->app->make(TestAgreements::class)->change($this->placeAgreement, $this->placeAgreement->requiredFor(), 30);
        $this->signAgreement($unsigned);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->json('yours.toSign'));

        $this->travelTo(CarbonImmutable::now()->addDays(31));
        [, $again] = $this->signedIn(person: $unsigned);
        $this->assertSame($this->placeAgreement->public_id, $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $again)->json('yours.toSign.0.documentId'), 'A signature that has run out counts no more.');
    }

    public function test_from_the_day_everyone_must_sign_again_the_new_version_is_named_to_a_person_who_signed_only_the_earlier_one(): void
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);
        $session = $this->membersClass(price: 0, days: 60);
        $this->signAgreement($person);
        $day = MembershipDetails::addDays($this->app->make(MembershipDays::class)->today(), 2);
        $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The second text.', $day);
        [, $as] = $this->signedIn(person: $person);
        $this->assertSame([], $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.toSign'), 'Before the day nothing is named.');

        $this->travelTo(CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        [, $again] = $this->signedIn(person: $person);
        $this->assertSame([$this->agreementNamed(2)], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $again)->assertStatus(200)->json('yours.toSign')));
    }

    public function test_an_event_that_asks_no_agreement_names_none_to_sign(): void
    {
        $unsigned = $this->people->withSignIn();
        [, $as] = $this->signedIn(person: $unsigned);
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::Alone]], $this->at(10));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('yours.mayRegister', true)->assertJsonPath('yours.toSign', []);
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
        $query = '/api/v1/sessions?from='.CarbonImmutable::now()->format('Y-m-d').'&until='.CarbonImmutable::now()->addDays(20)->format('Y-m-d').'&categoryId='.$this->category->id;

        $ids = array_column((array) $this->callOperation('GET', $query.'&mine=true', headers: $as)->assertStatus(200)->json('items'), 'id');
        $all = array_column((array) $this->callOperation('GET', $query, headers: $as)->json('items'), 'id');

        $this->assertSame([$mine->public_id], $ids);
        $this->assertContains($other->public_id, $all);
        $this->assertSame([], $this->callOperation('GET', $query.'&mine=true')->assertStatus(200)->json('items'));
    }

    public function test_an_event_takes_its_terms_and_closes_registration_hours_before_its_start(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 48);
        $closes = CarbonImmutable::instance($this->at(6))->subHours(5);
        $program = $this->ground->membersProgram($this->money(0), 4);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', [
            'place' => ['type' => 'area'], 'startsAt' => CarbonImmutable::instance($this->at(6))->format('Y-m-d\TH:i:s\Z'), 'areas' => [['areaId' => $this->ground->area()->id]],
            'cancellationFeePercent' => 50, 'registrationClosesHoursBefore' => 5,
        ], [...$admin, 'Idempotency-Key' => 'event-'.self::idempotencyKey()])->assertStatus(201);
        $id = (string) $made->json('id');
        $made->assertJsonPath('effectiveTerms.cancelHoursBefore', 48)->assertJsonPath('effectiveTerms.cancellationFeePercent', 50)
            ->assertJsonPath('effectiveTerms.registrationClosesHoursBefore', 5)->assertJsonPath('effectiveTerms.registrationClosesAt', $closes->format('Y-m-d\TH:i:s\Z'));
        $this->settings->set(SessionTermsSettings::CANCEL_HOURS_BEFORE, 12);
        $this->settings->set(SessionTermsSettings::REGISTRATION_CLOSES_HOURS_BEFORE, 2);

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$id, ['cancellationFeePercent' => 30, 'registrationClosesHoursBefore' => null], $admin)->assertStatus(200)
            ->assertJsonPath('effectiveTerms.cancelHoursBefore', 12)->assertJsonPath('effectiveTerms.cancellationFeePercent', 30)
            ->assertJsonPath('effectiveTerms.registrationClosesHoursBefore', 2)
            ->assertJsonPath('effectiveTerms.registrationClosesAt', CarbonImmutable::instance($this->at(6))->subHours(2)->format('Y-m-d\TH:i:s\Z'));
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$id, ['cancellationFeePercent' => 101], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $stored = $this->stored(Session::class)->where('public_id', $id)->sole();
        $this->assertNull($stored->cancel_hours_before, 'An event that states no hours of its own follows the setting as it stands.');
    }

    /**
     * Register a person for a session through the operation.
     *
     * @param  Person  $person  Who is registered.
     * @param  Session  $session  The session.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function register(Person $person, Session $session, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $person)], [...$headers, 'Idempotency-Key' => 'register-'.self::idempotencyKey()]);
    }

    /**
     * What `yours.toSign` names the agreement as: its id, the number of a version and that version's title.
     *
     * @param  int  $versionNumber  The number of the version asked.
     * @return array{documentId: string, versionNumber: int, title: string}
     */
    private function agreementNamed(int $versionNumber): array
    {
        $version = $this->app->make(TestAgreements::class)->findVersion($this->placeAgreement, $versionNumber);
        $this->assertNotNull($version);

        return ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => $versionNumber, 'title' => $version->title];
    }
}
