<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Support\Facades\DB;

/**
 * The writes of the directory take their record's tag: a person's photo, private photo and values the person's, a
 * listing the listing's, and a field the tag of its row of the list of fields (API-26, MEM-13, DIR-1).
 */
final class PersonProfileTagsTest extends PersonProfileTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_a_membership_ending_leaves_the_tag_of_the_listing_it_takes_out_of_the_directory'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

    public function test_a_photo_kept_in_place_of_another_moves_the_persons_tag_and_a_save_from_the_tag_before_it_is_refused(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPersonEdit]);
        $person = $this->people->person();
        $this->photo($person);
        $read = '/api/v1/people/'.$person->public_id;
        $before = $this->withTagOf($read, $admin);
        $this->travel(1)->seconds();

        $replaced = $this->callOperationWithBody('PUT', $read.'/photo', self::png(4, 4), 'image/png', $before)->assertStatus(200);

        $this->assertNotSame($before['If-Match'], $replaced->json('etag'), 'A photo kept in place of another is a change of the person.');
        $this->assertNotNull($replaced->json('photoUrl'));
        $this->callOperation('PATCH', $read, ['displayName' => 'Saved From Before'], $before)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertNotSame('Saved From Before', DB::table('people')->where('id', $person->id)->value('display_name'));
    }

    public function test_a_membership_ending_leaves_the_tag_of_the_listing_it_takes_out_of_the_directory(): void
    {
        $person = $this->people->withSignIn();
        $membership = $this->fixture->inGoodStanding(holder: $person);
        [, $own] = $this->signedIn(person: $person);
        $this->choose($person, new ListingChoices(true, false, false, []));
        $path = $this->personPath($person, 'websiteDirectoryListing');
        $before = $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('shown', true);

        $yesterday = $this->fixture->day(-1);
        DB::transaction(static fn (): bool => $membership->forceFill(['ends_on' => $yesterday])->save());

        $after = $this->callOperation('GET', $path, headers: $own)->assertStatus(200)->assertJsonPath('shown', false);
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
