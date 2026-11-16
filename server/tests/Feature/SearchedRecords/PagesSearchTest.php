<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Contracts\Capabilities\SearchDocument;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Pages\Page;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Pages\PageBook;
use App\Services\Pages\PageSearchSource;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Pages\PageWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;

/**
 * Searching pages (docs/design.md ADM-13, ADM-14, CNT-1, CNT-2), through the whole API layer and the
 * permission function: an admin who may see every page finds them all by title and by text, a retired one
 * past; anyone else signed in finds the pages for everyone and those of a set they are in, and nothing of
 * a page for a set they are outside or of a retired page, whatever the copy says of it; and a change
 * through the API, once the queue is drained, leaves the document a rebuild would.
 */
final class PagesSearchTest extends SearchedRecordsTestCase
{
    public function test_an_admin_who_may_see_every_page_finds_each_by_title_and_by_text_and_a_retired_one_is_past(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesPageViewAll]);
        $word = $this->word('Kiln');
        $public = $this->page('Opening hours '.$word, 'We open at noon.');
        $forRole = $this->page('Shop keys', 'The '.$word.' room key is in the box.', new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        $retired = $this->page('Old rules '.$word, 'Gone.');
        $this->app->make(PageBook::class)->retire($retired, null);
        $this->rebuilt(SearchGroup::Pages);

        $lines = $this->linesOf(SearchGroup::Pages, $word, $admin);

        $this->assertEqualsCanonicalizing([$public->public_id, $forRole->public_id, $retired->public_id], array_column($lines, 'id'));
        $byId = array_column($lines, null, 'id');
        $this->assertSame([false, false, true], [$byId[$public->public_id]['past'], $byId[$forRole->public_id]['past'], $byId[$retired->public_id]['past']]);
        $this->assertSame(['text' => 'Shop keys', 'marks' => []], $byId[$forRole->public_id]['title'], 'Found by its text, its title shown.');
        $this->assertSame(['text' => 'Opening hours '.$word, 'marks' => [['start' => 14, 'length' => strlen($word)]]], $byId[$public->public_id]['title']);
    }

    public function test_anyone_else_signed_in_finds_the_pages_for_everyone_and_for_a_set_they_are_in_and_nothing_else_whatever_the_copy_says(): void
    {
        $role = $this->role();
        [$holder, $holderHeaders] = $this->signedIn();
        $this->hold($holder, $role);
        [, $outsider] = $this->signedIn();
        $word = $this->word('Bramble');
        $public = $this->page('Visiting '.$word, 'Anyone may come.');
        $forRole = $this->page('Keyholders '.$word, 'Lock up at night.', new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $retired = $this->page('Retired '.$word, 'Gone.');
        $this->app->make(PageBook::class)->retire($retired, null);
        $this->rebuilt(SearchGroup::Pages);
        $this->plant(SearchGroup::Pages, new SearchDocument($retired->public_id, ['title' => 'Retired '.$word, 'body' => 'Gone.', 'retired' => false, 'audience' => PageSearchSource::EVERYONE]));
        $this->plant(SearchGroup::Pages, new SearchDocument($forRole->public_id, ['title' => 'Keyholders '.$word, 'body' => 'Lock up at night.', 'retired' => false, 'audience' => PageSearchSource::EVERYONE]));

        $this->assertEqualsCanonicalizing([$public->public_id, $forRole->public_id], array_column($this->linesOf(SearchGroup::Pages, $word, $holderHeaders), 'id'), 'The holder finds the page for their set, and not the retired one.');
        $this->assertSame([$public->public_id], array_column($this->linesOf(SearchGroup::Pages, $word, $outsider), 'id'), 'One outside the set finds only the page for everyone.');
        $this->assertFindsNothing(SearchGroup::Pages, 'Keyholders '.$word, $outsider, 'A page for a set the caller is outside, though the copy says it is for everyone.');
        $this->assertFindsNothing(SearchGroup::Pages, 'Retired '.$word, $holderHeaders, 'A retired page, though the copy says it is shown.');
    }

    public function test_a_change_through_the_api_then_a_drained_queue_leaves_the_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesPageManage, Permission::MessagesPageViewAll]);
        $before = $this->word('Lintel');
        $page = $this->page('Sign up '.$before, 'How to join.');
        $this->rebuilt(SearchGroup::Pages);
        $after = $this->word('Gable');

        $this->callOperation('PATCH', '/api/v1/pages/'.$page->public_id, ['title' => 'Sign up '.$after], $admin)->assertStatus(200);

        $this->assertSame('Sign up '.$before, $this->held(SearchGroup::Pages, $page->public_id)?->fields['title'] ?? null, 'Nothing reaches the engine inside the change.');
        $this->drain();
        $this->assertHeldAsRebuilt(SearchGroup::Pages, $page->public_id);
        $this->assertSame('Sign up '.$after, $this->held(SearchGroup::Pages, $page->public_id)?->fields['title'] ?? null);
        $this->assertFindsNothing(SearchGroup::Pages, $before, $admin, 'The old title finds nothing.');
        $this->assertSame([$page->public_id], array_column($this->linesOf(SearchGroup::Pages, $after, $admin), 'id'));
    }

    /**
     * A page made through the pages part.
     *
     * @param  string  $title  Its title.
     * @param  string  $body  What it says.
     * @param  ?PeopleSetChoice  $audience  Whom it is shown to; null for everyone.
     */
    private function page(string $title, string $body, ?PeopleSetChoice $audience = null): Page
    {
        $page = $this->app->make(PageBook::class)->create(new PageWriting($title, $body, $audience), null);
        $this->assertInstanceOf(Page::class, $page);

        return $page;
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
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, null));
    }
}
