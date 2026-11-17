<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use Tests\Support\Admin\ContractAnswers as A;

/**
 * The member directory (docs/design.md POR-14, DIR-1 to DIR-3), with the client faked: the menu offers it
 * only to a person who may search it; the page searches with the words typed and shows the person's own
 * listing, from two calls; a person who may not see it is shown the server's refusal; an entry with its
 * photo drawn into the page, their pronouns and the courses they completed, and never an email address;
 * a person the directory does not show is not found; and the listing's form
 * and its save.
 */
final class DirectoryTest extends PortalTestCase
{
    /** A picture's bytes: the eight bytes that begin every PNG, and a little more. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsamplePictureBytes";

    /**
     * The member's listing.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function listing(array $fields = []): array
    {
        return ['personId' => $this->personId, 'listed' => true, 'showPhoto' => true, 'showCertifications' => false,
            'shownFields' => [], 'shown' => true, 'ageReason' => null, ...$fields];
    }

    /**
     * One person as the directory shows them.
     *
     * @param  string  $word  A word their id is made from.
     * @param  string  $name  Their name.
     * @param  bool  $hasPhoto  Whether their photo shows.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $name, bool $hasPhoto = false): array
    {
        return ['personId' => A::id($word), 'name' => $name, 'hasPhoto' => $hasPhoto,
            'fields' => [['fieldKey' => 'pronouns', 'name' => 'Pronouns', 'value' => 'they/them'], ['fieldKey' => 'skills', 'name' => 'Skills', 'value' => 'Laser cutting']]];
    }

    /**
     * One person as the read of their entry gives them, with the courses they completed.
     *
     * @param  string  $word  A word their id is made from.
     * @param  string  $name  Their name.
     * @param  list<string>  $courses  The names of the courses they completed.
     * @param  bool  $hasPhoto  Whether their photo shows.
     * @return array<string, mixed>
     */
    private static function read(string $word, string $name, array $courses = [], bool $hasPhoto = false): array
    {
        return [...self::entry($word, $name, $hasPhoto), 'completedCourses' => array_map(static fn (string $course): array => ['id' => A::id($course), 'name' => $course], $courses)];
    }

    /**
     * Sign a member in who may search the directory, as the read of who is calling says.
     *
     * @param  array<string, mixed>  $fields  Fields of their record.
     */
    private function signInAsSearcher(array $fields = []): void
    {
        $this->signInAsMember($fields, [], ['members.directory.search']);
    }

    public function test_the_page_searches_with_the_words_typed_and_shows_the_own_listing_from_two_calls(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings', 200, A::list([self::entry('maker', 'Sample Maker')], 'nextOne'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/directoryListing', 200, $this->listing());

        $page = $this->get('/portal/directory?search=laser');

        self::assertPortalPage($page);
        $this->assertStringContainsString('<span class="nav-link-title">Directory</span>', self::barOf($page), 'The menu offers the directory.');
        $page->assertSeeText('Sample Maker')->assertSeeText('You are in the directory.')
            ->assertSee('href="'.url('/portal/directory/'.A::id('maker')).'"', false)->assertSee('Show more members');
        preg_match_all('#<a [^>]*data-testid="directoryPerson">([^<]*)</a>#', (string) $page->getContent(), $names);
        $this->assertSame(['Sample Maker'], $names[1], 'The list is of names, each a link.');
        $page->assertDontSeeText('Laser cutting')->assertDontSeeText('they/them')->assertDontSee('mailto:', false);
        $search = $this->api->callsTo('GET', '/api/v1/directoryListings');
        $this->assertCount(1, $search);
        $this->assertSame('laser', $search[0]['query']['words']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/directoryListing'));
    }

    public function test_a_person_who_may_not_search_is_not_offered_it_and_is_shown_the_servers_refusal(): void
    {
        $this->signInAsMember();
        $this->api->answer('GET', '/api/v1/directoryListings', 403, A::refusal('permissionMissing', 'Only members in good standing can see the directory.', [], 'members.directory.search'));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/directoryListing', 200, $this->listing(['shown' => false]));

        $page = $this->get('/portal/directory');

        $page->assertOk()->assertSeeText('Only members in good standing can see the directory.')->assertDontSee('data-testid="directoryPerson"', false)
            ->assertSeeText('You chose to be listed, but the directory shows only members in good standing');
        $this->assertStringNotContainsString('>Directory</span>', self::barOf($page), 'The menu does not offer the directory.');
    }

    public function test_a_person_under_18_is_told_why_they_are_not_in_it(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings', 200, A::list([]));
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/directoryListing', 200, $this->listing(['shown' => false, 'ageReason' => 'under18']));

        $this->get('/portal/directory')->assertOk()->assertSeeText('The directory shows members from 18')->assertSeeText('Nobody is listed yet.');
    }

