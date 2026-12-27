<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessAgreements;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Requirements\RequirementType;
use App\Enums\Sessions\SessionPlaceType;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionArea;
use App\Services\Access\AccessDecision;
use App\Services\Agreements\PlaceAgreementsReader;
use App\Services\Areas\AreaRequirements;
use App\Services\Areas\Areas;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Registrations\SessionPasses;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AgreementNotCurrent;
use App\Support\Areas\AreaChain;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Requirements\RequirementToSet;
use App\Support\Sessions\AreaDetails;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\ProgramAgreementsAsked;

/**
 * What a class or an event asks to be signed, read from the place it is held in: the agreements its area lists, then
 * those of each area above, nearest first, then its program's documents, each once, in the event's `yours.toSign`, a
 * person's registrations, a check-in and the roster, and held elsewhere what the areas at the top list (ACC-30, AGR-4,
 * AGR-5, AGR-8, EVT-1).
 *
 * Every area these tests list agreements on is their own; the areas at the top of the run's database list what other
 * tests and the samples left there, so a test of a place elsewhere looks for its own agreement among them.
 */
final class PlaceAgreementsAskedTest extends SignatureRequestsTestCase
{
    use ProgramAgreementsAsked;

    public function test_a_class_in_a_shop_asks_the_shop_s_then_the_building_s_then_the_program_s_each_once(): void
    {
        ['event' => $session, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $this->assertNotNull($rules);
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $expected = [$this->named($shopRules), $this->named($this->placeAgreement), $this->named($rules)];

        $this->assertSame($expected, ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('yours.toSign')), 'The event names each, the agreement the shop lists too once.');
        $at = $this->arrive($session, $person);
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $row): bool => is_array($row) && $row['session']['id'] === $session->public_id));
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
            $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
            $elsewhere = $this->sessions->event('Class in a park', [$this->category], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'A park nearby'), $this->at(10), ['programId' => $program->id]);
            $draft = $this->sessions->event('Class with no place', [$this->category], null, $this->at(11), ['programId' => $program->id], publish: false);
            $checks = $this->app->make(RegistrationChecks::class);
            foreach (['Held elsewhere' => $elsewhere, 'No place yet' => $draft] as $what => $session) {
                $asked = array_map(static fn (array $one): string => $one['document']->public_id, $checks->askedOf($session));
                $this->assertContains($topRules->public_id, $asked, $what);
                $this->assertNotContains($this->placeAgreement->public_id, $asked, $what.': nothing of the test\'s building, which is not at the top.');
            }
        } finally {
            $this->app->make(AreaFixture::class)->retire($top);
        }
    }

    public function test_online_it_asks_its_program_s_documents_alone(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $session = $this->sessions->onlineClass($this->category, $program, $this->at(10));
        $rules = $this->askProgramAgreement($session, $this->programOf($session));

        $this->assertSame([$this->named($rules)], $this->yoursToSign($session, $this->people->withSignIn()));
    }

    public function test_where_no_area_of_its_place_lists_any_it_asks_its_program_s_alone_and_registering_is_taken(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        $rules = $this->askProgramAgreement($session, $this->programOf($session));
        $person = $this->people->withSignIn();

        $this->assertSame([$this->named($rules)], $this->yoursToSign($session, $person));
        $this->assertNotNull($this->registered($session, $person)->confirmed_at, 'Nothing is refused for an agreement nobody listed.');
    }

    public function test_an_id_check_listed_on_the_area_asks_nobody(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        DB::transaction(function () use ($session): void {
            $area = $this->app->make(Areas::class)->inUseForUpdate($this->areaOf($session)->public_id);
            $this->assertInstanceOf(Area::class, $area);
            $this->app->make(AreaRequirements::class)->set($area, [new RequirementToSet(RequirementType::IdentityCheck)]);
        });
        $person = $this->people->withSignIn();

        $this->assertSame([], $this->yoursToSign($session, $person));
        $at = $this->arrive($session, $person, waits: false);
        $this->assertNotNull($at['checkIn']->json('checkedInAt'), 'Checked in at once.');
    }

    public function test_a_session_of_an_event_with_its_on_off_off_asks_nothing_and_a_door_there_still_asks(): void
    {
        ['shop' => $shop] = $this->shopClass();
        $person = $this->member(null);

        $general = $this->sessionWithAgeLines([], $this->at(4), agreementsAsked: false);
        $this->assertSame([], $this->yoursToSign($general, $person), 'A session of an event with its own off asks nothing.');
        $result = $this->app->make(AccessDecision::class)->decide(new AccessQuestion($person, $this->at(10), true, null, AccessCredentialType::Badge, 1, $shop));
        $this->assertFalse($result->allowed);
        $this->assertContains(AccessReason::AgreementMissing, $result->reasons, 'The door asks what its area lists, whatever the class says.');
    }

    public function test_a_class_moved_to_another_area_asks_the_new_place_s_list_from_that_moment(): void
    {
        ['event' => $session, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($shopRules), $this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($session, $person));

        $classroom = $this->ground->area('Classroom')->key;
        foreach ($this->areaRowsOf($session) as $row) {
            $this->byHand($row, ['area_id' => $classroom]);
        }

        $this->assertSame([$this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($session, $person));
    }

    public function test_a_class_in_a_retired_area_whose_one_agreement_was_retired_asks_nothing_and_a_door_reads_the_same(): void
    {
        $areas = $this->app->make(AreaFixture::class);
        $room = $areas->area('Old room');
        $old = $this->agreement('Old room rules');
        $this->list($room, $old);
        $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $session = $this->sessions->twoPriceClass($room, $this->category, $program, $this->at(10));
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($old)], $this->yoursToSign($session, $person));

        $areas->retireStillNamed($room);
        $this->byHand($old, ['retired_at' => CarbonImmutable::now()]);

        $this->assertSame([], $this->yoursToSign($session, $person));
        $this->assertSame([], $this->app->make(AreaRequirements::class)->agreementsAt($this->areaOf($session)->chain()), 'What the door reads is filtered the same.');
    }

    public function test_a_person_under_18_is_asked_both_parts_of_each_and_waits_until_both_of_each_count(): void
    {
        ['event' => $session, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $this->assertNotNull($rules);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrive($session, $minor);
        $both = ['person', 'guardian'];
        $this->assertSame([[$shopRules->public_id, $both, $both], [$this->placeAgreement->public_id, $both, $both], [$rules->public_id, $both, $both]], $this->toSignOf($at['checkIn']));

        foreach ([$shopRules, $this->placeAgreement, $rules] as $document) {
            $this->signDocument($document, $minor, $guardian);
        }
        $this->signDocument($shopRules, $minor);
        $this->signDocument($this->placeAgreement, $minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at, 'The child\'s own part of the program\'s is left.');

        $this->signDocument($rules, $minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at);
    }

    public function test_a_person_who_waits_is_checked_in_by_a_second_check_in_once_what_is_asked_no_longer_holds_them(): void
    {
        ['event' => $session, 'shop' => $shop] = $this->shopClass(carried: false);
        $tapped = $this->people->withSignIn();
        $scanned = $this->people->withSignIn();
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registrations = [];
        foreach ([$tapped, $scanned] as $person) {
            $this->signDocument($this->placeAgreement, $person);
            $registrations[$person->id] = $this->registered($session, $person);
        }
        $pass = $this->app->make(SessionPasses::class)->issue($registrations[$scanned->id])->text();
        $this->travelTo($session->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $scan = fn (): TestResponse => $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/checkIns', ['credential' => $pass], [...$as, 'Idempotency-Key' => 'scan-'.self::idempotencyKey()]);
        $first = $this->checkIn($session, $registrations[$tapped->id], $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $scan()->assertStatus(201)->assertJsonPath('checkedInAt', null);

        $this->checkIn($session, $registrations[$tapped->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn')->assertJsonPath('error.checkIn.checkedInAt', null);
        $scan()->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
        $this->assertSame(0, $this->hooksOf('registration.checkedIn', $registrations[$tapped->id]->public_id));

        $this->app->make(SignedAgreementFixture::class)->requireOn($shop);

        $again = $this->checkIn($session, $registrations[$tapped->id], $as)->assertStatus(201)->assertJsonPath('id', $first->json('id'))->assertJsonPath('toSign', []);
        $this->assertNotNull($again->json('checkedInAt'));
        $this->assertNotNull($scan()->assertStatus(201)->json('checkedInAt'));
        foreach ($registrations as $registration) {
            $this->assertSame(1, $this->hooksOf('registration.checkedIn', $registration->public_id), 'Announced once.');
        }
        $this->checkIn($session, $registrations[$tapped->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
    }

    public function test_a_members_only_agreement_of_the_place_is_not_asked_of_a_nonmember_nor_signed_through_a_request_and_a_widening_asks_it_at_the_next_check_in(): void
    {
        ['event' => $session, 'shopRules' => $shopRules] = $this->shopClass(carried: false);
        $this->setAudience($shopRules, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $nonmember = $this->people->withSignIn();

        $this->assertSame([$this->named($this->placeAgreement)], $this->yoursToSign($session, $nonmember), 'The event names the agreement for everyone alone.');
        $at = $this->arrive($session, $nonmember);
        $this->assertSame([$this->placeAgreement->public_id], $this->idsOf($at['checkIn']), 'The check-in waits on it alone.');
        $checkInId = (string) $at['checkIn']->json('id');
        $this->press($checkInId, $at['as'], body: ['delivery' => 'code', 'documentId' => $shopRules->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->setAudience($shopRules, null);
        $this->signDocument($this->placeAgreement, $nonmember);
        $again = $this->checkIn($session, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $nonmember->id)->sole(), $at['as'])->assertStatus(409)->assertJsonPath('error.code', 'alreadyCheckedIn');
        $this->assertSame([$shopRules->public_id], array_column((array) $again->json('error.checkIn.toSign'), 'documentId'), 'Widened, the next check-in is judged again and waits on it.');
        $this->assertNull($again->json('error.checkIn.checkedInAt'));
    }

    public function test_an_event_answers_what_it_asks_to_be_signed_in_order_and_names_it_in_its_asks(): void
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $this->ground->relist();
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($this->areaOf($session), $shopRules);
        $rules = $this->askProgramAgreement($session, $this->programOf($session));
        $online = $this->sessions->onlineClass($this->category, $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), $this->at(10));
        $onlineRules = $this->askProgramAgreement($online, $this->programOf($online));
        $general = $this->sessionWithAgeLines([], $this->at(4), agreementsAsked: false);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'?include=agreements', headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($shopRules), $this->named($rules)], ApiTestCase::withoutTags($read->json('included.agreements.items')), 'The area\'s, then the program\'s.');
        $this->assertTrue($read->json('agreementsAsked'), 'A class always asks them.');
        $this->assertSame(['It asks you to sign '.$this->named($shopRules)['title'].' and '.$this->named($rules)['title'].'. Each is signed once and kept on your profile.'], $this->agreementAsks($read), 'Named in its asks.');

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$online->public_id.'?include=agreements', headers: $as)->assertStatus(200);
        $this->assertSame([$this->named($onlineRules)], ApiTestCase::withoutTags($read->json('included.agreements.items')), 'Online: the program\'s alone.');

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$general->public_id.'?include=agreements', headers: $as)->assertStatus(200);
        $this->assertSame([[], false], [$read->json('included.agreements.items'), $read->json('agreementsAsked')], 'A session of an event with its on/off off asks none.');
        $this->assertSame([], $this->agreementAsks($read), 'And says nothing of it.');

        $path = '/api/v1/sessions/'.$session->public_id.'/agreements';
        $first = $this->callOperation('GET', $path.'?limit=1', headers: $as)->assertStatus(200);
        $next = $this->callOperation('GET', $path.'?limit=1&cursor='.urlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertSame([[$this->named($shopRules)], [$this->named($rules)], null], [ApiTestCase::withoutTags($first->json('items')), ApiTestCase::withoutTags($next->json('items')), $next->json('nextCursor')], 'Its own list, in order, a page at a time.');
        $this->byHand($session, ['published_at' => null]);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_online_session_of_an_event_with_its_on_off_on_asks_nothing_and_still_takes_no_guests(): void
    {
        $general = $this->sessionWithAgeLines([], $this->at(4), agreementsAsked: false);
        DB::transaction(function () use ($general): void {
            foreach ($this->areaRowsOf($general) as $row) {
                $row->delete();
            }
        });
        $this->byHand($general, ['place_type' => SessionPlaceType::Online->value, 'online_link' => 'https://meet.example.org/talk', 'guest_limit' => 2]);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];
        $this->callOperation('GET', '/api/v1/sessions/'.$general->public_id, headers: $as)->assertStatus(200)->assertJsonPath('guestLimit', 2);

        $this->byHand($this->programOf($general), ['agreements_asked' => true]);

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$general->public_id.'?include=agreements', headers: $as)->assertStatus(200);
        $this->assertSame([[], [], true, 0], [$read->json('included.agreements.items'), $read->json('yours.toSign') ?? [], $read->json('agreementsAsked'), $read->json('guestLimit')], 'Nothing to sign, and no guests while the on/off is on.');
    }

    public function test_an_area_s_chain_never_reads_what_the_areas_at_the_top_list(): void
    {
        $top = $this->app->make(AreaFixture::class)->area('Top');
        $topRules = $this->agreement('Site rules');
        $this->list($top, $topRules);
        try {
            $session = $this->twoPriceClass(0, 0, 0);
            $this->ground->relist();

            $this->assertSame([], $this->yoursToSign($session, $this->people->withSignIn()), 'Its area and those above list nothing, and the other tree\'s top is not read.');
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
        $program = $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0));
        $session = $this->sessions->twoPriceClass($room, $this->category, $program, $this->at(10));
        $person = $this->people->withSignIn();
        $this->assertSame([$this->named($old)], $this->yoursToSign($session, $person));

        $areas->retireStillNamed($room);
        $this->byHand($old, ['signing' => false]);

        $this->assertSame([], $this->yoursToSign($session, $person));
        $this->assertSame([], $this->app->make(AreaRequirements::class)->agreementsAt($this->areaOf($session)->chain()), 'What the door reads is filtered the same.');
    }

    public function test_a_class_asks_what_is_required_for_events_then_its_place_s_then_its_program_s_and_online_its_program_s_alone(): void
    {
        ['event' => $session, 'shopRules' => $shopRules, 'rules' => $rules] = $this->shopClass();
        $online = $this->sessions->onlineClass($this->category, $this->ground->twoPriceProgram($this->money(0), $this->money(0), $this->money(0)), $this->at(10));
        $onlineRules = $this->askProgramAgreement($online, $this->programOf($online));
        $forSessions = $this->agreement('Rules for classes');
        $forDoors = $this->agreement('Rules for doors');
        $person = $this->people->withSignIn();

        $this->app->make(TestAgreements::class)->whileRequired([[$forSessions, [AgreementRequiredFor::Events]], [$forDoors, [AgreementRequiredFor::Access]], [$shopRules, [AgreementRequiredFor::Events]]], function () use ($session, $online, $onlineRules, $forSessions, $shopRules, $rules, $person): void {
            $this->assertNotNull($rules);
            $this->assertSame([$this->named($shopRules), $this->named($forSessions), $this->named($this->placeAgreement), $this->named($rules)], $this->yoursToSign($session, $person), 'Required for events first, in the order made, then the place\'s, then the program\'s, each once; nothing required for doors.');
            $this->assertSame([$this->named($onlineRules)], $this->yoursToSign($online, $person), 'Online: the program\'s alone.');
            $at = $this->arrive($session, $person);
            $this->assertSame([$shopRules->public_id, $forSessions->public_id, $this->placeAgreement->public_id, $rules->public_id], $this->idsOf($at['checkIn']), 'The check-in waits on the same, in the same order.');
        });
    }

    public function test_a_session_of_an_event_asks_what_is_required_for_events_with_its_on_off_on_and_nothing_with_it_off(): void
    {
        $asking = $this->sessionWithAgeLines([], $this->at(4), agreementsAsked: true);
        $notAsking = $this->sessionWithAgeLines([], $this->at(5), agreementsAsked: false);
        $forSessions = $this->agreement('Rules for events');
        $person = $this->people->withSignIn();

        $this->app->make(TestAgreements::class)->whileRequired([[$forSessions, [AgreementRequiredFor::Events]]], function () use ($asking, $notAsking, $forSessions, $person): void {
            $this->assertSame([$this->named($forSessions), $this->named($this->placeAgreement)], $this->yoursToSign($asking, $person));
            $read = $this->callOperation('GET', '/api/v1/sessions/'.$notAsking->public_id.'?include=agreements', headers: $this->signedIn(person: $person)[1])->assertStatus(200);
            $this->assertSame([[], [], false], [$read->json('included.agreements.items'), $read->json('yours.toSign') ?? [], $read->json('agreementsAsked')], 'Off: nothing required for events, nothing of its place, and its program asks nothing.');
        });
    }

    public function test_a_door_asks_what_is_required_for_entering_then_its_area_s_and_never_what_is_required_for_events_alone(): void
    {
        ['shop' => $shop, 'shopRules' => $shopRules] = $this->shopClass(carried: false);
        $forSessions = $this->agreement('Rules for events');
        $forDoors = $this->agreement('Rules for doors');
        $person = $this->member(null);

        $this->app->make(TestAgreements::class)->whileRequired([[$forSessions, [AgreementRequiredFor::Events, AgreementRequiredFor::Membership]], [$forDoors, [AgreementRequiredFor::Access]]], function () use ($shop, $shopRules, $forDoors, $person): void {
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
     * The words of a session's asks of the agreements it asks to be signed.
     *
     * @param  TestResponse<Response>  $read  The session's answer.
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
     * agreement, the shop its own rules and the agreement again, and the program carries one agreement or none.
     *
     * @param  bool  $carried  Whether the program carries an agreement.
     * @return array{event: Session, shop: Area, shopRules: Document, rules: ?Document}
     */
    private function shopClass(bool $carried = true): array
    {
        $session = $this->twoPriceClass(0, 0, 0);
        $program = $this->programOf($session);
        $rules = $carried ? $this->askProgramAgreement($session, $program) : null;
        $shop = $this->areaOf($session);
        $shopRules = $this->agreement('Shop rules');
        $this->app->make(SignedAgreementFixture::class)->requireOn($shop, $shopRules, $this->placeAgreement);

        return ['event' => $session, 'shop' => $shop, 'shopRules' => $shopRules, 'rules' => $rules];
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
     * The area a session is held in.
     *
     * @param  Session  $session  The session.
     */
    private function areaOf(Session $session): Area
    {
        return (new Area)->newQuery()->whereKey($this->firstAreaKey($session))->firstOrFail();
    }

    /**
     * What a session names to a person as still to sign, through the session's own read.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     * @return mixed The list, its tags taken off.
     */
    private function yoursToSign(Session $session, Person $person): mixed
    {
        return ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));
    }

    /**
     * A person registered for a class, who arrives at it, checked in by a person who teaches it.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  Who arrives.
     * @param  bool  $waits  Whether they wait to sign.
     * @return array{checkIn: TestResponse<Response>, as: array<string, string>}
     */
    private function arrive(Session $session, Person $person, bool $waits = true): array
    {
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $registration = $this->registered($session, $person);
        $this->travelTo($session->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $checkIn = $this->checkIn($session, $registration, $as)->assertStatus(201);
        $this->assertSame($waits, $checkIn->json('checkedInAt') === null);

        return ['checkIn' => $checkIn, 'as' => $as];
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
     * The rows of the areas a session books.
     *
     * @param  Session  $session  The session.
     * @return list<SessionArea>
     */
    private function areaRowsOf(Session $session): array
    {
        return array_values((new SessionArea)->newQuery()->where('session_id', $session->id)->orderBy('id')->get()->all());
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
