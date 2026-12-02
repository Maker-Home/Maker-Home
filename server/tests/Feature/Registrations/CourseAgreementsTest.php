<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessAgreements;
use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Resources\Registrations\CheckInToSign;
use App\Http\Resources\Registrations\Registrant;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\Registrations;
use App\Services\Registrations\SignatureRequestNotices;
use App\Services\Registrations\SignatureRequests;
use App\Support\ActedBy;
use App\Support\Audit\Actor;
use App\Support\Documents\DocumentChange;
use App\Support\Documents\DocumentWriting;
use App\Support\Memberships\MembershipFacts;
use App\Support\Notifications\NotificationTarget;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * What a class asks to be signed (docs/design.md CNT-7, AGR-4, AGR-5, AGR-6, AGR-8, EVT-12): the agreement, where it
 * asks it, then each agreement its course carries, by the one rule of who is current, in an organization whose
 * time zone is not UTC. Each is named to the person in `yours.toSign` until they are current in it, and again
 * once a new version's day to sign again by comes; registering is offered all of them and holds for none; the
 * roster and the check-in say each that is left, with who still signs it; and a check-in waits until the last is
 * current, however it is signed: through a code or a link that asks one document, on paper, or on their own. It
 * waits so for a document added to the course after the person arrived, for a check-in an integration key or an
 * admin who does not teach the class made, and for a registration an import brought. The course's documents are
 * asked in its order, as it is reordered, and the agreement it also carries once. A request may not name another
 * course's document, and one whose document is retired after it was made reads ended and signs nothing. A
 * general event, and a door, ask the agreement alone, and a retired document is asked by nobody. The confirmation
 * names the course's documents, each with its link.
 *
 * Its tests of the statements the roster, the check-in list and a person's list of events cost take seconds, so
 * they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CourseAgreementsTest extends SignatureRequestsTestCase
{
    use CourseAgreementsAsked;

    /** At most how many statements each further class adds to a signed-in person's list of events: the event's own check of whether the person may register. */
    private const int LIST_STATEMENTS_A_CLASS = 42;

    /** How many statements a class's check-in list costs, however many check-ins it holds. */
    private const int CHECK_IN_LIST_STATEMENTS = 38;

    /** What checking people in at any class asks. */
    private const array CHECKING_IN = [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView];

    /** The agreement the class's course asks, made by {@see classAsking()}. */
    private Document $rules;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
    }

    public function test_yours_names_the_agreement_then_the_course_s_agreement_until_each_is_signed_and_again_from_a_new_version_s_day(): void
    {
        $event = $this->classAsking();
        $person = $this->people->withSignIn();
        $toSign = fn (): mixed => ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));

        $this->assertSame([$this->named($this->placeAgreement, 1), $this->named($this->rules, 1)], $toSign(), 'Before either is signed, the agreement first.');
        $this->signDocument($this->rules, $person);
        $this->assertSame([$this->named($this->placeAgreement, 1)], $toSign(), 'After the course\'s agreement.');
        $this->signAgreement($person);
        $this->assertSame([], $toSign(), 'After both.');

        $day = MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), 2);
        $this->app->make(TestAgreements::class)->publish($this->rules, 'The second text of the rules.', $day);
        $this->assertSame([], $toSign(), 'Before the new version\'s day nothing is named.');
        $this->travelTo(CarbonImmutable::createFromFormat('!Y-m-d', $day, 'America/New_York'));
        $this->assertSame([$this->named($this->rules, 2)], $toSign(), 'From its day the new version is.');
    }

    public function test_a_course_s_agreement_for_its_registrants_is_asked_of_nobody_before_they_register_and_at_their_check_in(): void
    {
        $event = $this->classAsking();
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentBook::class)->change($this->rules, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::CourseRegistrants)), null));
        $person = $this->people->withSignIn();
        $toSign = fn (): mixed => ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign'));

        $this->assertSame([$this->named($this->placeAgreement, 1)], $toSign(), 'Before registering, the course\'s agreement is not theirs to sign.');
        $at = $this->arrive($event, $person);
        $this->assertSame([$this->placeAgreement->public_id, $this->rules->public_id], array_column($this->toSignOf($at['checkIn']), 0), 'Registered, the check-in waits on it too.');
    }

    public function test_a_person_under_18_is_named_each_until_both_parts_of_it_count(): void
    {
        $event = $this->classAsking();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrive($event, $minor);
        $this->assertSame([[$this->placeAgreement->public_id, ['person', 'guardian'], ['person', 'guardian']], [$this->rules->public_id, ['person', 'guardian'], ['person', 'guardian']]], $this->toSignOf($at['checkIn']));

        $this->signDocument($this->rules, $minor, $guardian);
        $this->signAgreement($minor, $guardian);
        $this->signAgreement($minor);
        $this->assertSame([[$this->rules->public_id, ['person'], ['person', 'guardian']]], $this->toSignOf($this->rosterRow($event, $minor, $at['as'])), 'The guardian\'s part alone leaves the child\'s own.');
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkIn']->json('id'))->checked_in_at);

        $this->signDocument($this->rules, $minor);
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow($at['checkIn']->json('id'))->checked_in_at, 'Both parts of both: checked in.');
        $this->assertSame([], $this->rosterRow($event, $minor, $at['as'])['toSign']);
    }

    public function test_registering_offers_both_and_registers_without_either(): void
    {
        $event = $this->classAsking();
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $this->assertTrue($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->json('yours.mayRegister'), 'Neither holds registering back.');

        $registration = $this->registered($event, $person);

        $this->assertNotNull($registration->confirmed_at);
        $this->assertSame([$this->named($this->placeAgreement, 1), $this->named($this->rules, 1)], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->json('yours.toSign')), 'Registered, both are still offered.');
    }

    public function test_the_check_in_waits_until_the_last_is_current_in_either_order(): void
    {
        $event = $this->classAsking();
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->registered($event, $first);
        $this->registered($event, $second);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $arrived = [];
        foreach ([$first, $second] as $person) {
            $arrived[$person->id] = $this->checkIn($event, $this->registrationOf($event, $person), $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);
        }
        $this->assertSame([[$this->placeAgreement->public_id, ['person'], ['person']], [$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($arrived[$first->id]), 'The check-in says each left.');

        $this->signAgreement($first);
        $this->signDocument($this->rules, $second);
        $this->deliverSignatureHooks($first);
        $this->deliverSignatureHooks($second);
        foreach ([$first, $second] as $person) {
            $this->assertNull($this->checkInNow($arrived[$person->id]->json('id'))->checked_in_at, 'One of two checks in nothing.');
        }

        $this->signDocument($this->rules, $first);
        $this->signAgreement($second);
        $this->deliverSignatureHooks($first);
        $this->deliverSignatureHooks($second);
        foreach ([$first, $second] as $person) {
            $this->assertNotNull($this->checkInNow($arrived[$person->id]->json('id'))->checked_in_at, 'The last checks them in, whichever it is.');
        }
        $this->assertSame([], $this->rosterRow($event, $first, $as)['toSign']);
    }

    public function test_a_code_asks_the_agreement_first_then_the_course_s_agreement_and_the_second_checks_in(): void
    {
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());
        $checkInId = (string) $at['checkIn']->json('id');

        $placeAgreementCode = $this->press($checkInId, $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->placeAgreement->public_id);
        $this->signThrough($placeAgreementCode, $this->placeAgreement)->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->deliverSignatureHooks($at['person']);
        $this->assertNull($this->checkInNow($checkInId)->checked_in_at, 'The course\'s agreement is still to sign.');
        $this->assertSame([[$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($this->rosterRow($event, $at['person'], $at['as'])));

        $older = $this->press($checkInId, $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->rules->public_id);
        $rulesCode = $this->press($checkInId, $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->rules->public_id);
        $this->assertSame('ended', $this->statusOf($older), 'The newest code for the person is the one that works.');
        $this->signThrough($rulesCode, $this->placeAgreement)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->signThrough($rulesCode, $this->rules)->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->deliverSignatureHooks($at['person']);

        $this->assertNotNull($this->checkInNow($checkInId)->checked_in_at);
    }

    public function test_a_request_names_a_document_still_to_sign_and_a_link_for_the_course_s_agreement_checks_in(): void
    {
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());
        $checkInId = (string) $at['checkIn']->json('id');
        $this->signAgreement($at['person']);

        $refused = $this->press($checkInId, $at['as'], body: ['delivery' => 'code', 'documentId' => $this->placeAgreement->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame("{$at['person']->display_name} has nothing left to sign there.", $refused->json('error.message'));
        $this->assertSame(['documentId'], array_keys((array) $refused->json('error.fields')));
        $this->press($checkInId, $at['as'], body: ['delivery' => 'code', 'documentId' => $this->unknownId()->value])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $made = $this->press($checkInId, $at['as'], body: ['delivery' => 'email', 'documentId' => $this->rules->public_id])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->rules->public_id);
        $this->sendLinks();
        $mail = $this->linkMailTo($at['person']);
        $this->assertSame('Laser safety rules', $mail->parameters['agreement']);
        $token = $this->exchanged($this->secretOf($mail));
        $this->signThroughToken((string) $made->json('id'), $token, $this->rules)->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->deliverSignatureHooks($at['person']);

        $this->assertNotNull($this->checkInNow($checkInId)->checked_in_at);
    }

    public function test_paper_signatures_check_in_once_both_are_on_record(): void
    {
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());
        [, $admin] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView, Permission::MembersPersonView]);
        $today = $this->app->make(MembershipDays::class)->today();
        $paper = fn (Document $document): TestResponse => $this->callOperation('POST', '/api/v1/people/'.$at['person']->public_id.'/paperSignatures', ['documentId' => $document->public_id, 'versionNumber' => 1, 'signedOn' => $today, 'nameAsSigned' => 'Paper Signer'], [...$admin, 'Idempotency-Key' => 'paper-'.$this->unknownId()->value]);

        $paper($this->rules)->assertStatus(201);
        $this->deliverSignatureHooks($at['person']);
        $this->assertNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at, 'The agreement is still to sign.');
        $paper($this->placeAgreement)->assertStatus(201);
        $this->deliverSignatureHooks($at['person']);

        $this->assertNotNull($this->checkInNow((string) $at['checkIn']->json('id'))->checked_in_at);
    }

    public function test_a_class_that_asks_no_agreement_asks_the_course_s_agreement_alone_and_a_request_left_without_a_document_asks_it(): void
    {
        $event = $this->classAsking(placeAgreement: false);
        $at = $this->arrive($event, $this->people->withSignIn());
        $this->assertSame([[$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($at['checkIn']));

        $this->press((string) $at['checkIn']->json('id'), $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->rules->public_id);
    }

    public function test_a_general_event_asks_the_agreement_alone_and_a_door_asks_what_its_area_lists_alone(): void
    {
        $this->classAsking();
        $person = $this->people->withSignIn();
        $general = $this->eventWithAgeLines([], $this->at(4), agreementsAsked: true);
        $this->assertSame([$this->named($this->placeAgreement, 1)], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $this->signedIn(person: $person)[1])->json('yours.toSign')));

        $this->signAgreement($person);
        $facts = $this->app->make(AreaFixture::class)->area();
        $door = (new Area)->newQuery()->where('public_id', $facts->id)->firstOrFail();
        $this->app->make(SignedAgreementFixture::class)->requireOn($door, $this->placeAgreement);
        $this->assertSame([], $this->app->make(AccessAgreements::class)->notCurrentIn($person, $door->chain(), $this->app->make(MembershipDays::class)->now()), 'The course\'s agreement unsigned, a door asks what its area lists alone.');
    }

    public function test_a_retired_document_and_one_that_need_not_be_signed_are_asked_by_nobody(): void
    {
        $event = $this->classAsking();
        $handout = $this->app->make(DocumentBook::class)->create(new DocumentWriting('Handout '.bin2hex(random_bytes(4)), "Bring closed shoes.\n"), null, false, ActedBy::system());
        $this->assertInstanceOf(Document::class, $handout);
        $this->carried($event, [$handout, $this->rules]);
        $this->byHand($this->rules, ['retired_at' => CarbonImmutable::now()]);
        $person = $this->people->withSignIn();

        $this->assertSame([$this->named($this->placeAgreement, 1)], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $person)[1])->json('yours.toSign')));
    }

    public function test_the_confirmation_names_each_document_of_the_course_the_person_reads_with_its_link(): void
    {
        $event = $this->classAsking();
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $general = $this->registered($this->eventWithAgeLines([], $this->at(4)), $person);
        $notices = $this->app->make(RegistrationNotices::class);

        $this->assertTrue($notices->send(RegistrationNotices::REGISTERED, $registration->public_id));
        $this->assertTrue($notices->send(RegistrationNotices::REGISTERED, $general->public_id));

        $this->assertSame('Laser safety rules: '.self::FRONTEND.'/portal/documents/'.$this->rules->public_id, $this->confirmationOf($registration)['documents']);
        $this->assertSame('', $this->confirmationOf($general)['documents'], 'A general event carries none.');
    }

    public function test_a_document_added_to_the_course_after_the_person_arrived_holds_their_check_in_until_it_is_signed(): void
    {
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());
        $checkInId = (string) $at['checkIn']->json('id');
        $added = $this->agreement('Dust collection rules');
        $this->carried($event, [$this->rules, $added]);

        $this->signAgreement($at['person']);
        $this->signDocument($this->rules, $at['person']);
        $this->deliverSignatureHooks($at['person']);
        $this->assertNull($this->checkInNow($checkInId)->checked_in_at, 'The document added since is still to sign.');
        $this->assertSame([[$added->public_id, ['person'], ['person']]], $this->toSignOf($this->rosterRow($event, $at['person'], $at['as'])));

        $this->signDocument($added, $at['person']);
        $this->deliverSignatureHooks($at['person']);
        $this->assertNotNull($this->checkInNow($checkInId)->checked_in_at);
    }

    public function test_two_documents_of_the_course_are_asked_in_its_order_and_in_the_new_order_once_it_is_reordered(): void
    {
        $event = $this->classAsking();
        $second = $this->agreement('Dust collection rules');
        $this->carried($event, [$this->rules, $second]);
        $at = $this->arrive($event, $this->people->withSignIn());
        $documentsOf = static fn (array $toSign): array => array_map(static fn (array $one): string => $one[0], $toSign);
        $this->assertSame([$this->placeAgreement->public_id, $this->rules->public_id, $second->public_id], $documentsOf($this->toSignOf($at['checkIn'])));

        $this->carried($event, [$second, $this->rules]);
        $this->assertSame([$this->placeAgreement->public_id, $second->public_id, $this->rules->public_id], $documentsOf($this->toSignOf($this->rosterRow($event, $at['person'], $at['as']))), 'Reordered, the course\'s new order.');
        $this->signAgreement($at['person']);
        $this->press((string) $at['checkIn']->json('id'), $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $second->public_id);
    }

    public function test_the_agreement_also_carried_by_the_course_is_asked_once(): void
    {
        $event = $this->classAsking();
        $this->carried($event, [$this->rules, $this->placeAgreement]);
        $person = $this->people->withSignIn();

        $this->assertSame([$this->named($this->placeAgreement, 1), $this->named($this->rules, 1)], ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->json('yours.toSign')));
        $at = $this->arrive($event, $person);
        $this->assertSame([[$this->placeAgreement->public_id, ['person'], ['person']], [$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($at['checkIn']));
    }

    public function test_a_check_in_by_an_integration_key_and_by_an_admin_who_does_not_teach_the_class_waits_as_an_instructor_s_does(): void
    {
        $event = $this->classAsking();
        $byKey = $this->people->withSignIn();
        $byAdmin = $this->people->withSignIn();
        $this->registered($event, $byKey);
        $this->registered($event, $byAdmin);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $callers = [$byKey->id => KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::CHECKING_IN)), $byAdmin->id => $this->signedIn(self::CHECKING_IN)[1]];
        $arrived = [];
        foreach ([$byKey, $byAdmin] as $person) {
            $arrived[$person->id] = $this->checkIn($event, $this->registrationOf($event, $person), $meeting, $callers[$person->id])->assertStatus(201)->assertJsonPath('checkedInAt', null);
            $this->assertSame([[$this->placeAgreement->public_id, ['person'], ['person']], [$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($arrived[$person->id]));
        }

        foreach ([$byKey, $byAdmin] as $person) {
            $this->signAgreement($person);
            $this->deliverSignatureHooks($person);
            $this->assertNull($this->checkInNow((string) $arrived[$person->id]->json('id'))->checked_in_at, 'The course\'s agreement is still to sign.');
            $this->signDocument($this->rules, $person);
            $this->deliverSignatureHooks($person);
            $this->assertNotNull($this->checkInNow((string) $arrived[$person->id]->json('id'))->checked_in_at);
        }
    }

    public function test_a_request_naming_a_document_of_another_course_is_refused(): void
    {
        $this->classAsking();
        $another = $this->rules;
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());

        $this->press((string) $at['checkIn']->json('id'), $at['as'], body: ['delivery' => 'code', 'documentId' => $another->public_id])->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_registration_the_import_brought_is_asked_at_its_check_in_what_the_course_asks(): void
    {
        $event = $this->classAsking();
        $person = $this->people->withSignIn();
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'importRun:sample');
        $brought = $this->app->make(ActorContext::class)->actingAs($import, fn (): Registration|Refusal => $this->app->make(Registrations::class)->bring($event, $person, 0));
        $this->assertInstanceOf(Registration::class, $brought);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);

        $arrived = $this->checkIn($event, $brought, $meeting, $this->signedIn(person: $teacher)[1])->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $this->assertSame([[$this->placeAgreement->public_id, ['person'], ['person']], [$this->rules->public_id, ['person'], ['person']]], $this->toSignOf($arrived));
        $this->signAgreement($person);
        $this->signDocument($this->rules, $person);
        $this->deliverSignatureHooks($person);
        $this->assertNotNull($this->checkInNow((string) $arrived->json('id'))->checked_in_at);
    }

    public function test_a_request_whose_document_is_retired_after_it_was_made_reads_ended_and_signing_through_it_is_refused(): void
    {
        $event = $this->classAsking();
        $at = $this->arrive($event, $this->people->withSignIn());
        $this->signAgreement($at['person']);
        $made = $this->press((string) $at['checkIn']->json('id'), $at['as'])->assertStatus(201)->assertJsonPath('agreement.documentId', $this->rules->public_id);
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();

        $this->byHand($this->rules, ['retired_at' => CarbonImmutable::now()]);

        $this->assertSame([], $this->app->make(SignatureRequests::class)->askedVersionsOf([$stored]), 'The request\'s own reading asks nothing of a retired document.');
        $this->assertSame('ended', $this->statusOf($made));
        $refused = $this->sign($made, ['documentId' => $this->rules->public_id, 'versionNumber' => 1])->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused');
        $this->assertSame(SignatureRequests::refused()->message, $refused->json('error.message'), 'The words of a request that has ended.');
    }

    #[Group('slow')]
    public function test_the_roster_s_answer_costs_the_same_statements_for_three_registrants_as_for_thirty(): void
    {
        $event = $this->classAsking();
        $this->byHand($this->courseOf($event), ['seats' => 40]);
        // The answer the roster and the check-ins give; who the caller may see is asked before, person by person, as it is already.
        $answers = $this->app->make(RegistrationAnswers::class);
        $registrations = fn (): array => array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        $roster = function () use ($answers, $event, $registrations): void {
            $answers->registrants($event, $registrations());
        };
        $add = function (int $count) use ($event): void {
            for ($made = 0; $made < $count; $made++) {
                $person = $this->people->withSignIn();
                $this->registered($event, $person);
                if ($made % 2 === 0) {
                    $this->signDocument($this->rules, $person);
                }
            }
        };
        $add(3);
        $few = $this->statementsOf($roster);
        $add(27);
        $many = $this->statementsOf($roster);

        $this->assertSame($few, $many);
        $listed = $answers->registrants($event, $registrations());
        $this->assertCount(30, $listed);
        $this->assertCount(16, array_filter($listed, fn (Registrant $registrant): bool => array_map(static fn (CheckInToSign $one): string => $one->documentId->value, $registrant->toSign) === [$this->placeAgreement->public_id]), 'Those who signed the course\'s agreement have the agreement alone left.');
    }

    #[Group('slow')]
    public function test_a_signed_in_person_s_list_of_events_reads_the_courses_documents_once_for_two_classes_as_for_ten(): void
    {
        $as = $this->signedIn(person: $this->people->withSignIn())[1];
        $classes = [];
        $add = function (int $count) use (&$classes): void {
            for ($made = 0; $made < $count; $made++) {
                $class = $this->classAsking();
                $this->carried($class, [$this->rules, $this->agreement('Dust collection rules')]);
                $classes[] = $class;
            }
        };
        $today = CarbonImmutable::now()->utc();
        $path = '/api/v1/events?from='.$today->subDay()->format('Y-m-d').'&until='.$today->addDays(30)->format('Y-m-d').'&categoryId='.$this->category->id;
        $read = function () use ($path, $as, &$classes): void {
            $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(count($classes), 'items')->assertJsonCount(3, 'items.0.yours.toSign');
        };
        $add(2);
        $few = $this->statementsLogged($read);
        $add(8);
        $many = $this->statementsLogged($read);

        // What each class asks to be signed is read once for the page: the courses' documents in one statement (once more for
        // the documents each class shows, and once more for what each event answers it asks), the person's signatures of them all in one. What still grows with the classes is
        // each event's own check of whether the person may register, which reads the agreement again among the rest.
        $this->assertSame([3, 3], [$this->naming($few, '"course_documents"'), $this->naming($many, '"course_documents"')], 'The courses\' documents are read once for what is to sign.');
        $this->assertSame([1, 1], [$this->naming($few, 'from "agreement_signatures"'), $this->naming($many, 'from "agreement_signatures"')], 'The person\'s signatures are read once.');
        $this->assertLessThanOrEqual(8 * self::LIST_STATEMENTS_A_CLASS, count($many) - count($few), 'Eight more classes add no more than each event\'s own check.');
    }

    #[Group('slow')]
    public function test_the_check_in_list_costs_the_same_statements_for_three_check_ins_as_for_thirty(): void
    {
        $event = $this->classAsking();
        $this->carried($event, [$this->rules, $this->agreement('Dust collection rules')]);
        $this->byHand($this->courseOf($event), ['seats' => 40]);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        [$meeting] = $this->meetings($event);
        $people = [];
        for ($made = 0; $made < 30; $made++) {
            $person = $this->people->withSignIn();
            $this->registered($event, $person);
            if ($made % 2 === 0) {
                $this->signDocument($this->rules, $person);
            }
            $people[] = $person;
        }
        $this->travelTo($meeting->starts_at);
        $as = $this->signedIn(person: $teacher)[1];
        $arrive = function (array $arriving) use ($event, $meeting, $as): void {
            foreach ($arriving as $person) {
                $this->checkIn($event, $this->registrationOf($event, $person), $meeting, $as)->assertStatus(201);
            }
        };
        $checkIns = 0;
        $read = function () use ($event, $as, &$checkIns): void {
            $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as)->assertStatus(200)->assertJsonCount($checkIns, 'items');
        };
        $arrive(array_slice($people, 0, 3));
        $checkIns = 3;
        $few = count($this->statementsLogged($read));
        $arrive(array_slice($people, 3));
        $checkIns = 30;
        $many = count($this->statementsLogged($read));

        $this->assertSame([self::CHECK_IN_LIST_STATEMENTS, self::CHECK_IN_LIST_STATEMENTS], [$few, $many]);
    }

    /**
     * A class of a course for everyone, free, ten days from now, that asks the agreement or not and carries one
     * agreement nobody has signed, made here as {@see rules}.
     *
     * @param  bool  $placeAgreement  Whether its course asks the agreement.
     */
    private function classAsking(bool $placeAgreement = true): Event
    {
        $event = $this->twoPriceClass(0, 0, 0);
        $this->rules = $this->askCourseAgreement($event, $this->courseOf($event), $placeAgreement);

        return $event;
    }

    /**
     * Set the documents of a class's course, past the operations.
     *
     * @param  Event  $event  The class.
     * @param  list<Document>  $documents  The documents, in order.
     */
    private function carried(Event $event, array $documents): void
    {
        $course = $this->courseOf($event);
        $this->assertNull(DB::transaction(fn (): ?Refusal => $this->app->make(AttachedDocuments::class)->setOnCourse($course, $documents)));
    }

    /**
     * A person registered for a class, who arrives at its meeting, checked in by a person who teaches it.
     *
     * @param  Event  $event  The class.
     * @param  Person  $person  Who arrives.
     * @return array{person: Person, checkIn: TestResponse<Response>, as: array<string, string>, meeting: EventMeeting}
     */
    private function arrive(Event $event, Person $person): array
    {
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->signedIn(person: $teacher)[1];

        return ['person' => $person, 'checkIn' => $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null), 'as' => $as, 'meeting' => $meeting];
    }

    /**
     * A person's registration for a class.
     *
     * @param  Event  $event  The class.
     * @param  Person  $person  The person.
     */
    private function registrationOf(Event $event, Person $person): Registration
    {
        return $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->sole();
    }

    /**
     * A person's row of a class's roster.
     *
     * @param  Event  $event  The class.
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
     * What a check-in's or a roster row's `toSign` holds: each document's id, who still signs it and its parts.
     *
     * @param  TestResponse<Response>|array<string, mixed>  $answer  The check-in's answer, or a roster row.
     * @return list<array{0: string, 1: array<mixed>, 2: array<mixed>}>
     */
    private function toSignOf(TestResponse|array $answer): array
    {
        $rows = $answer instanceof TestResponse ? (array) $answer->json('toSign') : (array) ($answer['toSign'] ?? []);

        return array_values(array_map(static fn (mixed $row): array => is_array($row) ? [(string) $row['documentId'], (array) $row['stillToSign'], (array) $row['signers']] : ['', [], []], $rows));
    }

    /**
     * What `yours.toSign` names a document as: its id, the number of the version asked and that version's title.
     *
     * @param  Document  $document  The document.
     * @param  int  $versionNumber  The number of its current version.
     * @return array{documentId: string, versionNumber: int, title: string}
     */
    private function named(Document $document, int $versionNumber): array
    {
        $version = $this->app->make(TestAgreements::class)->findVersion($document, $versionNumber);
        $this->assertNotNull($version);

        return ['documentId' => $document->public_id, 'versionNumber' => $versionNumber, 'title' => $version->title];
    }

    /**
     * Sign a document through a request made with a code, with its current version.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     * @param  Document  $document  The document signed.
     * @return TestResponse<Response>
     */
    private function signThrough(TestResponse $made, Document $document): TestResponse
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$document])[$document->id];

        return $this->sign($made, ['documentId' => $document->public_id, 'versionNumber' => $version->number]);
    }

    /**
     * Sign a document through a request with the token of its emailed link, with its current version.
     *
     * @param  string  $requestId  The request's id.
     * @param  array<string, string>  $token  The token's headers.
     * @param  Document  $document  The document signed.
     * @return TestResponse<Response>
     */
    private function signThroughToken(string $requestId, array $token, Document $document): TestResponse
    {
        $version = $this->app->make(TestAgreements::class)->currentVersions([$document])[$document->id];
        $body = ['documentId' => $document->public_id, 'versionNumber' => $version->number, 'nameAsSigned' => 'Sample Signer'];

        return $this->callOperation('POST', '/api/v1/signatureRequests/'.$requestId.'/agreementSignatures', $body, [...$token, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value]);
    }

    /**
     * The one mail of a request's link the person was sent.
     *
     * @param  Person  $person  The person.
     */
    private function linkMailTo(Person $person): NotificationTarget
    {
        $found = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === SignatureRequestNotices::REQUESTED && $sent['target']->recipient->person?->id === $person->id));
        $this->assertCount(1, $found);

        return $found[0]['target'];
    }

    /**
     * The values the one confirmation of a registration was sent with.
     *
     * @param  Registration  $registration  The registration.
     * @return array<string, string>
     */
    private function confirmationOf(Registration $registration): array
    {
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $notice): bool => $notice['key'] === RegistrationNotices::REGISTERED && $notice['origin'] === RegistrationNotices::REGISTERED.'.'.$registration->public_id));
        $this->assertCount(1, $sent);

        return $sent[0]['target']->parameters;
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
     * The statements a read makes, after the same read once before.
     *
     * @param  \Closure(): mixed  $read  The read.
     * @return list<string>
     */
    private function statementsLogged(\Closure $read): array
    {
        $read();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return array_map(static fn (array $entry): string => (string) $entry['query'], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /**
     * How many of some statements name a text.
     *
     * @param  list<string>  $statements  The statements.
     * @param  string  $text  The text.
     */
    private function naming(array $statements, string $text): int
    {
        return count(array_filter($statements, static fn (string $statement): bool => str_contains($statement, $text)));
    }

    /**
     * How many statements a read makes, after the same read once before.
     *
     * @param  \Closure(): mixed  $read  The read.
     */
    private function statementsOf(\Closure $read): int
    {
        return count($this->statementsLogged($read));
    }
}
