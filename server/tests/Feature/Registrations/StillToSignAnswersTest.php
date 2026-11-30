<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Households;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Registrations\ListPersonEventRegistrationsRequest;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentBook;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Documents\DocumentWriting;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * What the screens of a course's documents read from the server (docs/design.md AGR-5, CNT-7, EVT-11, POR-8), the
 * clock stopped: each document still to sign is named by the title of the version asked, on an event's `yours`
 * (an event walk-in code's is held in {@see CourseAgreementWalkInTest}); a person's list of registrations says, for each one not canceled whose event has
 * not ended, what is still to sign, to the person and to a guardian reading a child's, while either part of a child's
 * is missing, and only to a caller who may read that person's agreements: never to another adult of the household,
 * its payer who is not the guardian, or a caller that views registrations and not agreements; every other answer of a registration says null. An
 * event says whether its first meeting has started, and leaves it out of the short answer. What an event is to the
 * caller says whether they may message the people registered, as the send itself would let them. What is still to
 * sign costs a person's list of registrations the same statements for three as for thirty.
 *
 * Its test of the statements takes seconds, so it is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class StillToSignAnswersTest extends AttendanceTestCase
{
    use CourseAgreementsAsked;

    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [PagedListRequest::class, ListPersonEventRegistrationsRequest::class];

    /** The agreement the class's course carries, made by {@see classAsking()}. */
    private Document $pledge;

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

    public function test_yours_names_each_document_by_the_title_of_the_version_asked(): void
    {
        $event = $this->classAsking(10);
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $yours = fn (): mixed => ApiTestCase::withoutTags($this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('yours.toSign'));

        $first = [$this->named($this->placeAgreement, 1), $this->named($this->pledge, 1)];
        $this->assertSame('Quartz bench pledge', $first[1]['title']);
        $this->assertSame($first, $yours(), 'The event names the agreement and the course\'s agreement, each by its title.');

        $made = $this->app->make(DocumentBook::class)->publish($this->pledge, new DocumentWriting('Quartz bench pledge, second text', "Wipe the quartz bench after use.\n"), ActedBy::system(), null, null);
        $this->assertInstanceOf(DocumentVersion::class, $made);
        $second = [$this->named($this->placeAgreement, 1), ['documentId' => $this->pledge->public_id, 'versionNumber' => 2, 'title' => 'Quartz bench pledge, second text']];
        $this->assertSame($second, $yours(), 'A new version is named by its own title.');
    }

    public function test_a_person_s_list_of_registrations_says_what_is_still_to_sign_for_each_coming_class_alone(): void
    {
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $coming = $this->classAsking(10);
        $comingPledge = $this->pledge;
        $soon = $this->classAsking(2);
        $canceled = $this->classAsking(12);
        $registration = $this->registered($coming, $person);
        $this->registered($soon, $person);
        $this->registrations->canceled($this->registered($canceled, $person), $person);
        $listed = fn (): array => $this->byEvent($this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as)->assertStatus(200));

        $this->assertSame([$this->named($this->placeAgreement, 1), $this->named($comingPledge, 1)], $listed()[$coming->public_id], 'A coming class with both unsigned.');
        $this->assertSame([], $listed()[$canceled->public_id], 'A canceled registration names nothing.');

        $this->signDocument($comingPledge, $person);
        $this->signAgreement($person);
        $this->assertSame([], $listed()[$coming->public_id], 'Once both are signed.');

        $this->travelTo(CarbonImmutable::instance($this->meetings($soon)[0]->ends_at)->addMinute());
        $this->assertSame([], $listed()[$soon->public_id], 'A class that has ended names nothing.');

        $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200);
        $this->assertArrayHasKey('toSign', (array) $read->json());
        $read->assertJsonPath('toSign', null);
    }

    public function test_a_guardian_reads_what_a_child_still_signs_and_a_reader_who_may_not_see_the_child_reads_none_of_it(): void
    {
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $event = $this->classAsking(10);
        $this->registrations->registered($event, $child, [], $guardian);
        $asGuardian = $this->signedIn(person: $guardian)[1];
        $path = '/api/v1/people/'.$child->public_id.'/eventRegistrations';
        $listed = fn (): array => $this->byEvent($this->callOperation('GET', $path, headers: $asGuardian)->assertStatus(200))[$event->public_id];

        $both = [$this->named($this->placeAgreement, 1), $this->named($this->pledge, 1)];
        $this->assertSame($both, $listed(), 'Before either part.');
        $this->signDocument($this->pledge, $child);
        $this->signAgreement($child, $guardian);
        $this->assertSame($both, $listed(), 'The child\'s own part of the agreement alone, and the guardian\'s part of the agreement alone, leave each named.');
        $this->signDocument($this->pledge, $child, $guardian);
        $this->assertSame([$this->named($this->placeAgreement, 1)], $listed(), 'Both parts of the agreement; the guardian\'s part of the agreement alone leaves the child\'s own.');
        $this->signAgreement($child);
        $this->assertSame([], $listed(), 'Both parts of both.');

        $this->callOperation('GET', $path, headers: $this->signedIn(person: $this->people->withSignIn())[1])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonMissingPath('items');
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationView]));
        $this->callOperation('GET', $path, headers: $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonMissingPath('items');
    }

    public function test_what_is_still_to_sign_is_told_only_to_a_caller_who_may_read_the_person_s_agreements(): void
    {
        $payer = $this->people->withSignIn();
        $adult = $this->people->withSignIn();
        $households = $this->app->make(Households::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->add($household, $adult));
        $event = $this->classAsking(10);
        $this->registered($event, $payer);
        $this->registered($event, $adult);
        $both = [$this->named($this->placeAgreement, 1), $this->named($this->pledge, 1)];
        $toSign = function (Person $of, array $as) use ($event): mixed {
            $items = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/people/'.$of->public_id.'/eventRegistrations', headers: $as)->assertStatus(200)->json('items'), static fn (mixed $item): bool => is_array($item) && $item['event']['id'] === $event->public_id));
            $this->assertCount(1, $items, 'The registration is listed to the caller.');
            $this->assertArrayHasKey('toSign', $items[0]);

            return ApiTestCase::withoutTags($items[0]['toSign']);
        };

        $this->assertSame($both, $toSign($adult, $this->signedIn(person: $adult)[1]), 'The person themself.');
        $this->assertNull($toSign($adult, $this->signedIn(person: $payer)[1]), 'The payer of the household, who is not the guardian.');
        $this->assertNull($toSign($payer, $this->signedIn(person: $adult)[1]), 'Another adult of the household.');
        // A role and a key are each given the permissions named,
        // and are given what those permissions give.
        $registrations = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));
        $this->assertNull($toSign($adult, $registrations), 'A key that views registrations and not agreements.');
        $agreements = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersAgreementSignatureView]));
        $this->assertSame($both, $toSign($adult, $agreements), 'A key that views both.');
        [, $role] = $this->signedIn([Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersAgreementSignatureView]);
        $this->assertSame($both, $toSign($adult, $role), 'A role that views both.');
    }

    public function test_an_event_says_whether_its_first_meeting_has_started_and_leaves_it_out_of_the_short_answer(): void
    {
        $event = $this->classAsking(3);
        $forMembers = $this->aClass(4);
        $as = $this->signedIn(person: $this->people->withSignIn())[1];
        $started = fn (): mixed => $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->json('started');

        $this->assertFalse($started(), 'Before its first meeting.');
        $this->travelTo(CarbonImmutable::instance($this->meetings($event)[0]->starts_at)->subSecond());
        $this->assertFalse($started(), 'A second before.');
        $this->travelTo($this->meetings($event)[0]->starts_at);
        $this->assertTrue($started(), 'From its start.');

        $short = $this->callOperation('GET', '/api/v1/events/'.$forMembers->public_id, headers: $as)->assertStatus(200)->assertJsonPath('whole', false);
        $this->assertArrayNotHasKey('started', (array) $short->json());
    }

    public function test_may_message_follows_the_send_s_own_permission_for_the_class(): void
    {
        $event = $this->classAsking(3);
        $other = $this->classAsking(5);
        $teacher = $this->member(null);
        $this->teach($event, [$teacher]);
        $this->registered($event);
        $mayMessage = fn (Event $class, array $as): mixed => $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $as)->assertStatus(200)->json('yours.mayMessage');

        $this->assertTrue($mayMessage($event, $this->live($teacher)), 'An instructor of the class.');
        $this->assertFalse($mayMessage($other, $this->live($teacher)), 'Not of another class.');
        [$adminPerson] = $this->signedIn([Permission::EventsEventMessage]);
        $admin = fn (): array => $this->live($adminPerson);
        $this->assertTrue($mayMessage($event, $admin()), 'An admin who messages every event\'s people.');
        $this->assertFalse($mayMessage($event, $this->signedIn(person: $this->people->withSignIn())[1]), 'Another member.');
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsEventView, Permission::EventsEventPublisherView]));
        $this->assertArrayNotHasKey('yours', (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $key)->assertStatus(200)->json(), 'A key is told nothing of its own.');

        $meetings = $this->meetings($event);
        $this->travelTo($this->app->make(EventInstructors::class)->reachEndsAt($meetings[count($meetings) - 1]->ends_at));
        $this->assertFalse($mayMessage($event, $this->live($teacher)), 'An instructor whose reach over the class has ended.');
        $this->assertTrue($mayMessage($event, $admin()));

        $this->travelBack();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventBook::class)->cancel($event, 'The kiln room is closed.'));
        $this->assertFalse($mayMessage($event, $this->live($teacher)), 'A canceled class.');
        $this->assertFalse($mayMessage($event, $admin()));
    }

    #[Group('slow')]
    public function test_what_is_still_to_sign_costs_a_person_s_list_of_registrations_the_same_for_three_as_for_thirty(): void
    {
        $person = $this->people->withSignIn();
        $as = $this->signedIn(person: $person)[1];
        $caller = $this->callers->caller($person);
        $days = 3;
        $add = function (int $count) use ($person, &$days): void {
            for ($made = 0; $made < $count; $made++) {
                $this->registered($this->classAsking($days++), $person);
            }
        };
        // A person's registrations cost what they cost already; what presenting what is still to sign, with the
        // documents, adds is the same however many.
        $presented = function (bool $presenting) use ($person, $caller): \Closure {
            return function () use ($person, $caller, $presenting): void {
                $page = $this->app->make(RegistrationReader::class)->page(new RegistrationFilter(personKey: $person->id), new PageRequest(null, 50));
                $this->assertInstanceOf(Page::class, $page);
                $this->app->make(RegistrationAnswers::class)->registrations($page->items, presentedTo: $presenting ? $caller : null);
            };
        };
        $add(3);
        $few = $this->statementsOf($presented(true)) - $this->statementsOf($presented(false));
        $add(27);
        $many = $this->statementsOf($presented(true)) - $this->statementsOf($presented(false));

        $this->assertSame($few, $many);
        $listed = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations?limit=50', headers: $as)->assertStatus(200);
        $this->assertCount(30, (array) $listed->json('items'));
        $this->assertCount(30, array_filter((array) $listed->json('items'), static fn (mixed $item): bool => is_array($item) && count((array) $item['toSign']) === 2), 'Each names the agreement and its course\'s agreement.');
    }

    /**
     * A class of a course for everyone, free, some days from now, that asks the agreement and carries one new agreement
     * nobody has signed, made here as {@see pledge}.
     *
     * @param  int  $days  How many days from now it starts.
     */
    private function classAsking(int $days): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $course, $this->at($days));
        $this->pledge = DB::transaction(function () use ($event): Document {
            $course = $this->courseOf($event);
            $course->forceFill(['agreements_asked' => true])->save();
            $made = $this->app->make(TestAgreements::class)->create('Quartz bench pledge', 'Wipe the quartz bench before use.', false, null);
            $this->assertNull($this->app->make(AttachedDocuments::class)->setOnCourse($course, [$made]));

            return $made;
        });

        return $event;
    }

    /**
     * What a document is named as still to sign: its id, the number of a version and that version's title.
     *
     * @param  Document  $document  The document.
     * @param  int  $versionNumber  The number of the version asked.
     * @return array{documentId: string, versionNumber: int, title: string}
     */
    private function named(Document $document, int $versionNumber): array
    {
        $version = $this->app->make(TestAgreements::class)->findVersion($document, $versionNumber);
        $this->assertInstanceOf(DocumentVersion::class, $version);

        return ['documentId' => $document->public_id, 'versionNumber' => $versionNumber, 'title' => $version->title];
    }

    /**
     * What each registration of a list says is still to sign, by its event's id.
     *
     * @param  TestResponse<Response>  $listed  The list.
     * @return array<string, mixed>
     */
    private function byEvent(TestResponse $listed): array
    {
        $toSign = [];
        foreach ((array) $listed->json('items') as $item) {
            if (is_array($item)) {
                $toSign[(string) $item['event']['id']] = ApiTestCase::withoutTags($item['toSign']);
            }
        }

        return $toSign;
    }

    /**
     * The headers of a person signed in with their second factor proven, whose powers as an instructor are live.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function live(Person $person): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * How many statements a read makes, after the same read once before.
     *
     * @param  \Closure(): mixed  $read  The read.
     */
    private function statementsOf(\Closure $read): int
    {
        $read();
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
