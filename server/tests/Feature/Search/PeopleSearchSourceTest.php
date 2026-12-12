<?php

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\People\Person;
use App\Services\People\PeopleSearchSource;
use App\Services\People\PersonListVisibility;
use App\Support\Notifications\PhoneNumbers;
use App\Support\Notifications\TextSettings;
use App\Support\People\UpdateDetailsRequest;
use App\Support\PublicId;
use Tests\ApiTestCase;
use Tests\Support\Search\ContactDetailsHidden;
use Tests\Support\StaticSettings;

/**
 * The people part's search source (docs/design.md ADM-13, D212), through the whole API layer and the real
 * records: who finds a person and by what, what a line says, and that the copy follows each change.
 */
final class PeopleSearchSourceTest extends RealSourcesTestCase
{
    public function test_a_member_finds_no_person_neither_one_under_18_nor_one_not_listed_nor_one_suspended(): void
    {
        [, $member] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $word = $this->word();
        $people = [$this->people->person(15, "Wren {$word} Young"), $this->people->person(40, "Wren {$word} Unlisted"), $this->people->suspended()];
        $people[2] = $this->renamed($people[2], "Wren {$word} Suspended");
        $this->drain();

        foreach ($people as $person) {
            $words = (string) $person->display_name;
            $this->assertSame([$person->public_id], $this->foundIn($words, $admin, SearchGroup::People), 'The copy holds the very words.');
            $this->assertSame(['items' => []], ApiTestCase::withoutTags($this->search($words, $member)->assertStatus(200)->json()), "A member finds nobody by {$words}.");
            $this->assertFindsNothing($words, $member, SearchGroup::People);
        }
    }

