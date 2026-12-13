<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessAgreements;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Events\EventPlaceType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Events\EventMeetingArea;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;
use App\Support\Documents\DocumentChange;
use App\Support\Events\AreaDetails;
use App\Support\Events\EventPlaceInput;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Requirements\RequirementToSet;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * What a class or an event asks to be signed, read from the place it is held in (docs/design.md ACC-30, AGR-4,
 * AGR-5, AGR-8, EVT-1), with the clock stopped. A class, and a general event whose on/off is on, asks the agreements its area lists, then those of each area above, nearest first, then its course's
 * documents, each once: in the event's `yours.toSign`, a person's list of registrations, a check-in and the
 * roster. Held elsewhere or with no place, it asks what the areas at the top list; online, its course's documents
 * alone; in a place that lists none, its course's alone, and registering is taken. The ID check is never asked.
 * A general event with the on/off off asks nothing, and a door of the place still asks its list. A
 * class moved asks its new place's list at once; a retired area's retired agreement is asked by nobody. A person
 * under 18 is asked both parts of each. A person who waits is checked in by a second check-in, by name or by a
 * scan, once what is asked no longer holds them. A signature request with no document asks the first left.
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
        $expected = [$this->named($shopRules), $this->named($this->placeAgreement), $this->named($rules)];

        $this->assertSame($expected, ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.toSign')), 'The event names each, the agreement the shop lists too once.');
        $at = $this->arrive($event, $person);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $row): bool => is_array($row) && $row['event']['id'] === $event->public_id));
        $this->assertCount(1, $listed);
        $this->assertSame($expected, ApiTestCase::withoutTags($listed[0]['toSign']), 'So does the person\'s registration.');
        $this->assertSame([$shopRules->public_id, $this->placeAgreement->public_id, $rules->public_id], $this->idsOf($at['checkIn']), 'And the check-in, which waits.');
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
                $this->assertNotContains($this->placeAgreement->public_id, $asked, $what.': nothing of the test\'s building, which is not at the top.');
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

    public function test_a_general_event_with_its_on_off_off_asks_nothing_and_a_door_there_still_asks(): void
    {
        ['shop' => $shop] = $this->shopClass();
        $person = $this->member(null);

        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $this->assertSame([], $this->yoursToSign($general, $person), 'A general event with its own off asks nothing.');
        $result = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::Badge, 1, $shop));
        $this->assertFalse($result->allowed);
        $this->assertContains(AccessReason::AgreementMissing, $result->reasons, 'The door asks what its area lists, whatever the class says.');
    }

    public function test_a_class_moved_to_another_area_asks_the_new_place_s_list_from_that_moment(): void
    {
        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($shopRules), $this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($event, $person));

        $classroom = $this->ground->area('Classroom')->key;
        foreach ($this->areaRowsOf($event) as $row) {
            $this->byHand($row, ['area_id' => $classroom]);
        }

        $this->assertSame([$this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($event, $person));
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

        $areas->retireStillNamed($room);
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
        $this->assertSame([[$shopRules->public_id, $both, $both], [$this->placeAgreement->public_id, $both, $both], [$rules->public_id, $both, $both]], $this->toSignOf($at['checkIn']));

        foreach ([$shopRules, $this->placeAgreement, $rules] as $document) {
            $this->signDocument($document, $minor, $guardian);
        }
        $this->signDocument($shopRules, $minor);
        $this->signDocument($this->placeAgreement, $minor);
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
            $this->signDocument($this->placeAgreement, $person);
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

        $this->app->make(SignedAgreementFixture::class)->requireOn($shop);

        $again = $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(201)->assertJsonPath('id', $first->json('id'))->assertJsonPath('toSign', []);
        $this->assertNotNull($again->json('checkedInAt'));
        $this->assertNotNull($scan()->assertStatus(201)->json('checkedInAt'));
        foreach ($registrations as $registration) {
            $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id), 'Announced once.');
        }
        $this->checkIn($event, $registrations[$tapped->id], $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
    }

    public function test_a_members_only_agreement_of_the_place_is_not_asked_of_a_nonmember_nor_signed_through_a_request_and_a_widening_asks_it_at_the_next_check_in(): void
    {
        ['event' => $event, 'shopRules' => $shopRules] = $this->shopClass(carried: false);
        $this->setAudience($shopRules, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $nonmember = $this->people->withSignIn();

        $this->assertSame([$this->named($this->placeAgreement)], $this->yoursToSign($event, $nonmember), 'The event names the agreement for everyone alone.');
        $at = $this->arrive($event, $nonmember);
        $this->assertSame([$this->placeAgreement->public_id], $this->idsOf($at['checkIn']), 'The check-in waits on it alone.');
        $checkInId = (string) $at['checkIn']->json('id');
        $this->press($checkInId, $at['as'], body: ['delivery' => 'code', 'documentId' => $shopRules->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->setAudience($shopRules, null);
        $this->signDocument($this->placeAgreement, $nonmember);
        $again = $this->checkIn($event, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $nonmember->id)->sole(), $at['meeting'], $at['as'])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
        $this->assertSame([$shopRules->public_id], array_column((array) $again->json('error.checkIn.toSign'), 'documentId'), 'Widened, the next check-in is judged again and waits on it.');
        $this->assertNull($again->json('error.checkIn.checkedInAt'));
    }

    public function test_an_event_answers_what_it_asks_to_be_signed_in_order_and_names_it_in_its_asks(): void
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($event), $shopRules);
        $rules = $this->askCourseAgreement($event, $this->courseOf($event));
        $online = $this->events->onlineClass($this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(10));
        $onlineRules = $this->askCourseAgreement($online, $this->courseOf($online));
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];

        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($shopRules), $this->named($rules)], ApiTestCase::withoutTags($read->json('agreements')), 'The area\'s, then the course\'s.');
        $this->assertTrue($read->json('agreementsAsked'), 'A class always asks them.');
        $this->assertSame(['It asks you to sign '.$this->named($shopRules)['title'].' and '.$this->named($rules)['title'].'. Each is signed once and kept on your profile.'], $this->agreementAsks($read), 'Named in its asks.');

        $read = $this->callOperation('GET', '/api/v1/events/'.$online->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($onlineRules)], ApiTestCase::withoutTags($read->json('agreements')), 'Online: the course\'s alone.');

        $read = $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $as)->assertStatus(200);
        $this->assertSame([[], false], [$read->json('agreements'), $read->json('agreementsAsked')], 'A general event with its on/off off asks none.');
        $this->assertSame([], $this->agreementAsks($read), 'And says nothing of it.');
    }

    public function test_an_online_general_event_with_its_on_off_on_asks_nothing_and_still_takes_no_guests(): void
    {
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: false);
        DB::transaction(function () use ($general): void {
            foreach ($this->areaRowsOf($general) as $row) {
                $row->delete();
            }
        });
        $this->byHand($general, ['place_type' => EventPlaceType::Online->value, 'online_link' => 'https://meet.example.org/talk', 'guest_limit' => 2]);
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

        $areas->retireStillNamed($room);
        $this->byHand($old, ['signing' => false]);

        $this->assertSame([], $this->yoursToSign($event, $person));
        $this->assertSame([], $this->app->make(AreaRequirements::class)->agreementsAt($this->areaOf($event)->chain()), 'What the door reads is filtered the same.');
    }

    public function test_a_class_asks_what_is_required_for_events_then_its_place_s_then_its_course_s_and_online_its_course_s_alone(): void
    {
        ['event' => $event, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $online = $this->events->onlineClass($this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(10));
        $onlineRules = $this->askCourseAgreement($online, $this->courseOf($online));
        $forEvents = $this->agreement('Rules for classes');
        $forDoors = $this->agreement('Rules for doors');
        $person = $this->people->withSignIn();

        $this->app->make(TestAgreements::class)->whileRequired([[$forEvents, [AgreementRequiredFor::Events]], [$forDoors, [AgreementRequiredFor::Access]], [$shopRules, [AgreementRequiredFor::Events]]], function () use ($event, $online, $onlineRules, $forEvents, $shopRules, $rules, $person): void {
            $this->assertNotNull($rules);
            $this->assertSame([$this->named($shopRules), $this->named($forEvents), $this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($event, $person), 'Required for events first, in the order made, then the place\'s, then the course\'s, each once; nothing required for doors.');
            $this->assertSame([$this->named($onlineRules)], $this->yoursToSign($online, $person), 'Online: the course\'s alone.');
            $at = $this->arrive($event, $person);
            $this->assertSame([$shopRules->public_id, $forEvents->public_id, $this->placeAgreement->public_id, $rules->public_id], $this->idsOf($at['checkIn']), 'The check-in waits on the same, in the same order.');
        });
    }

    public function test_a_general_event_asks_what_is_required_for_events_with_its_on_off_on_and_nothing_with_it_off(): void
    {
        $asking = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: true);
        $notAsking = $this->eventWithAgeLines([], $this->at(5), agreementsAsked: false);
        $forEvents = $this->agreement('Rules for events');
        $person = $this->people->withSignIn();

        $this->app->make(TestAgreements::class)->whileRequired([[$forEvents, [AgreementRequiredFor::Events]]], function () use ($asking, $notAsking, $forEvents, $person): void {
            $this->assertSame([$this->named($forEvents), $this->named($this->placeAgreement)], $this->yoursToSign($asking, $person));
            $read = $this->callOperation('GET', '/api/v1/events/'.$notAsking->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200);
            $this->assertSame([[], [], null], [$read->json('agreements'), $read->json('yours.toSign') ?? [], $read->json('course')], 'Off: nothing required for events, nothing of its place, and no course to ask anything.');
        });
    }

    public function test_a_door_asks_what_is_required_for_entering_then_its_area_s_and_never_what_is_required_for_events_alone(): void
    {
        ['shop' => $shop, 'shopRules' => $shopRules] = $this->shopClass(carried: false);
        $forEvents = $this->agreement('Rules for events');
        $forDoors = $this->agreement('Rules for doors');
        $person = $this->member(null);

        $this->app->make(TestAgreements::class)->whileRequired([[$forEvents, [AgreementRequiredFor::Events, AgreementRequiredFor::Membership]], [$forDoors, [AgreementRequiredFor::Access]]], function () use ($shop, $shopRules, $forDoors, $person): void {
            $now = $this->app->make(MembershipDays::class)->now();
            $missing = array_map(static fn (AgreementNotCurrent $one): string => $one->id->value, $this->app->make(AccessAgreements::class)->listNotCurrent($person, $shop->chain(), $now));
            $this->assertSame([$forDoors->public_id, $shopRules->public_id], $missing, 'The member signed what the building lists.');
            $this->assertSame($forDoors->public_id, $this->app->make(PlaceAgreementsReader::class)->agreementsAt(new AreaChain([]))[0]->public_id, 'A place in no area asks it first too.');
            $result = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::Badge, 1, $shop));
            $this->assertFalse($result->allowed);
            $this->assertContains(AccessReason::AgreementMissing, $result->reasons);
            $this->assertSame($forDoors->public_id, $result->missingAgreements[0]->id->value, 'The door names it first.');
        });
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
     * agreement, the shop its own rules and the agreement again, and the course carries one agreement or none.
     *
     * @param  bool  $carried  Whether the course carries an agreement.
     * @return array{event: Event, shop: Area, shopRules: Document, rules: ?Document}
     */
    private function shopClass(bool $carried = true): array
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $course = $this->courseOf($event);
        $rules = $carried ? $this->askCourseAgreement($event, $course) : null;
        $shop = $this->areaOf($event);
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($shop, $shopRules, $this->placeAgreement);

        return ['event' => $event, 'shop' => $shop, 'shopRules' => $shopRules, 'rules' => $rules];
    }

    /**
     * Set who a document is for, through the documents' own change.
     *
     * @param  Document  $document  The document.
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private function setAudience(Document $document, ?PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($document, new DocumentChange(true, $audience), null));
    }

    /**
     * List some agreements on an area the test made.
     *
     * @param  AreaDetails  $area  The area.
     * @param  Document  ...$agreements  The agreements.
     */
    private function list(AreaDetails $area, Document ...$agreements): void
    {
        $this->app->make(SignedAgreementFixture::class)->requireOn((new Area)->newQuery()->whereKey($area->key)->firstOrFail(), ...$agreements);
    }

    /**
     * The area an event is held in.
     *
     * @param  Event  $event  The event.
     */
    private function areaOf(Event $event): Area
    {
        return (new Area)->newQuery()->whereKey($this->firstAreaKey($event))->firstOrFail();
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
        return $this->app->make(TestAgreements::class)->create($title.' '.bin2hex(random_bytes(3)), 'Read this before the class.', [], null);
    }

    /**
     * The rows of the areas an event's meetings are held in.
     *
     * @param  Event  $event  The event.
     * @return list<EventMeetingArea>
     */
    private function areaRowsOf(Event $event): array
    {
        return array_values((new EventMeetingArea)->newQuery()->whereIn('event_meeting_id', (new EventMeeting)->newQuery()->where('event_id', $event->id)->select('id'))->orderBy('id')->get()->all());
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
