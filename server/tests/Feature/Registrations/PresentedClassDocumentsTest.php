<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentBook;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Registrations\RegistrationFilter;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a class presents of its course's documents (docs/design.md CNT-7, EVT-1): a class's page answers the
 * documents its course carries that the caller may read, beside its course's picture, and a person's registration
 * for it, as the portal lists them, answers the same with the course it teaches by its id and name; a general event answers none, nor does the short answer of
 * a class for members to a caller outside it, and every other answer of a registration answers null, its course as its documents. A list costs the same statements however many classes and documents it holds.
 *
 * Its test of the statements takes seconds, so it is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class PresentedClassDocumentsTest extends AttendanceTestCase
{
    public function test_a_class_and_a_registration_for_it_present_the_course_s_documents_the_caller_may_read_and_the_registration_names_its_course(): void
    {
        $class = $this->aClass(5);
        [$forEveryone, $forMembers, $forRole] = [$this->handout(null), $this->handout(new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->handout(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->roleId()))];
        $this->carried($class, [$forRole, $forMembers, $forEveryone]);
        $person = $this->member(null);
        $registration = $this->registered($class, $person);
        $asMember = $this->callers->signedIn($person)['headers'];
        $general = $this->events->event('Open night', [$this->category], EventFixture::area($this->ground->area()), $this->at(6), ['registration' => EventRegistration::None]);

        $this->assertSame([$forMembers->public_id, $forEveryone->public_id], $this->ids((array) $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $asMember)->assertStatus(200)->json('documents')), 'The class, to a member.');
        // A class for members is answered short to nobody signed in, and its short answer presents nothing.
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->assertJsonMissingPath('documents');
        $listed = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $asMember)->assertStatus(200);
        $this->assertSame([$forMembers->public_id, $forEveryone->public_id], $this->ids((array) $listed->json('items.0.documents')), 'The registration, as the portal lists it.');
        $this->assertSame('Handout', substr((string) $listed->json('items.0.documents.0.title'), 0, 7));
        $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $asMember)->assertStatus(200)->assertJsonMissingPath('documents');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $asMember)->assertStatus(200)->assertJsonPath('documents', null)->assertJsonPath('course', null);

        // The row names the class's course beside its documents, and a general event's names none.
        $course = $this->courseOf($class);
        $freeEvening = $this->eventWithAgeLines([], $this->at(7));
        $this->registered($freeEvening, $person);
        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $asMember)->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $this->assertArrayHasKey('course', $item);
            $rows[(string) $item['eventId']] = $item;
        }
        $this->assertSame(['id' => $course->public_id, 'name' => $course->name], self::withoutTags($rows[$class->public_id]['course']));
        $this->assertNull($rows[$freeEvening->public_id]['course'], 'A general event teaches no course.');
        $this->assertNull($rows[$freeEvening->public_id]['documents']);
    }

    #[Group('slow')]
    public function test_the_lists_of_classes_and_of_a_person_s_registrations_cost_the_same_for_three_as_for_thirty(): void
    {
        $person = $this->member(null);
        $asMember = $this->callers->signedIn($person)['headers'];
        [, $admin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $days = 3;
        $make = function (int $count) use ($person, &$days): void {
            for ($made = 0; $made < $count; $made++) {
                $class = $this->aClass($days++);
                $this->carried($class, [$this->handout(null), $this->handout(new PeopleSetChoice(PeopleSetKey::GoodStanding))]);
                $this->registered($class, $person);
            }
        };
        $make(3);
        $caller = $this->callers->caller($person);
        // A person's registrations cost what they cost already; what presenting the documents adds is the same however many.
        $presented = function (bool $withDocuments) use ($person, $caller): \Closure {
            return function () use ($person, $caller, $withDocuments): void {
                $page = $this->app->make(RegistrationReader::class)->page(new RegistrationFilter(personKey: $person->id), new PageRequest(null, 50));
                $this->assertInstanceOf(Page::class, $page);
                $this->app->make(RegistrationAnswers::class)->registrations($page->items, presentedTo: $withDocuments ? $caller : null);
            };
        };
        // The classes have no instructor, so the calendar lists them to nobody: the admins' list of every event does.
        $classes = fn (): TestResponse => $this->callOperation('GET', '/api/v1/managedEvents?limit=50&categoryId='.$this->category->id, headers: $admin)->assertStatus(200);
        $classes();
        $few = [$this->statementsOf($presented(true)) - $this->statementsOf($presented(false)), $this->statementsOf($classes)];
        $make(27);
        $many = [$this->statementsOf($presented(true)) - $this->statementsOf($presented(false)), $this->statementsOf($classes)];

        $this->assertSame($few, $many);
        $listed = $classes();
        $this->assertCount(30, (array) $listed->json('items'));
        $this->assertCount(1, (array) $listed->json('items.0.event.documents'), 'An admin who is no member is presented the handout for everyone alone.');
        $this->assertCount(30, (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations?limit=50', headers: $asMember)->assertStatus(200)->json('items'));
    }

    /**
     * A handout, made by the system.
     *
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     */
    private function handout(?PeopleSetChoice $audience): Document
    {
        $made = $this->app->make(DocumentBook::class)->create(new DocumentWriting('Handout '.bin2hex(random_bytes(4)), "Bring closed shoes.\n"), $audience, false, ActedBy::system());
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * Set the documents of a class's course, past the operations.
     *
     * @param  Event  $class  The class.
     * @param  list<Document>  $documents  The documents, in order.
     */
    private function carried(Event $class, array $documents): void
    {
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnCourse($this->courseOf($class), $documents)));
    }

    /**
     * The id of a role made for the test, which nobody holds.
     */
    private function roleId(): string
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.bin2hex(random_bytes(4)), AreaLevels::everywhere(Level::None), []));

        return $role->public_id;
    }

    /**
     * The ids of the documents an answer presents, in order.
     *
     * @param  array<mixed>  $documents  The answer's `documents`, each a summary with its `id`.
     * @return list<string>
     */
    private function ids(array $documents): array
    {
        return array_values(array_map(static fn (mixed $document): string => is_array($document) ? (string) $document['id'] : '', $documents));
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