    public function test_an_admin_finds_a_suspended_person_with_the_mark_and_one_in_good_standing_with_the_plan(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView]);
        $word = $this->word();
        $suspended = $this->renamed($this->people->suspended(), "Hollis {$word}");
        $holder = $this->people->person(name: "Marlow {$word}");
        $this->fixture->inGoodStanding(null, $holder);
        $this->drain();

        $lines = (array) $this->search($word, $admin)->assertStatus(200)->json('items.0.results.items');

        $byId = array_column($lines, null, 'id');
        $this->assertSame('Suspended', $byId[$suspended->public_id]['detail']['text'] ?? null);
        $this->assertStringEndsWith(' · In good standing', (string) ($byId[$holder->public_id]['detail']['text'] ?? ''));
        $this->assertStringStartsWith('Sample Plan ', (string) ($byId[$holder->public_id]['detail']['text'] ?? ''));
        $this->assertSame(['text' => "Marlow {$word}", 'marks' => [['start' => 7, 'length' => mb_strlen($word)]]], ApiTestCase::withoutTags($byId[$holder->public_id]['title']));
    }

    public function test_an_admin_finds_a_person_by_either_name_and_the_line_gives_the_legal_name_in_brackets_where_it_differs(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $word = $this->word();
        $differs = $this->renamed($this->shown($this->people->person(), "Ash {$word}"), "Ashley {$word}legal");
        $same = $this->renamed($this->people->person(), "Birch {$word}");
        $this->drain();

        $this->assertSame([$differs->public_id], $this->foundIn("{$word}legal", $admin, SearchGroup::People), 'The legal name is searched.');
        $lines = array_column((array) $this->search($word, $admin)->assertStatus(200)->json('items.0.results.items'), 'title', 'id');
        $this->assertSame("Ash {$word} (Ashley {$word}legal)", $lines[$differs->public_id]['text'] ?? null);
        $this->assertSame("Birch {$word}", $lines[$same->public_id]['text'] ?? null, 'Where the two are the same, the line gives the name once.');
    }

    public function test_the_legal_name_is_searched_and_bracketed_only_for_an_admin_who_sees_everyone_s(): void
    {
        [$namesPerson, $names] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $profiles] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $namesId = PublicId::fromText($namesPerson->public_id);
        $this->assertInstanceOf(PublicId::class, $namesId);
        $sight = $this->app->make(PersonListVisibility::class, ['permissions' => new ContactDetailsHidden($this->app->make(Authorizer::class), $namesId)]);
        $this->useRealSources($this->app->make(PeopleSearchSource::class, ['visibility' => $sight]));
        $word = $this->word();
        $person = $this->renamed($this->shown($this->people->person(), "Rowan {$word}"), "Rowena {$word}legal");
        $this->drain();

        $this->assertFindsNothing("{$word}legal", $names, SearchGroup::People);
        $this->assertSame([$person->public_id], $this->foundIn("{$word}legal", $profiles, SearchGroup::People));
        $title = static fn (array $lines): mixed => array_column($lines, 'title', 'id')[$person->public_id]['text'] ?? null;
        $this->assertSame("Rowan {$word}", $title((array) $this->search($word, $names)->assertStatus(200)->json('items.0.results.items')), 'The line names no legal name to a caller who may not search it.');
        $this->assertSame("Rowan {$word} (Rowena {$word}legal)", $title((array) $this->search($word, $profiles)->assertStatus(200)->json('items.0.results.items')));
    }

    public function test_email_addresses_and_phone_numbers_are_searched_only_for_an_admin_who_sees_everyone_s(): void
    {
        [$namesPerson, $names] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [, $contacts] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $namesId = PublicId::fromText($namesPerson->public_id);
        $this->assertInstanceOf(PublicId::class, $namesId);
        $sight = $this->app->make(PersonListVisibility::class, ['permissions' => new ContactDetailsHidden($this->app->make(Authorizer::class), $namesId)]);
        $this->useRealSources($this->app->make(PeopleSearchSource::class, ['visibility' => $sight]));
        $person = $this->people->personWithEveryDetail();
        $this->drain();
        $held = $this->held(SearchGroup::People, $person->public_id);
        $this->assertNotNull($held);
        $email = $held->fields['email'] ?? null;
        $phone = $held->fields['phone'] ?? null;
        $this->assertIsString($email);
        $this->assertIsString($phone);

        $this->assertFindsNothing($email, $names, SearchGroup::People);
        $this->assertFindsNothing($phone, $names, SearchGroup::People);
        $this->assertSame([$person->public_id], $this->foundIn($email, $contacts, SearchGroup::People));
        $this->assertSame([$person->public_id], $this->foundIn($phone, $contacts, SearchGroup::People));
    }

    public function test_a_phone_number_is_found_typed_without_its_country_code_and_with_it_in_digits_alone(): void
    {
        [, $contacts] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $numbers = new PhoneNumbers(new StaticSettings([TextSettings::COUNTRY_CODE => '1']));
        $this->useRealSources($this->app->make(PeopleSearchSource::class, ['numbers' => $numbers]));
        $person = $this->people->personWithEveryDetail();
        $this->drain();
        $written = $this->held(SearchGroup::People, $person->public_id)?->fields['phone'] ?? null;
        $this->assertIsString($written);
        $digits = (string) preg_replace('/[^0-9]/', '', $written);
        $this->assertStringStartsWith('1', $digits, 'The fixture writes a number with its country code.');

        $this->assertSame([$person->public_id], $this->foundIn(substr($digits, 1), $contacts, SearchGroup::People), 'Without the country code.');
        $this->assertSame([$person->public_id], $this->foundIn($digits, $contacts, SearchGroup::People), 'With it, in digits alone.');
    }

    public function test_a_merged_person_has_no_document_once_the_job_queue_is_drained_and_gives_no_line_whatever_the_engine_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $word = $this->word();
        $kept = $this->people->person(name: "Juniper {$word} Kept");
        $merged = $this->people->person(name: "Juniper {$word} Merged");
        $this->drain();
        $this->assertNotNull($this->held(SearchGroup::People, $merged->public_id));

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));
        $this->drain();

        $this->assertNull($this->held(SearchGroup::People, $merged->public_id), 'The merge removed the document.');
        $this->assertSame([], $this->source(SearchGroup::People)->getDocuments([$merged->public_id]), 'A rebuild writes none.');
        $this->planted(SearchGroup::People, $merged->public_id, ['name' => "Juniper {$word} Merged"]);
        $this->assertSame([$kept->public_id], $this->foundIn("juniper {$word}", $admin, SearchGroup::People));
        $this->assertHeldAsRebuilt(SearchGroup::People, $kept->public_id);
    }

    public function test_a_phone_number_a_person_removes_is_no_longer_held_once_the_job_queue_is_drained(): void
    {
        [$person, $own] = $this->signedIn();
        $phone = '+1813555'.random_int(1000, 9999);
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => $phone], $this->withTagOf('/api/v1/people/'.$person->public_id, $own))->assertStatus(200);
        $this->drain();
        $this->assertSame($phone, $this->held(SearchGroup::People, $person->public_id)?->fields['phone'] ?? null, 'The number is held while the person has it.');

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $own))->assertStatus(200);
        $this->assertGreaterThan(0, $this->waiting(), 'Removing the number pushed the job, though the row that held it is gone.');
        $this->drain();

        $held = $this->held(SearchGroup::People, $person->public_id);
        $this->assertNotNull($held);
        $this->assertArrayNotHasKey('phone', $held->fields, 'The number removed is held no longer.');
        $this->assertHeldAsRebuilt(SearchGroup::People, $person->public_id);
    }

    public function test_a_change_through_the_api_leaves_the_document_a_rebuild_would(): void
    {
        [$person, $own] = $this->signedIn();
        $this->drain();
        $email = $this->word().'@example.org';

        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['email' => $email], $this->withTagOf('/api/v1/people/'.$person->public_id, $own))->assertStatus(200);
        $this->assertGreaterThan(0, $this->waiting(), 'The change pushed the job.');
        $this->drain();

        $this->assertSame($email, $this->held(SearchGroup::People, $person->public_id)?->fields['email'] ?? null);
        $this->assertHeldAsRebuilt(SearchGroup::People, $person->public_id);
    }

    public function test_a_page_of_lines_costs_the_same_statements_however_many_lines_it_holds(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView]);
        $few = $this->word();
        $many = $this->word();
        foreach (range(1, 2) as $n) {
            $this->fixture->inGoodStanding(null, $this->people->person(name: "Few {$few} {$n}"));
        }
        foreach (range(1, 6) as $n) {
            $this->fixture->inGoodStanding(null, $this->people->person(name: "Many {$many} {$n}"));
        }
        $this->drain();
        $this->search($few, $admin)->assertStatus(200);

        [$forFew, $fewLines] = $this->statements(fn (): array => (array) $this->search($few, $admin, ['resultLimit' => 10])->assertStatus(200)->json('items.0.results.items'));
        [$forMany, $manyLines] = $this->statements(fn (): array => (array) $this->search($many, $admin, ['resultLimit' => 10])->assertStatus(200)->json('items.0.results.items'));

        $this->assertCount(2, $fewLines);
        $this->assertCount(6, $manyLines);
        $this->assertSame($forFew, $forMany);
    }

    /**
     * Correct a person's name, as an admin would.
     *
     * @param  Person  $person  The person.
     * @param  string  $name  The name.
     */
    private function renamed(Person $person, string $name): Person
    {
        $renamed = $this->app->make(PersonRepository::class)->setLegalName($person, $name);
        $this->assertInstanceOf(Person::class, $renamed);

        return $renamed;
    }

    /**
     * A person given a display name of their own, through the one write path.
     *
     * @param  Person  $person  The person.
     * @param  string  $name  The display name.
     */
    private function shown(Person $person, string $name): Person
    {
        $shown = $this->app->make(PersonRepository::class)->updateDetails($person, new UpdateDetailsRequest(displayName: $name));
        $this->assertInstanceOf(Person::class, $shown);

        return $shown;
    }
}
