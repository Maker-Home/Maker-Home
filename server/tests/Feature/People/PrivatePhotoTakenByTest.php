<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Services\Audit\MigrationWindow;
use App\Services\People\PersonPrivatePhotos;
use App\Services\People\TakenColumns;
use App\Support\ActedBy;
use App\Support\Files\FileRefused;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who took a person's private photo, and when, on their record (docs/design.md MEM-13, MEM-22,
 * SEC-10): each set writes the caller as its taker, a replacement in place of the one before; the record's
 * `privatePhoto` says when and by whom, null where there is none, and is given to the person and to an
 * admin who sees what admins record of them, and left out for anyone else; `takenBy` is null where the
 * caller may not see the taker's name. A page of people reads it in a fixed number of statements, a
 * merge moves the taker and leaves when a photo was taken, and while the columns are pending a photo is
 * kept as before, names no taker and was taken when its record last changed.
 */
final class PrivatePhotoTakenByTest extends PersonProfileTestCase
{
    public function test_each_set_names_its_taker_on_the_record_and_a_replacement_names_its_own(): void
    {
        $person = $this->people->withSignIn();
        $none = $this->people->person();
        [$first, $asFirst] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$second, $asSecond] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = $this->personPath($person, 'privatePhoto');

        $this->callOperationWithBody('PUT', $path, self::png(4, 4), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $asFirst))->assertStatus(200);
        $taken = $this->read($person, $asSecond)->assertJsonPath('privatePhoto.takenBy.id', $first->public_id)->json('privatePhoto.takenAt');
        $this->travelTo(CarbonImmutable::now()->addMinute());
        $this->callOperationWithBody('PUT', $path, self::png(5, 5), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $asSecond))->assertStatus(200);
        $again = $this->read($person, $asFirst)->assertJsonPath('privatePhoto.takenBy.id', $second->public_id);

        $this->assertGreaterThan(strtotime((string) $taken), strtotime((string) $again->json('privatePhoto.takenAt')), 'When the picture on record now was taken.');
        $this->assertSame(['takenAt', 'takenBy', 'takenByIntegrationKey'], array_keys((array) $again->json('privatePhoto')));
        [, $asOwn] = $this->signedIn(person: $person);
        $own = $this->read($person, $asOwn);
        $this->assertSame($again->json('privatePhoto.takenAt'), $own->json('privatePhoto.takenAt'), 'The person is given it.');
        $this->assertSame($second->public_id, $own->json('privatePhoto.takenBy.id'), 'The person is told who took it.');
        $this->assertArrayHasKey('privatePhoto', (array) $this->read($none, $asFirst)->json());
        $this->assertNull($this->read($none, $asFirst)->json('privatePhoto'), 'Null where there is none.');
    }

    public function test_it_is_left_out_for_a_payer_another_adult_and_a_guardian(): void
    {
        ['adult' => $adult, 'payer' => $payer] = $this->fixture->family();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $this->kept($adult, null);
        $this->kept($minor, null);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asGuardian] = $this->signedIn(person: $guardian);

        foreach (['the payer' => [$asPayer, $adult], 'a guardian' => [$asGuardian, $minor]] as $who => [$as, $person]) {
            $this->assertArrayNotHasKey('privatePhoto', (array) $this->read($person, $as)->json(), "{$who} is not given it.");
        }
    }

    public function test_a_page_of_people_reads_it_in_the_same_statements_whatever_its_rows(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $few = 'Zq'.$this->unknownId()->value;
        $many = 'Zq'.$this->unknownId()->value;
        foreach ([[$few, 2], [$many, 12]] as [$word, $count]) {
            for ($made = 0; $made < $count; $made++) {
                $this->kept($this->people->person(name: "Sample {$made} {$word}"), $admin);
            }
        }

        $read = fn (string $word): int => $this->statementsOn('person_private_photos', fn (): mixed => $this->callOperation('GET', '/api/v1/people?search='.$word, headers: $as)->assertStatus(200)->assertJsonPath('items.0.privatePhoto.takenBy.id', $admin->public_id));

        $this->assertSame($read($few), $read($many));
    }

    public function test_a_merge_names_the_person_kept_as_the_taker_and_leaves_when_each_photo_was_taken(): void
    {
        $taker = $this->people->person();
        $keptTaker = $this->people->person();
        $person = $this->people->person();
        $photographed = $this->people->person();
        $keptPerson = $this->people->person();
        $this->kept($person, $taker);
        $this->kept($photographed, $taker);
        $photos = $this->app->make(PersonPrivatePhotos::class);
        $before = $photos->viewsOf([$person->id, $photographed->id]);
        $this->travelTo(CarbonImmutable::now()->addHour());

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($keptTaker, $taker));
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($keptPerson, $photographed));

        $after = $photos->viewsOf([$person->id, $keptPerson->id]);
        $this->assertSame($keptTaker->id, $after[$person->id]->takenBy?->id, 'The person kept is the taker.');
        $this->assertEquals($before[$person->id]->takenAt, $after[$person->id]->takenAt, 'A merge of the person who took it leaves when it was taken.');
        $this->assertEquals($before[$photographed->id]->takenAt, $after[$keptPerson->id]->takenAt, 'A merge of the person photographed leaves when it was taken.');
    }

    public function test_while_the_columns_are_pending_a_photo_is_kept_as_before_names_no_taker_and_was_taken_when_it_last_changed(): void
    {
        $person = $this->people->person();
        $taker = $this->people->person();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE person_private_photos DROP COLUMN taken_by_person_id, DROP COLUMN taken_at');
            });
            $this->app->instance(TakenColumns::class, new TakenColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(PersonPrivatePhotos::class);

            $this->kept($person, $taker);

            $views = $this->app->make(PersonPrivatePhotos::class)->viewsOf([$person->id]);
            $this->assertNull($views[$person->id]->takenBy);
            $this->assertEquals($this->stored(PersonPrivatePhoto::class)->where('person_id', $person->id)->sole()->updated_at->toDateTimeImmutable(), $views[$person->id]->takenAt);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A person's record as a caller reads it.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * Keep a private photo for a person through the service.
     *
     * @param  Person  $person  The person.
     * @param  ?Person  $takenBy  Who took it.
     */
    private function kept(Person $person, ?Person $takenBy): void
    {
        $file = new \SplTempFileObject;
        $file->fwrite(self::png(5, 4));
        $file->rewind();
        $this->assertInstanceOf(StoredFile::class, DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonPrivatePhotos::class)->put($person, $file, $takenBy === null ? null : ActedBy::person($takenBy))));
    }

    /**
     * How many statements a call ran that name a table.
     *
     * @param  string  $table  The table.
     * @param  \Closure(): mixed  $call  The call.
     */
    private function statementsOn(string $table, \Closure $call): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use ($table, &$count): void {
            if (str_contains($query->sql, $table)) {
                $count++;
            }
        });
        $call();

        return $count;
    }
}
