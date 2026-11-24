<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\People\Person as PersonAnswer;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Api\Visibility;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\PersonView;
use Database\Fixtures\CallerFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Whether a person has given a photo, in their own answer (docs/design.md MEM-13, API-25, SEC-10):
 * `hasPhoto` is given to exactly those whom readPersonPhoto gives the picture, and says true exactly
 * where it would, so a page asks for a photo only where there is one. Who may see a photo is a
 * permission, so each caller is tried both ways and the two answers are compared. It costs a read one
 * statement, and a list of people one statement however many it holds.
 */
final class PersonHasPhotoTest extends PersonProfileTestCase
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
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        $this->assertTrue($this->hasPhoto($person, $admin));
        $this->assertTrue($this->hasPhoto($minor, $asGuardian));
        $this->assertTrue($this->hasPhoto($person, $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView])));
    }

    public function test_a_caller_who_would_be_refused_the_photo_is_not_told_one_exists(): void
    {
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        $this->photo($adult);
        [, $asPayer] = $this->signedIn(person: $payer);

        $read = $this->callOperation('GET', '/api/v1/people/'.$adult->public_id, headers: $asPayer)->assertStatus(200);

        $this->assertArrayNotHasKey('hasPhoto', (array) $read->json(), 'A payer who is not given the photo is not told whether there is one.');
        $this->callOperation('GET', $this->personPath($adult, 'photo'), headers: $asPayer)->assertStatus(404);
    }

    public function test_has_photo_is_true_exactly_where_read_person_photo_gives_the_picture(): void
    {
        ['adult' => $adult, 'minor' => $minor, 'payer' => $payer] = $this->fixture->family();
        $this->photo($adult);
        $without = $this->people->person();
        $withPhoto = $this->people->person();
        $this->photo($withPhoto);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $key = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $callers = ['the payer' => $asPayer, 'the adult' => $asAdult, 'a person under 18' => $asMinor, 'an admin' => $admin, 'a key' => $key];
        $compared = 0;

        foreach ($callers as $who => $as) {
            foreach ([$adult, $payer, $without, $withPhoto] as $person) {
                $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as);
                $given = $this->callOperation('GET', $this->personPath($person, 'photo'), headers: $as)->getStatusCode() === 200;
                $told = $read->getStatusCode() === 200 && $read->json('hasPhoto') === true;
                $this->assertSame($given, $told, "{$who} reading {$person->display_name}: hasPhoto says what readPersonPhoto answers.");
                $compared += $given ? 1 : 0;
            }
        }
        $this->assertGreaterThanOrEqual(3, $compared, 'Some callers were given a photo, so both answers were tried.');
    }

    public function test_the_field_is_of_the_class_the_photos_purpose_declares(): void
    {
        $declared = new \ReflectionProperty(PersonAnswer::class, 'hasPhoto')->getAttributes(Visibility::class)[0]->newInstance();

        $this->assertSame(PersonPhotos::purpose()->visibility, $declared->class);
    }

    public function test_a_read_costs_one_statement_of_the_photos_and_a_list_one_however_many_it_holds(): void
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

        $this->assertSame([1, 1, 1], [$one, $two, $six]);
        $this->assertTrue($alone->hasPhoto);
        $this->assertSame([false, true, false, false, true, false], array_map(static fn (PersonView $view): bool => $view->hasPhoto, $rows));
    }

    /**
     * Whether the person's own read tells this caller they have a photo: null where the field is not given.
     *
     * @param  Person  $person  The person read.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function hasPhoto(Person $person, array $as): ?bool
    {
        $value = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->json('hasPhoto');

        return is_bool($value) ? $value : null;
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
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, ...$permissions]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Photo key '.$this->unknownId()->value, $permissions, null, null, $maker->publicId()));

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * An admin who may look people up, as the layer has made them by the time a controller runs.
     */
    private function readyCaller(): Caller
    {
        [$admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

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
