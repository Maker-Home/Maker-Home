<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Documents\Document;
use App\Models\Sessions\Session;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RoleService;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RegistrationResources;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Registrations\RegistrationFilter;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a class presents of its program's documents (docs/design.md CNT-7, EVT-1): a session's page answers the
 * documents its program carries that the caller may read, beside its program's picture, and a person's registration
 * for it, as the portal lists them, answers the same with its program by its id and name, a session of an event as a class, whose program carries none here; a caller outside
 * the audience of a class for members is presented what they may read of it, and every other answer of a registration answers null, its program as its documents. The
 * registration, as the portal lists it, names the areas its session is held in, in the session's order (POR-15). A list costs the same statements however many classes and documents it holds.
 *
 * Its test of the statements takes seconds, so it is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class PresentedClassDocumentsTest extends AttendanceTestCase
{
    public function test_a_class_and_a_registration_for_it_present_the_program_s_documents_the_caller_may_read_and_the_registration_names_its_program(): void
    {
        $session = $this->aClass(5);
        [$forEveryone, $forMembers, $forRole] = [$this->handout(null), $this->handout(new PeopleSetChoice(PeopleSetKey::GoodStanding)), $this->handout(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->roleId()))];
        $this->carried($session, [$forRole, $forMembers, $forEveryone]);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $asMember = $this->callers->signedIn($person)['headers'];
        $general = $this->sessions->event('Open night', [$this->category], SessionFixture::area($this->ground->area()), $this->at(6), ['registration' => SessionRegistration::None]);

        $this->assertSame([$forMembers->public_id, $forEveryone->public_id], $this->ids((array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $asMember)->assertStatus(200)->json('documents')), 'The class, to a member.');
        $this->assertSame([$forEveryone->public_id], $this->ids((array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->json('documents')), 'The class for members, to a visitor: what anyone may read.');
        $listed = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $asMember)->assertStatus(200);
        $this->assertSame([$forMembers->public_id, $forEveryone->public_id], $this->ids((array) $listed->json('items.0.documents')), 'The registration, as the portal lists it.');
        $this->assertSame('Handout', substr((string) $listed->json('items.0.documents.0.title'), 0, 7));
        $this->callOperation('GET', '/api/v1/sessions/'.$general->public_id, headers: $asMember)->assertStatus(200)->assertJsonPath('documents', []);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $asMember)->assertStatus(200)->assertJsonPath('documents', null)->assertJsonPath('program', null);

        // The row names the session's program beside its documents, of a class or of an event alike.
        $program = $this->programOf($session);
        $freeEvening = $this->sessionWithAgeLines([], $this->at(7));
        $this->registered($freeEvening, $person);
        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $asMember)->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $this->assertArrayHasKey('program', $item);
            $rows[(string) $item['session']['id']] = $item;
        }
        $this->assertSame(['id' => $program->public_id, 'name' => $program->name], self::withoutTags($rows[$session->public_id]['program']));
        $this->assertSame(['id' => $this->programOf($freeEvening)->public_id, 'name' => $this->programOf($freeEvening)->name], self::withoutTags($rows[$freeEvening->public_id]['program']), 'A session of an event names its program too.');
        $this->assertSame([], $rows[$freeEvening->public_id]['documents'], 'Its program carries none.');
    }

    public function test_a_registration_as_the_portal_lists_it_names_the_areas_its_session_is_held_in_in_order(): void
    {
        [$shop, $classroom] = [$this->ground->area('Shop'), $this->ground->area('Classroom')];
        $inTwo = $this->sessions->withoutInstructors($this->sessions->event('Safety class two', [$this->category], SessionFixture::area($shop, $classroom), $this->at(5), ['programId' => $this->ground->membersProgram($this->money(0), 10)->id, 'audience' => ProgramAudience::Members]));
        $online = $this->sessions->onlineClass($this->category, $this->ground->membersProgram($this->money(0), 10), $this->at(6));
        $person = $this->member(null);
        $registration = $this->registered($inTwo, $person);
        $this->registered($online, $person);
        $asMember = $this->callers->signedIn($person)['headers'];

        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations', headers: $asMember)->assertStatus(200)->json('items') as $item) {
            $this->assertIsArray($item);
            $rows[(string) $item['session']['id']] = $item;
        }
        $this->assertSame([['id' => $shop->id, 'name' => $shop->name], ['id' => $classroom->id, 'name' => $classroom->name]], array_map(self::withoutTags(...), (array) $rows[$inTwo->public_id]['areas']));
        $this->assertSame([], $rows[$online->public_id]['areas'], 'A session held online is held at no area.');
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $asMember)->assertStatus(200)->assertJsonPath('areas', null);
    }

    #[Group('slow')]
    public function test_the_lists_of_classes_and_of_a_person_s_registrations_cost_the_same_for_three_as_for_thirty(): void
    {
        $person = $this->member(null);
        $asMember = $this->callers->signedIn($person)['headers'];
        [, $admin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $days = 3;
        $make = function (int $count) use ($person, &$days): void {
            for ($made = 0; $made < $count; $made++) {
                $session = $this->aClass($days++);
                $this->carried($session, [$this->handout(null), $this->handout(new PeopleSetChoice(PeopleSetKey::GoodStanding))]);
                $this->registered($session, $person);
            }
        };
        $make(3);
        $caller = $this->callers->caller($person);
        // A person's registrations cost what they cost already; what presenting the documents adds is the same however many.
        $presented = function (bool $withDocuments) use ($person, $caller): \Closure {
            return function () use ($person, $caller, $withDocuments): void {
                $page = $this->app->make(RegistrationReader::class)->page(new RegistrationFilter(personKey: $person->id), new PageRequest(null, 50));
                $this->assertInstanceOf(Page::class, $page);
                $this->app->make(RegistrationResources::class)->registrations($page->items, presentedTo: $withDocuments ? $caller : null);
            };
        };
        // The classes have no instructor, so the calendar lists them to nobody: the admins' list of every event does.
        $sessions = fn (): TestResponse => $this->callOperation('GET', '/api/v1/sessions?state=draft,published,private,canceled&limit=50&categoryId='.$this->category->id, headers: $admin)->assertStatus(200);
        $sessions();
        $few = [$this->statementsOf($presented(true)) - $this->statementsOf($presented(false)), $this->statementsOf($sessions)];
        $make(27);
        $many = [$this->statementsOf($presented(true)) - $this->statementsOf($presented(false)), $this->statementsOf($sessions)];

        $this->assertSame($few, $many);
        $listed = $sessions();
        $this->assertCount(30, (array) $listed->json('items'));
        $this->assertCount(1, (array) $listed->json('items.0.documents'), 'An admin who is no member is presented the handout for everyone alone.');
        $this->assertCount(30, (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/registrations?limit=50', headers: $asMember)->assertStatus(200)->json('items'));
    }

    /**
     * A handout, made by the system.
     *
     * @param  ?PeopleSetChoice  $audience  Who may read it; null for everyone.
     */
    private function handout(?PeopleSetChoice $audience): Document
    {
        $made = $this->app->make(DocumentRepository::class)->create(new DocumentWriting('Handout '.bin2hex(random_bytes(4)), "Bring closed shoes.\n"), $audience, false, ActedBy::system());
        $this->assertInstanceOf(Document::class, $made);

        return $made;
    }

    /**
     * Set the documents of a class's program, past the operations.
     *
     * @param  Session  $session  The class.
     * @param  list<Document>  $documents  The documents, in order.
     */
    private function carried(Session $session, array $documents): void
    {
        $this->assertNull(DB::transaction(fn (): mixed => $this->app->make(AttachedDocuments::class)->setOnProgram($this->programOf($session), $documents)));
    }

    /**
     * The id of a role made for the test, which nobody holds.
     */
    private function roleId(): string
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.bin2hex(random_bytes(4)), []));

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
