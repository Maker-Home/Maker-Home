<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Services\People\PersonListVisibility;
use App\Services\Search\SearchCopy;
use App\Services\Search\SearchResources;
use App\Support\PublicId;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchQuery;
use Tests\ApiTestCase;
use Tests\Support\Search\ContactDetailsHidden;
use Tests\Support\Search\PeopleTestSource;

/**
 * Searching every group at once: the groups that have lines in the fixed order, each with its first page, a cursor only
 * where a further line passed the final check, and a search refused as unavailable where search is not set up or the
 * engine is down (ADM-13).
 */
final class SearchGroupsTest extends SearchTestCase
{
    public function test_the_groups_with_lines_come_in_the_fixed_order_each_with_its_first_page_marked_where_the_engine_says_it_matched(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView]);
        $person = $this->people->person(name: 'Ada Quillfeather');
        $this->peopleSource->offer($person);
        $this->sessionsSource->write('evtQuill1', 'Quill pens for beginners');
        $this->rebuilt();

        $found = $this->search('quill', $admin)->assertStatus(200);

        $this->assertRespondsAsDeclared($found);
        $found->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['people', 'sessions'], array_column((array) $found->json('items'), 'group'), 'People come before events.');
        $this->assertSame([
            'id' => $person->public_id,
            'title' => ['text' => 'Ada Quillfeather', 'marks' => [['start' => 4, 'length' => 12]]],
            'detail' => null,
            'past' => false,
        ], ApiTestCase::withoutTags($found->json('items.0.results.items.0')));
        $this->assertNull($found->json('items.0.results.nextCursor'));
        $this->assertSame(['sessions'], array_column((array) $this->search('quill', $admin, ['groups' => 'sessions'])->assertStatus(200)->json('items'), 'group'), 'Only the groups asked for.');
    }

    public function test_a_personal_token_its_person_narrowed_is_asked_only_the_groups_of_its_areas_and_one_of_everything_finds_what_its_person_does(): void
    {
        [$admin, $browser] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView]);
        $person = $this->people->person(name: 'Ada Quillfeather');
        $this->peopleSource->offer($person);
        $this->sessionsSource->write('evtQuill2', 'Quill pens for beginners');
        $this->rebuilt();
        $sessions = $this->callers->withPersonalToken($admin, [TokenScope::SystemRead, TokenScope::EventsRead, TokenScope::RolePowers])['headers'];
        $system = $this->callers->withPersonalToken($admin, [TokenScope::SystemRead, TokenScope::RolePowers])['headers'];
        $whole = $this->callers->withPersonalToken($admin)['headers'];

        $this->assertSame(['sessions'], array_column((array) $this->search('quill', $sessions)->assertStatus(200)->json('items'), 'group'));
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('quill', $system)->assertStatus(200)->json()), 'Search itself gives no area.');
        $this->assertSame([], $this->lines(SearchGroup::People, 'quill', $sessions)->assertStatus(200)->json('items'));
        $this->assertSame($this->search('quill', $browser)->assertStatus(200)->json(), $this->search('quill', $whole)->assertStatus(200)->json(), 'A token of everything finds every group as its person does.');
        $this->assertSame(['people', 'sessions'], array_column((array) $this->search('quill', $whole)->json('items'), 'group'));
    }

    public function test_words_matching_nothing_and_a_caller_who_may_search_no_group_get_the_same_answer(): void
    {
        [, $member] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $this->sessionsSource->write('evtLathe1', 'Lathe basics');
        $this->rebuilt();

        $nothing = $this->search('nowhere', $admin)->assertStatus(200);

        $this->assertRespondsAsDeclared($nothing);
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($nothing->json()));
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('lathe', $admin, ['groups' => 'people'])->assertStatus(200)->json()));
        $this->assertSame(['sessions'], array_column((array) $this->search('lathe', $member)->assertStatus(200)->json('items'), 'group'), 'A member searches events.');
    }

    public function test_a_member_finds_no_person_neither_one_under_18_nor_one_not_listed_nor_one_suspended(): void
    {
        [, $member] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $people = [$this->people->person(15, 'Wren Underage'), $this->people->person(40, 'Wren Unlisted'), $this->people->suspended()];
        foreach ($people as $person) {
            $this->peopleSource->offer($person);
        }
        $this->rebuilt();

        foreach ($people as $person) {
            $words = (string) $person->display_name;
            $this->assertSame([$person->public_id], array_column((array) $this->search($words, $admin)->json('items.0.results.items'), 'id'), 'The copy holds the very words.');
            $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search($words, $member)->assertStatus(200)->json()), "A member finds nobody by {$words}.");
            $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->lines(SearchGroup::People, $words, $member)->assertStatus(200)->json()));
        }
    }

    public function test_an_admin_finds_a_suspended_person_with_the_mark_and_finds_by_email_only_when_seeing_everyone_s(): void
    {
        [$namesPerson, $names] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $contacts] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $namesId = PublicId::fromText($namesPerson->public_id);
        $this->assertInstanceOf(PublicId::class, $namesId);
        $sight = $this->app->make(PersonListVisibility::class, ['permissions' => new ContactDetailsHidden($this->app->make(Authorizer::class), $namesId)]);
        $this->useSources($this->app->make(PeopleTestSource::class, ['visibility' => $sight]));
        $suspended = $this->people->suspended();
        $this->peopleSource->offer($suspended);
        $this->rebuilt();
        $email = $this->peopleSource->getDocuments([$suspended->public_id])[0]->fields['email'] ?? null;
        $this->assertIsString($email);
        $this->assertStringEndsWith('@example.org', $email);

        $byName = $this->search((string) $suspended->display_name, $names)->assertStatus(200);

        $this->assertSame('Suspended', $byName->json('items.0.results.items.0.detail.text'));
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search($email, $names)->assertStatus(200)->json()), 'No email address is searched for an admin who does not see everyone\'s.');
        $this->assertSame($suspended->public_id, $this->search($email, $contacts)->assertStatus(200)->json('items.0.results.items.0.id'));
    }

    public function test_a_merged_person_gives_no_line_whatever_the_engine_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $kept = $this->people->person(name: 'Juniper Kept');
        $merged = $this->people->person(name: 'Juniper Merged');
        $this->peopleSource->offer($kept);
        $this->peopleSource->offer($merged);
        $this->rebuilt();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));
        $this->engine->plant('testPeople', new SearchDocument($merged->public_id, ['name' => 'Juniper Merged']));

        $found = $this->search('juniper merged', $admin)->assertStatus(200);

        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($found->json()));
    }

    public function test_a_draft_and_a_private_event_planted_as_published_give_no_line_but_to_an_admin_who_sees_every_event(): void
    {
        [$memberPerson, $member] = $this->signedIn();
        [, $other] = $this->signedIn();
        [, $narrowAdmin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $sessionsAdmin] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $this->sessionsSource->write('evtDraft1', 'Tinkering draft night', published: false);
        $this->sessionsSource->write('evtPrivate1', 'Tinkering private night', private: true);
        $this->sessionsSource->write('evtMembers1', 'Tinkering for one', audience: [$memberPerson->public_id]);
        $this->sessionsSource->write('evtOver1', 'Tinkering long ago', endsAt: now()->getTimestamp() - 60);
        $this->rebuilt();
        foreach (['evtDraft1' => 'Tinkering draft night', 'evtPrivate1' => 'Tinkering private night'] as $id => $title) {
            $this->engine->plant('testSessions', new SearchDocument($id, ['title' => $title, 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => ['everyone']]));
        }

        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('tinkering draft', $member)->assertStatus(200)->json()));
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('tinkering private', $member)->assertStatus(200)->json()));
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('tinkering', $narrowAdmin)->assertStatus(200)->json()), 'An admin who may not see every event finds only what a member would.');
        $this->assertSame(['evtMembers1'], array_column((array) $this->search('tinkering', $member)->json('items.0.results.items'), 'id'), 'Only the event of the member\'s audience, and not the one over.');
        $this->assertSame(['items' => [], 'nextCursor' => null, 'previousCursor' => null], ApiTestCase::withoutTags($this->search('tinkering', $other)->assertStatus(200)->json()), 'Nothing outside its audience.');
        $all = $this->search('tinkering', $sessionsAdmin)->assertStatus(200);
        $this->assertCount(4, (array) $all->json('items.0.results.items'));
        $this->assertSame([true], array_values(array_unique(array_column(array_filter((array) $all->json('items.0.results.items'), static fn (array $line): bool => $line['id'] === 'evtOver1'), 'past'))), 'One that is over is past.');
    }

    public function test_a_cursor_is_given_only_where_a_further_line_passed_the_final_check_and_goes_on_or_back_in_the_group_s_list_alone(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, 3) as $n) {
            $this->sessionsSource->write("evtSaw{$n}", "Saw night {$n}");
        }
        $this->sessionsSource->write('evtSaw4', 'Saw night draft', published: false);
        $this->rebuilt();
        $this->engine->plant('testSessions', new SearchDocument('evtSaw4', ['title' => 'Saw night draft', 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => ['everyone']]));

        $three = $this->search('saw', $member, ['resultLimit' => 3])->assertStatus(200);
        $two = $this->search('saw', $member, ['resultLimit' => 2])->assertStatus(200);

        $this->assertNull($three->json('items.0.results.nextCursor'), 'The fourth document is a draft, so no further line exists.');
        $cursor = $two->json('items.0.results.nextCursor');
        $this->assertIsString($cursor);
        $rest = $this->lines(SearchGroup::Sessions, 'saw', $member, ['cursor' => $cursor])->assertStatus(200);
        $this->assertRespondsAsDeclared($rest);
        $rest->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['evtSaw3'], array_column((array) $rest->json('items'), 'id'));
        $this->assertNull($rest->json('nextCursor'));
        $this->lines(SearchGroup::Sessions, 'other words', $member, ['cursor' => $cursor])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->lines(SearchGroup::People, 'saw', $member, ['cursor' => $cursor])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $back = $rest->json('previousCursor');
        $this->assertIsString($back);
        $first = $this->lines(SearchGroup::Sessions, 'saw', $member, ['cursor' => $back])->assertStatus(200);
        $this->assertSame([3, null], [count((array) $first->json('items')), $first->json('previousCursor')], 'Fewer lines are before it than a page holds, so the first page is answered whole.');
        $this->lines(SearchGroup::Sessions, 'other words', $member, ['cursor' => $back])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->lines(SearchGroup::People, 'saw', $member, ['cursor' => $back])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_page_the_check_has_emptied_reads_on_before_it_answers_that_there_is_no_more(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, 10) as $n) {
            $this->sessionsSource->write(sprintf('evtAaa%02d', $n), 'Lathe night', published: false);
        }
        $this->sessionsSource->write('evtZed1', 'Lathe night');
        $this->sessionsSource->write('evtZed2', 'Lathe night');
        $this->rebuilt();
        foreach (range(1, 10) as $n) {
            $this->engine->plant('testSessions', new SearchDocument(sprintf('evtAaa%02d', $n), ['title' => 'Lathe night', 'published' => true, 'private' => false, 'endsAt' => now()->getTimestamp() + 3600, 'audience' => ['everyone']]));
        }

        $first = $this->search('lathe', $member, ['groups' => 'sessions', 'resultLimit' => 1])->assertStatus(200);
        $one = $this->lines(SearchGroup::Sessions, 'lathe', $member, ['limit' => 1])->assertStatus(200);

        $this->assertSame(['evtZed1'], array_column((array) $first->json('items.0.results.items'), 'id'), 'Ten drafts the engine ranks first hide no line behind them.');
        $this->assertIsString($first->json('items.0.results.nextCursor'), 'A further line passed the check, so there is a cursor.');
        $this->assertSame(['evtZed1'], array_column((array) $one->json('items'), 'id'));
        $cursor = $one->json('nextCursor');
        $this->assertIsString($cursor);
        $rest = $this->lines(SearchGroup::Sessions, 'lathe', $member, ['limit' => 1, 'cursor' => $cursor])->assertStatus(200);
        $this->assertSame(['evtZed2'], array_column((array) $rest->json('items'), 'id'));
        $this->assertNull($rest->json('nextCursor'));
    }

    public function test_one_group_s_lines_reach_the_best_250_and_no_further(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, 260) as $n) {
            $this->sessionsSource->write(sprintf('evtDrill%03d', $n), "Drill press {$n}");
        }
        $this->rebuilt();

        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->lines(SearchGroup::Sessions, 'drill', $member, $cursor === null ? [] : ['cursor' => $cursor])->assertStatus(200);
            $seen = [...$seen, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
            $pages++;
        } while (is_string($cursor) && $pages < 10);

        $this->assertSame(5, $pages);
        $this->assertCount(SearchResources::DEEPEST, array_unique($seen));
    }

    public function test_a_limit_over_fifty_lines_answers_a_full_page_of_fifty_and_a_limit_under_one_is_refused(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, 60) as $n) {
            $this->sessionsSource->write(sprintf('evtBand%03d', $n), "Band saw {$n}");
        }
        $this->rebuilt();

        $page = $this->lines(SearchGroup::Sessions, 'band', $member, ['limit' => 51])->assertStatus(200);

        $this->assertCount(50, (array) $page->json('items'), 'A limit over the largest answers a full page of the largest.');
        $this->assertIsString($page->json('nextCursor'));
        $this->lines(SearchGroup::Sessions, 'band', $member, ['limit' => 0])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_group_whose_second_ask_fails_is_refused_as_unavailable_and_gives_no_part_of_its_lines(): void
    {
        [, $member] = $this->signedIn();
        foreach (range(1, SearchQuery::MOST_LIMIT + 10) as $n) {
            $this->sessionsSource->write(sprintf('evtPlane%03d', $n), "Plane night {$n}");
        }
        $this->rebuilt();
        $this->engine->failAsksOf($this->sessionsSource->collection()->name, SearchQuery::MOST_LIMIT);

        $refused = $this->lines(SearchGroup::Sessions, 'plane', $member)->assertStatus(503);

        $this->assertSame(['unavailable', SearchResources::NOT_WORKING], [$refused->json('error.code'), $refused->json('error.message')]);
    }

    public function test_with_the_engine_down_or_search_not_set_up_both_refuse_as_unavailable_in_a_plain_sentence(): void
    {
        [, $member] = $this->signedIn();
        $this->engine->breakDown();

        $down = $this->search('lathe', $member)->assertStatus(503);

        $this->assertRespondsAsDeclared($down);
        $this->assertSame(['unavailable', SearchResources::NOT_WORKING], [$down->json('error.code'), $down->json('error.message')]);
        $this->lines(SearchGroup::Sessions, 'lathe', $member)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->engine->mend();
        $calls = $this->engine->calls;
        $this->bindNoEngine();
        $notSetUp = $this->search('lathe', $member)->assertStatus(503);
        $this->assertRespondsAsDeclared($notSetUp);
        $this->assertSame(['unavailable', 'Search is not set up yet.'], [$notSetUp->json('error.code'), $notSetUp->json('error.message')]);
        $this->lines(SearchGroup::Sessions, 'lathe', $member)->assertStatus(503)->assertJsonPath('error.message', 'Search is not set up yet.');
        $this->assertSame($calls, $this->engine->calls, 'Where search is not set up, no engine is asked.');
    }

    public function test_the_input_is_held_to_its_declaration(): void
    {
        [, $member] = $this->signedIn();

        $this->search('a', $member)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->search('one two three four five six seven eight nine', $member)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['search']]]);
        $this->search('lathe', $member, ['groups' => 'people,nothing'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->search('lathe', $member, ['resultLimit' => 11])->assertStatus(400);
        $this->assertLessThanOrEqual(count(SearchGroup::cases()), count((array) $this->search('lathe', $member, ['limit' => count(SearchGroup::cases()) + 1])->assertStatus(200)->json('items')), 'A limit over the groups is brought down to them.');
        $this->search('lathe', $member, ['cursor' => 'notACursor'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->lines(SearchGroup::Sessions, 'lathe', $member, ['resultLimit' => 3])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/searchGroups/nothing/results?search=lathe', null, $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Write the copy from the sources, as a rebuild does.
     */
    private function rebuilt(): void
    {
        $outcomes = $this->app->make(SearchCopy::class)->rebuild();
        $this->assertIsArray($outcomes);
    }
}