    public function test_an_entry_shows_what_they_chose_with_their_photo_drawn_into_the_page(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings/'.A::id('maker'), 200, self::read('maker', 'Sample Maker', ['Laser safety', 'Intro to welding'], true));
        $this->api->answerFile('GET', '/api/v1/directoryListings/'.A::id('maker').'/photo', self::PICTURE, 'image/png', 'photo.png');

        $page = $this->get('/portal/directory/'.A::id('maker'));

        self::assertPortalPage($page);
        $page->assertSeeText('Sample Maker')->assertSeeText('Pronouns')->assertSeeText('they/them')->assertSeeText('Laser cutting')
            ->assertSee('src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', false)->assertDontSee('mailto:', false);
        $page->assertSeeTextInOrder(['Completed courses', 'Laser safety', 'Intro to welding']);
    }

    public function test_an_entry_with_no_completed_course_draws_nothing_of_them(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings/'.A::id('maker'), 200, self::read('maker', 'Sample Maker'));

        $this->get('/portal/directory/'.A::id('maker'))->assertOk()->assertSeeText('they/them')
            ->assertDontSeeText('Completed courses')->assertDontSee('data-testid="completedCourses"', false);
    }

    public function test_an_entry_without_a_photo_asks_for_none(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings/'.A::id('maker'), 200, self::read('maker', 'Sample Maker'));

        $this->get('/portal/directory/'.A::id('maker'))->assertOk()->assertDontSee('data-testid="directoryPhoto"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/directoryListings/'.A::id('maker').'/photo'));
    }

    public function test_a_photo_that_is_no_picture_is_not_drawn(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings/'.A::id('maker'), 200, self::read('maker', 'Sample Maker', [], true));
        $this->api->answerFile('GET', '/api/v1/directoryListings/'.A::id('maker').'/photo', '<svg onload="alert(1)"/>', 'image/svg+xml', 'photo.svg');

        $this->get('/portal/directory/'.A::id('maker'))->assertOk()->assertDontSee('data-testid="directoryPhoto"', false)->assertDontSee('onload', false);
    }

    public function test_a_person_the_directory_does_not_show_is_not_found(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('GET', '/api/v1/directoryListings/'.A::id('lapsed'), 404, A::refusal('notFound', 'There is no such person in the directory.'));

        $this->get('/portal/directory/'.A::id('lapsed'))->assertNotFound()->assertSeeText('There is no such person in the directory.');
    }

    public function test_the_listing_form_offers_each_value_whose_field_may_show_from_three_calls(): void
    {
        $this->signInAsSearcher(['nameFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'value' => 'Laser cutting']],
            'profileFields' => [['fieldKey' => 'shirt', 'name' => 'Shirt size', 'value' => 'M']]]);
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/directoryListing', 200, $this->listing(['shownFields' => ['skills']]));
        $field = static fn (string $key, string $name, bool $inDirectory): array => ['key' => $key, 'name' => $name, 'visibility' => 'name', 'inDirectory' => $inDirectory, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
        $this->api->answer('GET', '/api/v1/profileFields', 200, A::list([$field('skills', 'Skills', true), $field('shirt', 'Shirt size', false)]));

        $form = $this->get('/portal/directory/listing/edit');

        $form->assertOk()->assertSee('data-mh-modal-body', false)->assertSeeText('Skills: Laser cutting')->assertDontSeeText('Shirt size');
        $this->assertMatchesRegularExpression('#name="shownFields\[\]" value="skills"\s+checked#', (string) $form->getContent());
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/profileFields'));
    }

    public function test_saving_the_listing_sends_each_box_and_a_box_left_clear_is_no(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('PUT', '/api/v1/people/'.$this->personId.'/directoryListing', 200, $this->listing());

        $this->put('/portal/directory/listing', ['listed' => '1', 'showCertifications' => '1', 'showEmail' => '1', 'shownFields' => ['skills', 'skills']])->assertRedirect('/portal/directory');

        $this->assertSame(['listed' => true, 'showPhoto' => false, 'showCertifications' => true, 'shownFields' => ['skills']],
            $this->api->callsTo('PUT', '/api/v1/people/'.$this->personId.'/directoryListing')[0]['body']);
    }

    public function test_a_refused_listing_goes_back_to_its_form(): void
    {
        $this->signInAsSearcher();
        $this->api->answer('PUT', '/api/v1/people/'.$this->personId.'/directoryListing', 400, A::refusal('malformed', 'That field cannot show in the directory.'));

        $this->put('/portal/directory/listing', ['listed' => '1', 'shownFields' => ['shirt']])->assertRedirect('/portal/directory/listing/edit');
    }
}
