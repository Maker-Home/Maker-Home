<?php

declare(strict_types=1);

namespace Tests\Feature\WebsiteDirectory;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\People\ContactPointType;
use App\Enums\People\ProfileFieldType;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing;
use App\Support\People\PeopleSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\WebsiteDirectory\ListingChoices;
use App\Support\WebsiteDirectory\WebsiteDirectorySettings;
use Illuminate\Support\Facades\DB;
use Tests\Feature\People\PersonProfileTestCase;

/**
 * The website directory through its operations (docs/design.md DIR-1 to DIR-4): nobody is listed
 * until they choose; an entry shows the name and only what was chosen; only a member in good standing or
 * grace searches and reads, with a token that carries their roles; a person whose standing has gone is
 * found nowhere; a person under 18 shows by name alone; a search is counted against its searcher; and only
 * a person makes their own choices.
 */
final class WebsiteDirectoryTest extends PersonProfileTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
    }

    public function test_nobody_is_listed_until_they_choose_to_be(): void
    {
        [, $as] = $this->member();
        $word = 'Quiet'.bin2hex(random_bytes(4));
        $quiet = $this->inGoodStanding("{$word} Person");
        $this->photo($quiet);

        $this->assertSame([], $this->found($word, $as));
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$quiet->public_id, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$quiet->public_id.'/photo', headers: $as)->assertStatus(404);

        $this->choose($quiet, new ListingChoices(true, false, false, []));
        $this->assertSame([$quiet->public_id], array_column($this->found($word, $as), 'personId'));
    }

    public function test_an_entry_shows_the_name_and_only_what_was_chosen_and_never_an_email_address(): void
    {
        [, $as] = $this->member();
        [$listed] = $this->member();
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $hidden = $this->field(ProfileFieldVisibility::Profile);
        $notOffered = $this->field(ProfileFieldVisibility::Profile, inWebsiteDirectory: false);
        $this->setValue($listed, $skills, 'Laser cutting');
        $this->setValue($listed, $hidden, 'Kept to myself');
        $this->setValue($listed, $notOffered, 'Not for the website directory');
        $picture = $this->photo($listed);
        $this->choose($listed, new ListingChoices(true, false, false, [$skills->key]));

        $entry = $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$listed->public_id, headers: $as)->assertStatus(200);

        $this->assertSame('no-store', $entry->headers->get('Cache-Control'));
        $this->assertSame(['personId', 'etag', 'name', 'photoUrl', 'fields', 'completedPrograms'], array_keys((array) $entry->json()));
        $entry->assertJsonPath('name', $listed->display_name)->assertJsonPath('photoUrl', null)->assertJsonPath('completedPrograms', [])
            ->assertJsonPath('fields', [['fieldKey' => $skills->key, 'name' => 'A sample field', 'type' => 'text', 'value' => 'Laser cutting']]);
        $email = $this->stored(ContactPoint::class)->where('person_id', $listed->id)->where('type', ContactPointType::Email->value)->value('value');
        $this->assertIsString($email);
        $this->assertStringNotContainsString($email, (string) $entry->getContent(), 'An entry carries no email address.');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$listed->public_id.'/photo', headers: $as)->assertStatus(404);
        $this->assertSame([], $this->found('myself', $as), 'A value not chosen is not searched.');

        $this->choose($listed, new ListingChoices(true, true, false, [$skills->key]));
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$listed->public_id, headers: $as)->assertStatus(200)->assertJsonPath('photoUrl', fn (mixed $url): bool => is_string($url) && str_contains($url, '/api/v1/websiteDirectoryListings/'.$listed->public_id.'/photo?v='));
        $photo = $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$listed->public_id.'/photo', headers: $as)->assertStatus(200);
        $this->assertSame($picture, $photo->streamedContent());
        $this->assertSame('no-store', $photo->headers->get('Cache-Control'));
    }

    public function test_a_row_of_a_search_carries_no_email_address_and_leaves_out_the_programs_completed(): void
    {
        [, $as] = $this->member();
        [$listed] = $this->member();
        $this->choose($listed, new ListingChoices(true, false, false, []));

        $search = $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words='.urlencode($listed->display_name), headers: $as)->assertStatus(200);

        $rows = array_values(array_filter((array) $search->json('items'), static fn (array $row): bool => $row['personId'] === $listed->public_id));
        $this->assertSame([['personId', 'etag', 'name', 'photoUrl', 'fields']], array_map(static fn (array $row): array => array_keys($row), $rows));
        $email = $this->stored(ContactPoint::class)->where('person_id', $listed->id)->where('type', ContactPointType::Email->value)->value('value');
        $this->assertIsString($email);
        $this->assertStringNotContainsString($email, (string) $search->getContent());
    }

    public function test_an_entry_shows_each_type_in_its_form_and_a_search_matches_each_but_yes_or_no_by_its_text(): void
    {
        [, $as] = $this->member();
        $word = 'Typed'.bin2hex(random_bytes(4));
        $listed = $this->inGoodStanding("{$word} Sample");
        $values = [
            [$this->field(type: ProfileFieldType::Number), 7.5],
            [$this->field(type: ProfileFieldType::Date), '2001-03-04'],
            [$this->field(type: ProfileFieldType::Boolean), true],
            [$this->field(type: ProfileFieldType::Choice, choices: ['Metal shop', 'Wood shop']), 'Metal shop'],
            [$this->field(type: ProfileFieldType::MultipleChoice, choices: ['Wood shop', 'CNC']), ['Wood shop', 'CNC']],
        ];
        foreach ($values as [$field, $value]) {
            $this->setValue($listed, $field, $value);
        }
        $this->choose($listed, new ListingChoices(true, false, false, array_map(static fn (array $value): string => $value[0]->key, $values)));

        $entry = $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$listed->public_id, headers: $as)->assertStatus(200);

        $shown = array_column((array) $entry->json('fields'), null, 'fieldKey');
        foreach ($values as [$field, $value]) {
            $this->assertSame([$field->type->value, $value], [$shown[$field->key]['type'] ?? null, $shown[$field->key]['value'] ?? null]);
        }
        foreach (['7.5', '2001-03-04', 'metal', 'CNC'] as $text) {
            $this->assertSame([$listed->public_id], array_column($this->found("{$word} {$text}", $as), 'personId'), "A search for {$text} finds its value.");
        }
        $this->assertSame([], $this->found("{$word} true", $as), 'A yes or no is matched by no word.');
    }

    public function test_a_search_finds_by_name_and_by_a_value_shown_in_small_pages_in_name_order(): void
    {
        [, $as] = $this->member();
        $word = 'Weld'.bin2hex(random_bytes(4));
        $skills = $this->field();
        $people = [];
        foreach (['Bea', 'Abe', 'Cal'] as $first) {
            $person = $this->inGoodStanding("{$first} Sample");
            $this->setValue($person, $skills, "{$word} and woodwork");
            $this->choose($person, new ListingChoices(true, false, false, [$skills->key]));
            $people[$first] = $person;
        }

        $first = $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words='.urlencode("woodwork {$word}").'&limit=2', headers: $as)->assertStatus(200);
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $first->json()));
        $this->assertSame([$people['Abe']->public_id, $people['Bea']->public_id], array_column((array) $first->json('items'), 'personId'));
        $second = $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words='.urlencode($word).'&limit=2&cursor='.$first->json('nextCursor'), headers: $as)->assertStatus(200);
        $this->assertSame([$people['Cal']->public_id], array_column((array) $second->json('items'), 'personId'));
        $this->assertSame([$people['Cal']->public_id], array_column($this->found("Cal {$word}", $as), 'personId'));

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=26', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit']]]);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?export=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['export']]]);
    }

    public function test_a_lapsed_member_cannot_search_and_is_found_nowhere(): void
    {
        [, $as] = $this->member();
        $lapsed = $this->stored(Person::class)->whereKey($this->fixture->lapsed()->person_id)->firstOrFail();
        $this->choose($lapsed, new ListingChoices(true, false, false, []));
        [, $asLapsed] = $this->signedIn(person: $lapsed);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings', headers: $asLapsed)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$lapsed->public_id, headers: $asLapsed)->assertStatus(403);
        $this->assertSame([], $this->found($lapsed->display_name, $as));
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$lapsed->public_id, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$this->unknownId()->value, headers: $as)->assertStatus(404);
        $this->assertTrue($this->stored(WebsiteDirectoryListing::class)->where('person_id', $lapsed->id)->value('listed'), 'Leaving the website directory is derived: the choice stays.');
    }

    public function test_a_members_personal_token_reads_the_directory_as_the_member_does_and_nobody_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $person);
        [, $personal] = $this->signedInWithPersonalToken(person: $person);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings', headers: $personal)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings')->assertStatus(401);
    }

    public function test_a_member_under_18_is_not_in_the_directory_whatever_they_chose_and_is_told_why(): void
    {
        [, $as] = $this->member();
        [$young] = $this->member(age: 16);
        $skills = $this->field();
        $this->setValue($young, $skills, 'Robotics');
        $this->photo($young);
        $this->choose($young, new ListingChoices(true, true, true, [$skills->key]));
        [, $own] = $this->signedIn(person: $young);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$young->public_id, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$young->public_id.'/photo', headers: $as)->assertStatus(404);
        $this->assertSame([], $this->found('Robotics', $as));
        $this->assertSame([], $this->found($young->display_name, $as), 'Not even the name is found.');
        $this->callOperation('GET', $this->personPath($young, 'websiteDirectoryListing'), headers: $own)->assertStatus(200)
            ->assertJsonPath('ageReason', 'under18')->assertJsonPath('shown', false)->assertJsonPath('listed', true)->assertJsonPath('showPhoto', true);
    }

    public function test_a_member_shows_as_they_chose_from_their_eighteenth_birthday_where_the_organization_is(): void
    {
        $start = now()->toImmutable()->setTime(12, 0);
        $this->travelTo($start);
        [, $as] = $this->member();
        [$young] = $this->member(age: 30);
        $this->app->make(PersonRepository::class)->correctDateOfBirth($young, $start->startOfDay()->subYears(18)->addDay());
        $this->choose($young, new ListingChoices(true, false, false, []));
        [, $own] = $this->signedIn(person: $young);
        $rows = DB::table('website_directory_listings')->where('person_id', $young->id)->get()->all();
        $this->travelTo($start->setTime(20, 0));

        $this->settings->set(PeopleSettings::TIME_ZONE, 'Etc/UTC');
        $this->assertSame([], $this->found($young->display_name, $as), 'The day before the birthday where the organization is.');
        $this->callOperation('GET', $this->personPath($young, 'websiteDirectoryListing'), headers: $own)->assertStatus(200)->assertJsonPath('ageReason', 'under18');

        $this->settings->set(PeopleSettings::TIME_ZONE, 'Pacific/Kiritimati');
        $this->assertSame([$young->public_id], array_column($this->found($young->display_name, $as), 'personId'), 'The birthday has come where the organization is.');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings/'.$young->public_id, headers: $as)->assertStatus(200)->assertJsonPath('name', $young->display_name);
        $this->callOperation('GET', $this->personPath($young, 'websiteDirectoryListing'), headers: $own)->assertStatus(200)->assertJsonPath('ageReason', null)->assertJsonPath('shown', true);
        $this->assertEquals($rows, DB::table('website_directory_listings')->where('person_id', $young->id)->get()->all(), 'Nothing is written when the birthday comes.');
    }

    public function test_the_search_limit_is_a_setting_of_its_own_that_holds_for_one_searcher_with_or_without_a_cursor_and_leaves_another_alone(): void
    {
        $this->settings->set(WebsiteDirectorySettings::SEARCHES_PER_MINUTE, 2);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignedInMember), 100);
        [, $one] = $this->member();
        [, $another] = $this->member();

        $first = $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=1', headers: $one)->assertStatus(200);
        $this->assertIsString($first->json('nextCursor'), 'The website directory holds more than one person listed by other tests.');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=1&cursor='.$first->json('nextCursor'), headers: $one)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=1&cursor='.$first->json('nextCursor'), headers: $one)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperation('GET', '/api/v1/websiteDirectoryListings', headers: $one)->assertStatus(429);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings', headers: $another)->assertStatus(200);
    }

    public function test_the_reads_of_an_entry_and_its_photo_are_counted_against_the_reader_apart_from_the_searches(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignedInMember), 3);
        [, $reader] = $this->member();
        [, $another] = $this->member();
        [$listed] = $this->member();
        $this->photo($listed);
        $this->choose($listed, new ListingChoices(true, true, false, []));
        $entry = '/api/v1/websiteDirectoryListings/'.$listed->public_id;

        $this->callOperation('GET', $entry, headers: $reader)->assertStatus(200);
        $this->callOperation('GET', $entry.'/photo', headers: $reader)->assertStatus(200);
        $this->callOperation('GET', $entry, headers: $reader)->assertStatus(200);
        $this->callOperation('GET', $entry.'/photo', headers: $reader)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperation('GET', $entry, headers: $reader)->assertStatus(429);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings', headers: $reader)->assertStatus(200);
        $this->callOperation('GET', $entry, headers: $another)->assertStatus(200);
    }

    public function test_a_person_makes_and_reads_their_own_choices_and_nobody_elses(): void
    {
        [$person, $as] = $this->member();
        $skills = $this->field();
        $unset = $this->field();
        $adminNotes = $this->field(ProfileFieldVisibility::Admin, inWebsiteDirectory: false);
        $this->setValue($person, $skills, 'Sewing');
        $this->setValue($person, $adminNotes, 'Kept by admins');
        $path = $this->personPath($person, 'websiteDirectoryListing');

        $before = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
        $this->assertSame(['personId', 'etag', 'listed', 'showPhoto', 'showCertifications', 'shownFields', 'shown', 'ageReason'], array_keys((array) $before->json()));
        $before->assertJsonPath('listed', false)->assertJsonPath('shown', false);

        $this->callOperation('PUT', $path, ['listed' => true, 'shownFields' => [$skills->key]], $this->withTagOf($path, $as))->assertStatus(200)
            ->assertJsonPath('listed', true)->assertJsonPath('shownFields', [$skills->key])->assertJsonPath('shown', true);
        $this->callOperation('PUT', $path, ['listed' => true, 'shownFields' => [$unset->key, $adminNotes->key]], $this->withTagOf($path, $as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shownFields.0', 'shownFields.1']]]);
        $this->callOperation('PUT', $path, ['listed' => true, 'showRoles' => true], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['showRoles']]]);
        $this->callOperation('PUT', $path, ['listed' => true, 'showEmail' => true], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['showEmail']]]);
        $this->callOperation('PUT', $path, ['showPhoto' => true], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['listed']]]);

        [, $other] = $this->member();
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', $path, ['listed' => false], $this->withTagOf($path, $other))->assertStatus(403);
        $this->assertSame([$skills->key], $this->websiteDirectory->choicesOf($person)->shownFields);
        $this->assertTrue($this->websiteDirectory->choicesOf($person)->listed);
    }

    public function test_a_personal_token_makes_its_persons_own_choices(): void
    {
        ['person' => $person, 'headers' => $as] = $this->callers->withPersonalToken();

        $this->callOperation('PUT', $this->personPath($person, 'websiteDirectoryListing'), ['listed' => true], $this->withTagOf($this->personPath($person, 'websiteDirectoryListing'), $as))->assertStatus(200)->assertJsonPath('listed', true)->assertJsonPath('shown', false);
    }

    /**
     * The people a search finds on its first page.
     *
     * @param  string  $words  The words.
     * @param  array<string, string>  $as  Who searches.
     * @return list<array<string, mixed>>
     */
    private function found(string $words, array $as): array
    {
        /** @var list<array<string, mixed>> */
        return (array) $this->callOperation('GET', '/api/v1/websiteDirectoryListings?limit=25&words='.urlencode($words), headers: $as)->assertStatus(200)->json('items');
    }

    /**
     * A person of a name of the test's own, in good standing, who never signs in.
     *
     * @param  string  $name  Their name.
     */
    private function inGoodStanding(string $name): Person
    {
        $person = $this->people->person(name: $name);
        $this->fixture->inGoodStanding(holder: $person);

        return $person;
    }
}
