<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Http\Resources\MailingLists\MailingListMember;
use App\Http\Resources\People\Person as PersonResource;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\ResponseWriter;
use App\Support\Api\Visibility;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\PersonView;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The address of a person's picture, in their own answer and in every mention of them (docs/design.md
 * MEM-13, API-25, SEC-10): `photoUrl` is given to exactly those whom readPersonPhoto gives the picture, is
 * that read's address where it would give one and null where it would not, so a page asks for a photo only
 * where there is one. Who may see a photo is a permission, so each caller is tried both ways and the two
 * answers are compared. A list of people costs what a read does however many it holds.
 */
final class PersonPhotoUrlTest extends PersonProfileTestCase
{
    public function test_the_person_themselves_is_told_whether_they_have_a_photo(): void
    {
        [$person, $as] = $this->signedIn();
        $this->assertFalse($this->hasPhoto($person, $as), 'Nothing on file is false.');

        $this->photo($person);

        $this->assertTrue($this->hasPhoto($person, $as));
    }

    public function test_an_admin_who_may_see_the_photo_a_guardian_and_a_key_are_told_it(): void
    {
        $person = $this->people->person();
        $this->photo($person);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $this->photo($minor);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        $this->assertTrue($this->hasPhoto($person, $admin));
        $this->assertTrue($this->hasPhoto($minor, $asGuardian));
        $this->assertTrue($this->hasPhoto($person, $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView])));
    }

    public function test_a_caller_who_would_be_refused_the_photo_is_not_told_one_exists(): void
    {
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        $this->photo($adult);
        [, $asPayer] = $this->signedIn(person: $payer);

        $read = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(200);

        $this->assertArrayNotHasKey('photoUrl', (array) $read->json(), 'A payer who is not given the photo is not told whether there is one.');
        $this->callOperation('GET', $this->personPath($adult, 'photo'), headers: $asPayer)->assertStatus(403);
    }

    public function test_the_address_is_given_exactly_where_read_person_photo_gives_the_picture(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        $this->photo($adult);
        // The payer is the young person's guardian: with a photo, a refusal and a photo that is not there tell apart.
        $this->photo($payer);
        $without = $this->people->person();
        $withPhoto = $this->people->person();
        $this->photo($withPhoto);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $key = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $callers = ['the payer' => $asPayer, 'the adult' => $asAdult, 'a person under 18' => $asMinor, 'an admin' => $admin, 'a key' => $key];
        $compared = 0;

        foreach ($callers as $who => $as) {
            foreach ([$adult, $payer, $without, $withPhoto] as $person) {
                $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as);
                $given = $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->getStatusCode() === 200;
                $url = $read->getStatusCode() === 200 ? $read->json('photoUrl') : null;
                $this->assertSame($given, is_string($url), "{$who} reading {$person->display_name}: photoUrl says what readPersonPhoto answers.");
                if (is_string($url)) {
                    $this->assertStringStartsWith((string) config('app.url').$this->personPath($person, 'photo').'?v=', $url, 'It is the address of readPersonPhoto on this server.');
                }
                $compared += $given ? 1 : 0;
            }
        }
        $this->assertGreaterThanOrEqual(3, $compared, 'Some callers were given a photo, so both answers were tried.');
    }

    public function test_a_child_who_sees_their_guardians_profile_is_not_given_the_address_the_read_refuses(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $this->photo($guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        $caller = $this->app->make(CallerFixture::class)->caller($minor);

        $this->assertContains(VisibilityClass::Profile, $this->app->make(Authorizer::class)->visibleClasses($caller, $guardian->publicId()), 'The child sees their guardian\'s profile.');
        $this->callOperation('GET', $this->personPath($guardian, 'photo'), headers: $asMinor)->assertStatus(403);
        $mention = (array) $this->app->make(ResponseWriter::class)->fields(new MailingListMember('someone@example.org', Reference::of($guardian)), $caller)['person'];
        $this->assertSame(['id', 'etag', 'name'], array_keys($mention), 'The address is left out where its read refuses the picture.');
    }

    public function test_a_role_with_viewing_people_alone_is_not_given_the_address_on_the_record_or_a_mention(): void
    {
        $person = $this->people->person();
        $this->photo($person);
        [$viewer, $as] = $this->signedIn([Permission::MembersPersonView]);

        $read = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json();

        $this->assertArrayHasKey('useGravatar', $read, 'Viewing people shows the profile.');
        $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->assertStatus(403);
        $this->assertArrayNotHasKey('photoUrl', $read);
        $mention = (array) $this->app->make(ResponseWriter::class)->fields(new MailingListMember('someone@example.org', Reference::of($person)), $this->app->make(CallerFixture::class)->caller($viewer))['person'];
        $this->assertSame(['id', 'etag', 'name'], array_keys($mention), 'A mention gives no address either.');
    }

    public function test_a_personal_token_narrowed_away_from_the_photo_is_not_given_the_address(): void
    {
        [$person] = $this->signedIn();
        $this->photo($person);
        $made = $this->callers->withPersonalToken($person, [TokenScope::MoneyRead]);
        $as = $made['headers'];

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as);
        $photo = $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as);

        $this->assertNotSame(200, $photo->getStatusCode(), 'The token does not reach the photo.');
        if ($read->getStatusCode() === 200) {
            $this->assertArrayNotHasKey('photoUrl', (array) $read->json(), 'The record it reaches gives no address of a picture it may not read.');
        }
        $mention = (array) $this->app->make(ResponseWriter::class)->fields(new MailingListMember('someone@example.org', Reference::of($person)), new Caller(CredentialType::PersonalToken, $person->publicId(), $made['session']->publicId(), [TokenScope::MoneyRead]))['person'];
        $this->assertArrayNotHasKey('photoUrl', $mention, 'Nor does a mention of them.');
    }

    public function test_the_field_is_of_the_class_the_photos_purpose_declares(): void
    {
        $declared = new \ReflectionProperty(PersonResource::class, 'photoUrl')->getAttributes(Visibility::class)[0]->newInstance();

        $this->assertSame(PersonPhotos::purpose()->visibility, $declared->class);
    }

    public function test_a_list_costs_the_statements_of_the_photos_a_read_does_however_many_it_holds(): void
    {
        $people = [];
        for ($made = 0; $made < 6; $made++) {
            $people[] = $this->people->person();
        }
        $this->photo($people[1]);
        $this->photo($people[4]);
        $caller = $this->readyCaller();
        $views = $this->app->make(PersonViews::class);

        [$one, $alone] = $this->photoStatementsOf(static fn (): PersonView => $views->of($people[1], $caller));
        [$two] = $this->photoStatementsOf(static fn (): array => $views->many(array_slice($people, 0, 2), $caller));
        [$six, $rows] = $this->photoStatementsOf(static fn (): array => $views->many($people, $caller));

        $this->assertSame([$one, $one], [$two, $six], 'Two and six people cost what one does.');
        $this->assertNotNull($alone->photoUrl);
        $this->assertSame([false, true, false, false, true, false], array_map(static fn (PersonView $view): bool => $view->photoUrl !== null, $rows));
    }

    public function test_a_mention_of_a_person_carries_the_address_left_out_where_the_picture_is_not_given(): void
    {
        $with = $this->people->person();
        $this->photo($with);
        $without = $this->people->person();
        $writer = $this->app->make(ResponseWriter::class);
        $admin = $this->readyCaller();
        [$member] = $this->signedIn();
        $plain = $this->app->make(CallerFixture::class)->caller($member);
        $mention = static fn (Person $person): MailingListMember => new MailingListMember('someone@example.org', Reference::of($person));

        $given = (array) $writer->fields($mention($with), $admin)['person'];
        $this->assertSame(['id', 'etag', 'name', 'photoUrl'], array_keys($given));
        $this->assertStringStartsWith((string) config('app.url').$this->personPath($with, 'photo').'?v=', $given['photoUrl'], 'One with a picture is given its read\'s address.');
        $none = (array) $writer->fields($mention($without), $admin)['person'];
        $this->assertArrayHasKey('photoUrl', $none);
        $this->assertNull($none['photoUrl'], 'One without is given null.');
        $hidden = (array) $writer->fields($mention($with), $plain)['person'];
        $this->assertSame(['id', 'etag', 'name'], array_keys($hidden), 'A caller who does not see the person\'s profile is given the name and no address.');
    }

    /**
     * Whether the person's own read gives this caller the address of a photo: null where the field is not given.
     *
     * @param  Person  $person  The person read.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function hasPhoto(Person $person, array $as): ?bool
    {
        $read = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json();

        return array_key_exists('photoUrl', $read) ? is_string($read['photoUrl']) : null;
    }

    /**
     * An integration key given these permissions, made by a person who holds them, as the headers that
     * present it.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        $maker = $this->people->person();
        $this->grantPermissionsTo($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * An admin who may look people up, as the layer has made them by the time a controller runs.
     */
    private function readyCaller(): Caller
    {
        [$admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView]);

        return $this->app->make(CallerFixture::class)->caller($admin);
    }

    /**
     * How many statements a piece of work ran that read the photos a person gave, with what it gave.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return array{0: int, 1: T}
     */
    private function photoStatementsOf(\Closure $work): array
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, '"person_photos"')) {
                $count++;
            }
        });
        $result = $work();

        return [$count, $result];
    }
}
