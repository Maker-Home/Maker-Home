<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Events\EventPlaceType;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Access\AccessQuestion;
use App\Support\EventGround\AreaFacts;
use App\Support\Events\EventPlaceInput;
use App\Support\Requirements\RequirementToSet;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\WaiverFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * What a class or an event asks to be signed, read from the place it is held in (docs/design.md ACC-30, AGR-4,
 * AGR-5, AGR-8, EVT-1), with the clock stopped. Where its on/off is on (a class's course's, a general event's
 * own), it asks the agreements its area lists, then those of each area above, nearest first, then its course's
 * documents, each once: in the event's `yours.toSign`, a person's list of registrations, a check-in and the
 * roster. Held elsewhere or with no place, it asks what the areas at the top list; online, its course's documents
 * alone; in a place that lists none, its course's alone, and registering is taken. The ID check is never asked.
 * With the on/off off, the course's documents are still asked and a door of the place still asks its list. A
 * class moved asks its new place's list at once; a retired area's retired agreement is asked by nobody. A person
 * under 18 is asked both parts of each. A person who waits is checked in by a second check-in, by name or by a
 * scan, once what is asked no longer holds them. A signature request with no document asks the first left. The
 * old fields of the roster say what `toSign` says, until the screens read it alone.
 *
 * Every area these tests list agreements on is their own; the areas at the top of the run's database list what
 * other tests and the samples left there, so a test of a place elsewhere looks for its own agreement among them.
 */
final class PlaceAgreementsAskedTest extends SignatureRequestsTestCase
{
    use CourseAgreementsAsked;

