<?php

declare(strict_types=1);

namespace Tests\Feature\WebsiteDirectory;

use App\Contracts\People\PersonRecords;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\People\NewPerson;
use App\Support\People\ProfileFieldChange;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\People\PersonProfileTestCase;

/**
 * What a search of the website directory tells, and of whom (docs/design.md DIR-1 to DIR-4, SEC-10, API-5): the
 * walk reads listed people in name order and matches the words only against what the website directory shows of
 * each, so neither a page nor its cursor tells of a person who is not shown, or of a value that does
 * not show: a person under 18 or with no date of birth by their name alone, a lapsed or suspended
 * person nowhere, and a value whose field was taken out of the website directory, made admins' alone or
 * retired nowhere. A walk past its limit of people read gives a short page with a cursor and loses
 * nobody.
 */
final class WebsiteDirectorySearchTest extends PersonProfileTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
    }

    public function test_a_full_page_followed_by_a_person_whose_value_matches_and_does_not_show_gives_no_cursor(): void
    {
        [, $as] = $this->member();
        $word = 'Lathe'.bin2hex(random_bytes(4));
        $shown = $this->listed("{$word} Abel");
        $this->listed('Zed '.bin2hex(random_bytes(4)), age: 16, shownValue: "{$word} and robotics");

        $page = $this->search($word, 1, $as);

        $this->assertSame([$shown->public_id], array_column((array) $page->json('items'), 'personId'));
        $this->assertNull($page->json('nextCursor'), 'A person sorted after the page matches only by a value the website directory does not show of a person under 18, so no cursor tells of it.');
    }

    public function test_a_hidden_value_that_matches_after_a_shown_one_gives_no_cursor_with_a_limit_of_one(): void
    {
        [, $as] = $this->member();
        $word = 'Forge'.bin2hex(random_bytes(4));
        $skills = $this->field();
        $shown = $this->listed("{$word} Abel");
        $hidden = $this->listed('Zed '.bin2hex(random_bytes(4)), field: $skills, shownValue: "{$word} and casting");
        $this->assertSame([$hidden->public_id], array_column((array) $this->search("{$word} casting", 1, $as)->json('items'), 'personId'), 'The value shows while its field is offered in the website directory.');
        $this->changeField($skills, new ProfileFieldChange(null, null, false));

        $page = $this->search($word, 1, $as);

        $this->assertSame([$shown->public_id], array_column((array) $page->json('items'), 'personId'));
        $this->assertNull($page->json('nextCursor'), 'A value that no longer shows gives no cursor.');
    }

    public function test_a_word_found_only_in_a_value_not_shown_changes_neither_the_page_nor_the_cursor(): void
    {
        [, $as] = $this->member();
        $word = 'Solder'.bin2hex(random_bytes(4));
        $skills = $this->field();
        $shown = $this->listed("{$word}a {$word}b Abel");
        $this->listed('Zed '.bin2hex(random_bytes(4)), age: 16, field: $skills, shownValue: "{$word}a");
        $withdrawn = $this->field();
        $this->listed('Zoe '.bin2hex(random_bytes(4)), field: $withdrawn, shownValue: "{$word}a");
        $this->changeField($withdrawn, new ProfileFieldChange(null, null, false));

        $told = $this->search("{$word}a", 1, $as);
        $untold = $this->search("{$word}b", 1, $as);

        $this->assertSame([$shown->public_id], array_column((array) $told->json('items'), 'personId'));
        $this->assertSame([$untold->json('items'), $untold->json('nextCursor')], [$told->json('items'), $told->json('nextCursor')], 'A word in a hidden value is answered as a word found nowhere but the name.');
        $this->assertSame([], $this->search("{$word}a Zed", 25, $as)->json('items'));
    }

    public function test_a_value_stops_showing_once_its_field_leaves_the_directory_is_made_admins_alone_or_is_retired(): void
    {
        [, $as] = $this->member();
        $fields = ['taken out of the website directory' => $this->field(), 'made admins\' alone' => $this->field(), 'retired' => $this->field()];
        $person = $this->people->person();
        $this->fixture->inGoodStanding(holder: $person);
        $words = [];
        foreach ($fields as $how => $field) {
            $words[$how] = 'Value'.bin2hex(random_bytes(5));
            $this->setValue($person, $field, $words[$how]);
        }
        $this->choose($person, new ListingChoices(true, false, false, array_values(array_map(static fn (ProfileField $field): string => $field->key, $fields))));
        $entry = '/api/v1/websiteDirectoryListings/'.$person->public_id;
        $this->assertCount(3, (array) $this->callOperation('GET', $entry, headers: $as)->assertStatus(200)->json('fields'));

        $this->changeField($fields['taken out of the website directory'], new ProfileFieldChange(null, null, false));
        $this->changeField($fields['made admins\' alone'], new ProfileFieldChange(null, ProfileFieldVisibility::Admin, false));
        $this->fields->retire($fields['retired']);

        $this->callOperation('GET', $entry, headers: $as)->assertStatus(200)->assertJsonPath('fields', []);
        foreach ($words as $how => $word) {
            $this->assertSame([], $this->search($word, 25, $as)->json('items'), "A value of a field {$how} finds nobody.");
        }
    }

    public function test_a_suspended_and_a_lapsed_listed_person_are_found_nowhere(): void
    {
        [, $as] = $this->member();
        $suspended = $this->people->suspended();
        $this->fixture->inGoodStanding(holder: $suspended);
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->firstOrFail();

        foreach (['suspended' => $suspended, 'lapsed' => $lapsed] as $how => $person) {
            $this->choose($person, new ListingChoices(true, false, false, []));
            $this->assertSame([], $this->search($person->display_name, 25, $as)->json('items'), "A {$how} person is not found by name.");
            $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$person->public_id, headers: $as)->assertStatus(404);
        }
    }

    public function test_a_member_with_no_date_of_birth_is_not_in_the_directory_whatever_they_chose_and_is_told_why(): void
    {
        [, $as] = $this->member();
        $person = $this->app->make(PersonRecords::class)->create(new NewPerson('Undated '.bin2hex(random_bytes(4)), null, 'undated-'.bin2hex(random_bytes(4)).'@example.org'));
        $this->fixture->inGoodStanding(holder: $person);
        $skills = $this->field();
        $word = 'Undated'.bin2hex(random_bytes(4));
        $this->setValue($person, $skills, $word);
        $this->photo($person);
        $this->choose($person, new ListingChoices(true, true, true, [$skills->key]));
        [, $own] = $this->signedIn(person: $person);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$person->public_id, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$person->public_id.'/photo', headers: $as)->assertStatus(404);
        $this->assertSame([], $this->search($word, 25, $as)->json('items'));
        $this->assertSame([], $this->search($person->display_name, 25, $as)->json('items'), 'Not even the name is found.');
        $this->callOperation('GET', $this->personPath($person, 'websiteDirectoryListing'), headers: $own)->assertStatus(200)
            ->assertJsonPath('ageReason', 'noDateOfBirth')->assertJsonPath('shown', false)
            ->assertJsonPath('listed', true)->assertJsonPath('showPhoto', true)->assertJsonPath('shownFields', [$skills->key]);

        $this->app->make(PersonRecords::class)->correctDateOfBirth($person, now()->toImmutable()->startOfDay()->subYears(30));

        $this->assertSame([$person->public_id], array_column((array) $this->search($word, 25, $as)->json('items'), 'personId'), 'Once the date is on record they show as they chose, with nothing to do again.');
        $this->callOperation('GET', $this->personPath($person, 'websiteDirectoryListing'), headers: $own)->assertStatus(200)
            ->assertJsonPath('ageReason', null)->assertJsonPath('shown', true);
    }

    public function test_a_walk_past_its_limit_of_people_read_gives_a_short_page_with_a_cursor_and_loses_nobody(): void
    {
        $this->app->instance(WebsiteDirectoryListings::class, $this->app->make(WebsiteDirectoryListings::class, ['scanLimit' => 7]));
        [, $as] = $this->member();
        $word = 'Weave'.bin2hex(random_bytes(4));
        $people = [];
        foreach (range(10, 21) as $n) {
            $people[] = $this->listed("{$word} {$n}")->public_id;
        }

        $found = [];
        $short = 0;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=25&words='.urlencode($word).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $items = array_column((array) $page->json('items'), 'personId');
            $found = [...$found, ...$items];
            $cursor = $page->json('nextCursor');
            $short += is_string($cursor) && count($items) < 25 ? 1 : 0;
        } while (is_string($cursor));

        $this->assertSame($people, $found, 'Every match is found once, in name order, across the pages.');
        $this->assertGreaterThan(1, $short, 'A walk stopped at its limit gives a short page and a cursor.');
    }

    /**
     * A person of a name of the test's own, in good standing and listed, showing a value where given.
     *
     * @param  string  $name  Their name.
     * @param  int  $age  Their age.
     * @param  ?ProfileField  $field  The field of the value they show; a new one when null and a value is given.
     * @param  ?string  $shownValue  The value they choose to show; none when null.
     */
    private function listed(string $name, int $age = 34, ?ProfileField $field = null, ?string $shownValue = null): Person
    {
        $person = $this->people->person($age, $name);
        $this->fixture->inGoodStanding(holder: $person);
        $shown = [];
        if ($shownValue !== null) {
            $field ??= $this->field();
            $this->setValue($person, $field, $shownValue);
            $shown[] = $field->key;
        }
        $this->choose($person, new ListingChoices(true, false, false, $shown));

        return $person;
    }

    /**
     * Change a field through the service.
     *
     * @param  ProfileField  $field  The field.
     * @param  ProfileFieldChange  $change  What changes.
     */
    private function changeField(ProfileField $field, ProfileFieldChange $change): void
    {
        $this->assertInstanceOf(ProfileField::class, $this->fields->change($field, $change));
    }

    /**
     * A search's first page.
     *
     * @param  string  $words  The words.
     * @param  int  $limit  The page's size.
     * @param  array<string, string>  $as  Who searches.
     * @return TestResponse<Response>
     */
    private function search(string $words, int $limit, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit='.$limit.'&words='.urlencode($words), headers: $as)->assertStatus(200);
    }
}
