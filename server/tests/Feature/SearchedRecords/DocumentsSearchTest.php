<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentSearchSource;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Search\SearchDocument;
use Tests\ApiTestCase;

/**
 * Searching documents (docs/design.md ADM-13, ADM-14, CNT-1, CNT-2), through the whole API layer and the
 * permission function: an admin who may see every document finds them all by title and by text, a retired one
 * past; anyone else signed in finds the documents for everyone and those of a set they are in, and nothing of
 * a document for a set they are outside or of a retired document, whatever the copy says of it; and a change
 * through the API, once the queue is drained, leaves the document a rebuild would.
 */
final class DocumentsSearchTest extends SearchedRecordsTestCase
{
    public function test_an_admin_who_may_see_every_document_finds_each_by_title_and_by_text_and_a_retired_one_is_past(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentView]);
        $word = $this->word('Kiln');
        $public = $this->document('Opening hours '.$word, 'We open at noon.');
        $forRole = $this->document('Shop keys', 'The '.$word.' room key is in the box.', new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        $retired = $this->document('Old rules '.$word, 'Gone.');
        $this->app->make(DocumentBook::class)->retire($retired, ActedBy::system(), null);
        $this->rebuilt(SearchGroup::Documents);

        $lines = $this->linesOf(SearchGroup::Documents, $word, $admin);

        $this->assertEqualsCanonicalizing([$public->public_id, $forRole->public_id, $retired->public_id], array_column($lines, 'id'));
        $byId = array_column($lines, null, 'id');
        $this->assertSame([false, false, true], [$byId[$public->public_id]['past'], $byId[$forRole->public_id]['past'], $byId[$retired->public_id]['past']]);
        $this->assertSame(['text' => 'Shop keys', 'marks' => []], ApiTestCase::withoutTags($byId[$forRole->public_id]['title']), 'Found by its text, its title shown.');
        $this->assertSame(['text' => 'Opening hours '.$word, 'marks' => [['start' => 14, 'length' => strlen($word)]]], ApiTestCase::withoutTags($byId[$public->public_id]['title']));
    }

    public function test_anyone_else_signed_in_finds_the_documents_for_everyone_and_for_a_set_they_are_in_and_nothing_else_whatever_the_copy_says(): void
    {
        $role = $this->role();
        [$holder, $holderHeaders] = $this->signedIn();
        $this->hold($holder, $role);
        [, $outsider] = $this->signedIn();
        $word = $this->word('Bramble');
        $public = $this->document('Visiting '.$word, 'Anyone may come.');
        $forRole = $this->document('Keyholders '.$word, 'Lock up at night.', new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $retired = $this->document('Retired '.$word, 'Gone.');
        $this->app->make(DocumentBook::class)->retire($retired, ActedBy::system(), null);
        $this->rebuilt(SearchGroup::Documents);
        $this->plant(SearchGroup::Documents, new SearchDocument($retired->public_id, ['title' => 'Retired '.$word, 'body' => 'Gone.', 'retired' => false, 'audience' => DocumentSearchSource::EVERYONE]));
        $this->plant(SearchGroup::Documents, new SearchDocument($forRole->public_id, ['title' => 'Keyholders '.$word, 'body' => 'Lock up at night.', 'retired' => false, 'audience' => DocumentSearchSource::EVERYONE]));

        $this->assertEqualsCanonicalizing([$public->public_id, $forRole->public_id], array_column($this->linesOf(SearchGroup::Documents, $word, $holderHeaders), 'id'), 'The holder finds the page for their set, and not the retired one.');
        $this->assertSame([$public->public_id], array_column($this->linesOf(SearchGroup::Documents, $word, $outsider), 'id'), 'One outside the set finds only the page for everyone.');
        $this->assertFindsNothing(SearchGroup::Documents, 'Keyholders '.$word, $outsider, 'A page for a set the caller is outside, though the copy says it is for everyone.');
        $this->assertFindsNothing(SearchGroup::Documents, 'Retired '.$word, $holderHeaders, 'A retired page, though the copy says it is shown.');
    }

    public function test_a_change_through_the_api_then_a_drained_queue_leaves_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $before = $this->word('Lintel');
        $document = $this->document('Sign up '.$before, 'How to join.');
        $this->rebuilt(SearchGroup::Documents);
        $after = $this->word('Gable');

        $this->callOperation('POST', '/api/v1/documents/'.$document->public_id.'/versions', ['title' => 'Sign up '.$after, 'body' => 'How to join.'], [...$this->withTagOf('/api/v1/documents/'.$document->public_id, $admin), 'Idempotency-Key' => 'version-'.$after])->assertStatus(201);

        $this->assertSame('Sign up '.$before, $this->held(SearchGroup::Documents, $document->public_id)?->fields['title'] ?? null, 'Nothing reaches the engine inside the change.');
        $this->drain();
        $this->assertHeldAsRebuilt(SearchGroup::Documents, $document->public_id);
        $this->assertSame('Sign up '.$after, $this->held(SearchGroup::Documents, $document->public_id)?->fields['title'] ?? null);
        $this->assertFindsNothing(SearchGroup::Documents, $before, $admin, 'The old title finds nothing.');
        $this->assertSame([$document->public_id], array_column($this->linesOf(SearchGroup::Documents, $after, $admin), 'id'));
    }

    public function test_an_audience_changed_through_the_api_moves_the_search_line_to_its_new_readers_once_the_queue_is_drained(): void
    {
        $before = $this->role();
        $role = $this->role();
        [$holder, $holderHeaders] = $this->signedIn();
        $this->hold($holder, $role);
        [$member, $memberHeaders] = $this->signedIn();
        $this->hold($member, $before);
        [, $admin] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $word = $this->word('Corbel');
        $document = $this->document('Stewards '.$word, 'For one role.', new PeopleSetChoice(PeopleSetKey::RoleHolders, $before->public_id));
        $this->rebuilt(SearchGroup::Documents);
        $this->assertSame([$document->public_id], array_column($this->linesOf(SearchGroup::Documents, $word, $memberHeaders), 'id'), 'Before, a holder of the first role finds it.');

        $this->callOperation('PATCH', '/api/v1/documents/'.$document->public_id, ['audience' => ['set' => 'roleHolders', 'recordId' => $role->public_id]], $this->withTagOf('/api/v1/documents/'.$document->public_id, $admin))->assertStatus(200);
        $this->drain();

        $this->assertHeldAsRebuilt(SearchGroup::Documents, $document->public_id);
        $this->assertSame(['roleHolders/'.$role->public_id], $this->held(SearchGroup::Documents, $document->public_id)?->fields['audience'] ?? null, 'The copy holds the document\'s new audience.');
        $this->assertFindsNothing(SearchGroup::Documents, $word, $memberHeaders, 'One outside the new role finds nothing of it now.');
        $this->assertSame([$document->public_id], array_column($this->linesOf(SearchGroup::Documents, $word, $holderHeaders), 'id'), 'The holder of the role finds it.');
    }

    /**
     * A document made through the documents part.
     *
     * @param  string  $title  Its title.
     * @param  string  $body  What it says.
     * @param  ?PeopleSetChoice  $audience  Whom it is shown to; null for everyone.
     */
    private function document(string $title, string $body, ?PeopleSetChoice $audience = null): Document
    {
        $document = $this->app->make(DocumentBook::class)->create(new DocumentWriting($title, $body), $audience, true, ActedBy::system());
        $this->assertInstanceOf(Document::class, $document);

        return $document;
    }

    /**
     * A role of this test's own that gives nothing.
     */
    private function role(): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Keyholders '.$this->ids->next()->value, new AreaLevels($levels), []));
    }

    /**
     * Give a person a role.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     */
    private function hold(Person $person, Role $role): void
    {
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
    }
}