    public function test_a_class_in_a_shop_asks_the_shop_s_then_the_building_s_then_the_course_s_each_once(): void
    {
        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $this->assertNotNull($rules);
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $expected = [$this->named($shopRules), $this->named($this->waiver), $this->named($rules)];

        $this->assertSame($expected, ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.toSign')), 'The event names each, the waiver the shop lists too once.');
        $at = $this->arrive($event, $person);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $row): bool => is_array($row) && $row['eventId'] === $event->public_id));
        $this->assertCount(1, $listed);
        $this->assertSame($expected, ApiTestCase::withoutTags($listed[0]['toSign']), 'So does the person\'s registration.');
        $this->assertSame([$shopRules->public_id, $this->waiver->public_id, $rules->public_id], $this->idsOf($at['checkIn']), 'And the check-in, which waits.');
        $this->press((string) $at['checkIn']->json('id'), $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $shopRules->public_id);
    }

    public function test_held_elsewhere_or_with_no_place_it_asks_what_the_areas_at_the_top_list(): void
    {
        $top = $this->app->make(AreaFixture::class)->area('Top');
        $topRules = $this->agreement('Site rules');
        $this->list($top, $topRules);
        try {
            $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
            $elsewhere = $this->events->event('Class in a park', [$this->category], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'A park nearby'), $this->at(10), ['courseId' => $course->id]);
            $draft = $this->events->event('Class with no place', [$this->category], null, $this->at(11), ['courseId' => $course->id], publish: false);
            $checks = $this->app->make(RegistrationChecks::class);
            foreach (['Held elsewhere' => $elsewhere, 'No place yet' => $draft] as $what => $event) {
                $asked = array_map(static fn (array $one): string => $one['document']->public_id, $checks->askedOf($event));
                $this->assertContains($topRules->public_id, $asked, $what);
                $this->assertNotContains($this->waiver->public_id, $asked, $what.': nothing of the test\'s building, which is not at the top.');
            }
        } finally {
            $this->app->make(AreaFixture::class)->retire($top);
        }
    }

    public function test_online_it_asks_its_course_s_documents_alone(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $event = $this->events->onlineClass($this->category, $course, $this->at(10));
        $rules = $this->askCourseAgreement($event, $this->courseOf($event));

        $this->assertSame([$this->named($rules)], $this->yoursToSign($event, $this->people->withSignIn()));
    }

    public function test_where_no_area_of_its_place_lists_any_it_asks_its_course_s_alone_and_registering_is_taken(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        $rules = $this->askCourseAgreement($event, $this->courseOf($event));
        $person = $this->people->withSignIn();

        $this->assertSame([$this->named($rules)], $this->yoursToSign($event, $person));
        $this->assertNotNull($this->registered($event, $person)->confirmed_at, 'Nothing is refused for an agreement nobody listed.');
    }

    public function test_an_id_check_listed_on_the_area_asks_nobody(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        DB::transaction(function () use ($event): void {
            $area = $this->app->make(Areas::class)->inUseForUpdate($this->areaOf($event)->public_id);
            $this->assertInstanceOf(Area::class, $area);
            $this->app->make(AreaRequirements::class)->set($area, [new RequirementToSet(RequirementType::IdentityCheck)]);
        });
        $person = $this->people->withSignIn();

        $this->assertSame([], $this->yoursToSign($event, $person));
        $at = $this->arrive($event, $person, waits: false);
        $this->assertNotNull($at['checkIn']->json('checkedInAt'), 'Checked in at once.');
    }

    public function test_with_the_on_off_off_its_place_asks_nothing_its_course_s_still_and_a_door_there_still_asks(): void
    {
        ['event' => $event, 'shop' => $shop, 'rules' => $rules] = $this->shopClass(asked: false);
        $person = $this->member(null);

        $this->assertSame([$this->named($rules)], $this->yoursToSign($event, $person), 'A class: its course\'s documents alone.');
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $this->assertSame([], $this->yoursToSign($general, $person), 'A general event with its own off asks nothing.');
        $answer = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::Badge, 1, $shop));
        $this->assertFalse($answer->allowed);
        $this->assertContains(AccessReason::AgreementMissing, $answer->reasons, 'The door asks what its area lists, whatever the class says.');
    }

    public function test_a_class_moved_to_another_area_asks_the_new_place_s_list_from_that_moment(): void
    {
        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($shopRules), $this->named($this->waiver), $this->named($rules)], $this->yoursToSign($event, $person));

        $this->byHand($event, ['area_id' => $this->ground->area('Classroom')->key]);

        $this->assertSame([$this->named($this->waiver), $this->named($rules)], $this->yoursToSign($event, $person));
    }

    public function test_a_class_in_a_retired_area_whose_one_agreement_was_retired_asks_nothing_and_a_door_reads_the_same(): void
    {
        $areas = $this->app->make(AreaFixture::class);
        $room = $areas->area('Old room');
        $old = $this->agreement('Old room rules');
        $this->list($room, $old);
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $event = $this->events->twoPriceClass($room, $this->category, $course, $this->at(10));
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($old)], $this->yoursToSign($event, $person));

        $areas->retire($room);
        $this->byHand($old, ['retired_at' => CarbonImmutable::now()]);

        $this->assertSame([], $this->yoursToSign($event, $person));
        $this->assertSame([], $this->app->make(AreaRequirements::class)->agreementsAt($this->areaOf($event)->chain()), 'What the door reads is filtered the same.');
    }

    public function test_a_person_under_18_is_asked_both_parts_of_each_and_waits_until_both_of_each_count(): void
    {
        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $this->assertNotNull($rules);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrive($event, $minor);
        $both = ['person', 'guardian'];
        $this->assertSame([[$shopRules->public_id, $both, $both], [$this->waiver->public_id, $both, $both], [$rules->public_id, $both, $both]], $this->toSignOf($at['checkIn']));

        foreach ([$shopRules, $this->waiver, $rules] as $document) {
            $this->signDocument($document, $minor, $guardian);
        }
        $this->signDocument($shopRules, $minor);
        $this->signDocument($this->waiver, $minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at, 'The child\'s own part of the course\'s is left.');

        $this->signDocument($rules, $minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at);
    }

    public function test_a_person_who_waits_is_checked_in_by_a_second_check_in_once_what_is_asked_no_longer_holds_them(): void
    {
        ['event' => $event, 'shop' => $shop] = $this->shopClass(carried: false);
        $tapped = $this->people->withSignIn();
        $scanned = $this->people->withSignIn();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registrations = [];
        foreach ([$tapped, $scanned] as $person) {
            $this->signDocument($this->waiver, $person);
            $registrations[$person->id] = $this->registered($event, $person);
        }
        $pass = $this->app->make(ClassPasses::class)->issue($registrations[$scanned->id])->text();
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $scan = fn (): TestResponse => $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $pass, 'meetingId' => $meeting->public_id], [...$as, 'Idempotency-Key' => 'scan-'.$this->unknownId()->value]);
        $first = $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $scan()->assertStatus(201)->assertJsonPath('checkedInAt', null);

        $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.checkedInAt', null);
        $scan()->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registrations[$tapped->id]->public_id));

        $this->app->make(WaiverFixture::class)->requireOn($shop);

        $again = $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(201)->assertJsonPath('id', $first->json('id'))->assertJsonPath('toSign', []);
        $this->assertNotNull($again->json('checkedInAt'));
        $this->assertNotNull($scan()->assertStatus(201)->json('checkedInAt'));
        foreach ($registrations as $registration) {
            $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id), 'Announced once.');
        }
        $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
    }

    public function test_the_old_fields_of_the_roster_say_what_to_sign_says(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $teacher = $this->people->withSignIn();
        $this->teach($general, [$teacher]);
        $nobody = $this->people->withSignIn();
        $this->registered($general, $nobody);
        $as = $this->signedIn(person: $teacher)[1];
        $this->assertSame([null, null, null, []], $this->oldFields($this->rosterRow($general, $nobody, $as)), 'An event that asks nothing: all null.');

        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $this->assertNotNull($rules);
        $this->teach($event, [$teacher]);
        $done = $this->people->withSignIn();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        foreach ([$shopRules, $this->waiver, $rules] as $document) {
            $this->signDocument($document, $done);
            $this->signDocument($document, $minor, $guardian);
        }
        $this->signDocument($this->waiver, $minor);
        $this->signDocument($rules, $minor);
        $this->registered($event, $done);
        $this->registered($event, $minor);

        $this->assertSame([true, [], ['person'], []], $this->oldFields($this->rosterRow($event, $done, $as)), 'Nothing left: current, none still to sign, their own parts.');
        $row = $this->rosterRow($event, $minor, $as);
        $this->assertSame([false, ['person'], ['person', 'guardian'], [$shopRules->public_id]], $this->oldFields($row), 'One part left: the first document left\'s.');
        $this->assertNotNull($row['emailHint']);
        $this->assertSame([$row['waiverAddressHint'], $row['waiverGuardianOnRecord']], [$row['emailHint'], $row['guardianOnRecord']], 'The new names say what the old say.');
    }

    public function test_an_event_answers_what_it_asks_to_be_signed_in_order_and_names_it_in_its_asks(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(WaiverFixture::class)->requireOn($this->areaOf($event), $shopRules);
        $rules = $this->askCourseAgreement($event, $this->courseOf($event));
        $online = $this->events->onlineClass($this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(10));
        $onlineRules = $this->askCourseAgreement($online, $this->courseOf($online));
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];

        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($shopRules), $this->named($rules)], ApiTestCase::withoutTags($read->json('agreements')), 'The area\'s, then the course\'s.');
        $this->assertSame([true, true], [$read->json('agreementsAsked'), $read->json('waiverAsked')], 'Its course\'s on/off, under both names.');
        $this->assertSame(['It asks you to sign '.$this->named($shopRules)['title'].' and '.$this->named($rules)['title'].'. Each is signed once and kept on your profile.'], $this->agreementAsks($read), 'Named in its asks.');

        $read = $this->callOperation('GET', '/api/v1/events/'.$online->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($onlineRules)], ApiTestCase::withoutTags($read->json('agreements')), 'Online: the course\'s alone.');

        $read = $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([[], false, false], [$read->json('agreements'), $read->json('agreementsAsked'), $read->json('waiverAsked')], 'A general event with its on/off off asks none.');
        $this->assertSame([], $this->agreementAsks($read), 'And says nothing of it.');
    }

    public function test_an_online_general_event_with_its_on_off_on_asks_nothing_and_still_takes_no_guests(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $this->byHand($general, ['place_type' => EventPlaceType::Online->value, 'area_id' => null, 'online_link' => 'https://meet.example.org/talk', 'guest_limit' => 2]);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];
        $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $as)->assertStatus(200)->assertJsonPath('guestLimit', 2);

        $this->byHand($general, ['agreements_asked' => true]);

        $read = $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([[], [], true, 0], [$read->json('agreements'), $read->json('yours.toSign') ?? [], $read->json('agreementsAsked'), $read->json('guestLimit')], 'Nothing to sign, and no guests while the on/off is on.');
    }

    public function test_an_area_s_chain_never_reads_what_the_areas_at_the_top_list(): void
    {
        $top = $this->app->make(AreaFixture::class)->area('Top');
        $topRules = $this->agreement('Site rules');
        $this->list($top, $topRules);
        try {
            $event = $this->twoPriceClass(0, 0, 0);
            $this->ground->relist();
            $this->byHand($this->courseOf($event), ['agreements_asked' => true]);

            $this->assertSame([], $this->yoursToSign($event, $this->people->withSignIn()), 'Its area and those above list nothing, and the other tree\'s top is not read.');
        } finally {
            $this->app->make(AreaFixture::class)->retire($top);
        }
    }

    public function test_an_agreement_whose_signing_was_turned_off_on_a_retired_area_is_asked_by_nobody(): void
    {
        $areas = $this->app->make(AreaFixture::class);
        $room = $areas->area('Old room');
        $old = $this->agreement('Old room rules');
        $this->list($room, $old);
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $event = $this->events->twoPriceClass($room, $this->category, $course, $this->at(10));
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($old)], $this->yoursToSign($event, $person));

        $areas->retire($room);
        $this->byHand($old, ['signing' => false]);

        $this->assertSame([], $this->yoursToSign($event, $person));
        $this->assertSame([], $this->app->make(AreaRequirements::class)->agreementsAt($this->areaOf($event)->chain()), 'What the door reads is filtered the same.');
    }

    /**
     * The words of an event's asks of the agreements it asks to be signed.
     *
     * @param  TestResponse<Response>  $read  The event's answer.
     * @return list<string>
     */
    private function agreementAsks(TestResponse $read): array
    {
        $words = [];
        foreach ((array) $read->json('asks') as $ask) {
            if (is_array($ask) && $ask['type'] === 'agreements') {
                $words[] = (string) $ask['words'];
            }
        }

        return $words;
    }

    /**
     * A free class for everyone, ten days from now, in a shop of the test's building: the building lists the
     * waiver, the shop its own rules and the waiver again, and the course carries one agreement or none and
     * asks what its place requires or not.
     *
     * @param  bool  $asked  Whether the course asks what its place requires.
     * @param  bool  $carried  Whether the course carries an agreement.
     * @return array{event: Event, shop: Area, shopRules: Document, rules: ?Document}
     */
    private function shopClass(bool $asked = true, bool $carried = true): array
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $course = $this->courseOf($event);
        $rules = null;
        if ($carried) {
            $rules = $this->askCourseAgreement($event, $course, $asked);
        } else {
            $this->byHand($course, ['agreements_asked' => $asked]);
        }
        $shop = $this->areaOf($event);
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(WaiverFixture::class)->requireOn($shop, $shopRules, $this->waiver);

        return ['event' => $event, 'shop' => $shop, 'shopRules' => $shopRules, 'rules' => $rules];
    }

    /**
     * List some agreements on an area the test made.
     *
     * @param  AreaFacts  $area  The area.
     * @param  Document  ...$agreements  The agreements.
     */
    private function list(AreaFacts $area, Document ...$agreements): void
    {
        $this->app->make(WaiverFixture::class)->requireOn((new Area)->newQuery()->whereKey($area->key)->firstOrFail(), ...$agreements);
    }

    /**
     * The area an event is held in.
     *
     * @param  Event  $event  The event.
     */
    private function areaOf(Event $event): Area
    {
        return (new Area)->newQuery()->whereKey($event->area_id)->firstOrFail();
    }

    /**
     * What an event names to a person as still to sign, through the event's own read.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @return mixed The list, its tags taken off.
     */
    private function yoursToSign(Event $event, Person $person): mixed
    {
        return ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));
    }

    /**
     * A person registered for a class, who arrives at its meeting, checked in by a person who teaches it.
     *
     * @param  Event  $event  The class.
     * @param  Person  $person  Who arrives.
     * @param  bool  $waits  Whether they wait to sign.
     * @return array{checkIn: TestResponse<Response>, as: array<string, string>, meeting: EventMeeting}
     */
    private function arrive(Event $event, Person $person, bool $waits = true): array
    {
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $checkIn = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $this->assertSame($waits, $checkIn->json('checkedInAt') === null);

        return ['checkIn' => $checkIn, 'as' => $as, 'meeting' => $meeting];
    }

    /**
     * A person's row of an event's roster.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function rosterRow(Event $event, Person $person, array $as): array
    {
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items') as $row) {
            if (is_array($row) && ($row['person']['id'] ?? null) === $person->public_id) {
                return $row;
            }
        }
        $this->fail('The person is on the roster.');
    }

    /**
     * A roster row's old fields, and the ids of its `toSign`.
     *
     * @param  array<string, mixed>  $row  The row.
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: list<string>}
     */
    private function oldFields(array $row): array
    {
        return [$row['waiverCurrent'], $row['waiverStillToSign'], $row['waiverSigners'], array_values(array_map(static fn (mixed $one): string => is_array($one) ? (string) $one['documentId'] : '', (array) $row['toSign']))];
    }

    /**
     * The ids of what a check-in still waits on, in order.
     *
     * @param  TestResponse<Response>  $checkIn  The check-in's answer.
     * @return list<string>
     */
    private function idsOf(TestResponse $checkIn): array
    {
        return array_column($this->toSignOf($checkIn), 0);
    }

    /**
     * What a check-in's `toSign` holds: each document's id, who still signs it and its parts.
     *
     * @param  TestResponse<Response>  $checkIn  The check-in's answer.
     * @return list<array{0: string, 1: array<mixed>, 2: array<mixed>}>
     */
    private function toSignOf(TestResponse $checkIn): array
    {
        return array_values(array_map(static fn (mixed $row): array => is_array($row) ? [(string) $row['documentId'], (array) $row['stillToSign'], (array) $row['signers']] : ['', [], []], (array) $checkIn->json('toSign')));
    }

    /**
     * What `yours.toSign` names a document as: its id, the number of its first version and that version's title.
     *
     * @param  ?Document  $document  The document.
     * @return array{documentId: string, versionNumber: int, title: string}
     */
    private function named(?Document $document): array
    {
        $this->assertNotNull($document);
        $version = $this->app->make(TestAgreements::class)->findVersion($document, 1);
        $this->assertNotNull($version);

        return ['documentId' => $document->public_id, 'versionNumber' => 1, 'title' => $version->title];
    }

    /**
     * A new agreement that must be signed, its title made unique.
     *
     * @param  string  $title  The start of its title.
     */
    private function agreement(string $title): Document
    {
        return $this->app->make(TestAgreements::class)->create($title.' '.bin2hex(random_bytes(3)), 'Read this before the class.', false, null);
    }

    /**
     * Write a record's columns by hand, through its audited model, for a state nothing else here reaches.
     *
     * @param  Model  $record  The record.
     * @param  array<string, mixed>  $values  The columns to write.
     */
    private function byHand(Model $record, array $values): void
    {
        DB::transaction(static function () use ($record, $values): void {
            $stored = $record::query()->whereKey($record->getKey())->firstOrFail();
            $stored->forceFill($values);
            $stored->save();
        });
    }
}
