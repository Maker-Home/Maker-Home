<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\People\ProfileFieldVisibility;
use App\Support\WebsiteDirectory\ListingChoices;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of the directory take their record's tag (docs/design.md API-26, MEM-13, DIR-1), the clock
 * stopped: a person's photo, private photo and values of the organization's fields take the person's tag, as
 * the person holds them, and a person's listing takes the listing's. A field the organization defines has no
 * read of one, and takes the tag of its row of the list of fields. Each, made from a tag another's change moved
 * past, is refused `changedSinceRead` and changes nothing; made from the current one it is taken, and answers
 * its record with the tag its read now gives. Whether the directory shows the person is worked out at each
 * read: their membership ending leaves the listing's tag. A photo kept in place of another moves the person's tag,
 * as the person carries when the photo on file was kept.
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

    use GuardedWrites;

    public function test_each_write_of_a_persons_photo_fields_and_listing_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit]);
        [, $photographer] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPrivatePhotoEdit]);
        $skills = $this->field(ProfileFieldVisibility::Profile);
        $rename = function (string $read) use ($admin): void {
            $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $admin))->assertStatus(200);
        };
        $stored = static fn (string $read): array => [
            (array) DB::table('people')->where('public_id', basename($read))->first(),
            DB::table('person_photos')->count(),
            DB::table('person_private_photos')->count(),
            DB::table('profile_field_values')->count(),
        ];

        foreach ([
            'setPersonPhoto' => [$admin, fn (string $read, array $headers): TestResponse => $this->callOperationWithBody('PUT', $read.'/photo', self::png(4, 4), 'image/png', $headers)],
            'removePersonPhoto' => [$admin, fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/photo', headers: $headers)],
            'setPersonPrivatePhoto' => [$photographer, fn (string $read, array $headers): TestResponse => $this->callOperationWithBody('PUT', $read.'/privatePhoto', self::png(4, 4), 'image/png', $headers)],
            'setPersonProfileFields' => [$admin, fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/profileFields', ['values' => [['fieldKey' => $skills->key, 'value' => 'Welding']]], $headers)],
        ] as $name => [$as, $write]) {
            $record = function (): string {
                $person = $this->people->person();
                $this->photo($person);

                return '/api/v1/people/'.$person->public_id;
            };
            $this->assertStaleRefusedAndCurrentTaken([$name => ['record' => $record, 'write' => $write, 'meanwhile' => $rename, 'stored' => $stored]], $as);
        }

        // Switched off with the website directory's routes (routes/api/personProfile.php).
        // [$member, $own] = $this->member();
        // $listing = $this->personPath($member, 'websiteDirectoryListing');
        // $this->assertStaleRefusedAndCurrentTaken(['changeWebsiteDirectoryListing' => [
        //     'record' => static fn (): string => $listing,
        //     'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read, ['listed' => true, 'showPhoto' => true], $headers),
        //     'meanwhile' => function () use ($member): void {
        //         $this->choose($member, new ListingChoices(true, false, false, []));
        //     },
        //     'stored' => fn (): ListingChoices => $this->websiteDirectory->choicesOf($member),
        // ]], $own);
    }

    public function test_a_photo_kept_in_place_of_another_moves_the_persons_tag_and_a_save_from_the_tag_before_it_is_refused(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit]);
        $person = $this->people->person();
        $this->photo($person);
        $read = '/api/v1/people/'.$person->public_id;
        $before = $this->withTagOf($read, $admin);
        $this->travel(1)->seconds();

        $replaced = $this->callOperationWithBody('PUT', $read.'/photo', self::png(4, 4), 'image/png', $before)->assertStatus(200);

        $this->assertNotSame($before['If-Match'], $replaced->json('etag'), 'A photo kept in place of another is a change of the person.');
        $this->assertNotNull($replaced->json('photoKeptAt'));
        $this->callOperation('PATCH', $read, ['displayName' => 'Saved From Before'], $before)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertNotSame('Saved From Before', DB::table('people')->where('id', $person->id)->value('display_name'));
    }

    public function test_each_write_of_a_field_is_refused_from_a_stale_tag_of_its_row_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn([Permission::MembersProfileFieldCreate, Permission::MembersProfileFieldDelete, Permission::MembersProfileFieldEdit]);
        $writes = [
            'changeProfileField' => fn (string $path, array $headers): TestResponse => $this->callOperation('PATCH', $path, ['name' => 'Interests'], $headers),
            'retireProfileField' => fn (string $path, array $headers): TestResponse => $this->callOperation('DELETE', $path, headers: $headers),
        ];

        foreach ($writes as $name => $write) {
            $field = $this->field(ProfileFieldVisibility::Profile);
            $path = '/api/v1/profileFields/'.$field->key;
            $stale = $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as);
            $this->callOperation('PATCH', $path, ['name' => 'Renamed meanwhile'], $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200);
            $before = (array) DB::table('profile_fields')->where('id', $field->id)->first();

            $write($path, $stale)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
            $this->assertEquals($before, (array) DB::table('profile_fields')->where('id', $field->id)->first(), "{$name} changes nothing");

            $write($path, $this->withRowTagOf('/api/v1/profileFields', 'key', $field->key, $as))->assertStatus(200);
        }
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
