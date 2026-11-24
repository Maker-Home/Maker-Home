<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\Permissions\HoldingsCache;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\GivenWithin;
use App\Enums\SignIn\SignInFactor;
use App\Models\Certifications\Certification;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PersonPrivatePhotos;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Certifications\CertificationPermissionSet;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The private photo was the orientation photo (docs/design.md MEM-13, OPS-11): the migration renames its
 * table with its constraints, indexes and sequence, rewrites the permission key where a role, a
 * certification and an integration key hold it by name and the purpose of the photos' stored files, and
 * forgets the kept answers of making a person; a role, a certification, a key and a personal token then
 * keep the photo exactly as before; and run a second time it writes nothing. The database is put back as
 * the code before it left it, inside a transaction the test rolls back.
 */
final class PrivatePhotoRenameMigrationTest extends PersonProfileTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_711101_rename_the_orientation_photo_to_the_private_photo.php';

    public function test_the_table_and_every_stored_name_are_renamed_and_each_holder_keeps_the_photo_and_a_second_run_writes_nothing(): void
    {
        [, $role] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$owner] = $this->signedIn([Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $certified = $this->certifiedHolder();
        $key = KeysAlone::make($this->app, $this->people, [Permission::MembersPrivatePhotoEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $pictured = $this->people->withSignIn();
        $this->setPhoto($pictured, $role)->assertStatus(200);
        $file = $this->stored(StoredFile::class)->where('purpose', PersonPrivatePhotos::PURPOSE)->where('owner_id', $this->stored(PersonPrivatePhoto::class)->where('person_id', $pictured->id)->sole()->id)->sole();
        $tag = bin2hex(random_bytes(6));

        DB::beginTransaction();
        try {
            $migration = require base_path(self::MIGRATION);
            $this->app->make(MigrationWindow::class)->during(function () use ($migration, $key, $file, $tag): void {
                $this->asBefore($key, $file);
                foreach (['createPerson', 'addQueueItemNote'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => now()->toDateTimeString()]);
                }
                $migration->up();
            });
            $this->app->make(HoldingsCache::class)->forget();

            $this->assertNotNull(DB::scalar("SELECT to_regclass('person_private_photos')"));
            $this->assertNull(DB::scalar("SELECT to_regclass('person_orientation_photos')"));
            $this->assertNotNull(DB::scalar("SELECT to_regclass('person_private_photos_id_seq')"));
            $this->assertSame([], DB::table('pg_constraint')->whereRaw("conrelid = 'person_private_photos'::regclass")->where('conname', 'like', '%orientation%')->pluck('conname')->all());
            $this->assertSame([], DB::table('pg_indexes')->where('tablename', 'person_private_photos')->where('indexname', 'like', '%orientation%')->pluck('indexname')->all());
            foreach (['role_permissions_apart', 'certification_permissions_apart'] as $table) {
                $this->assertSame(0, DB::table($table)->where('permission', 'members.orientationPhoto.set')->count(), $table);
            }
            $this->assertSame(0, DB::table('integration_keys')->whereRaw('permissions::text LIKE ?', ['%orientationPhoto%'])->count());
            $this->assertSame(PersonPrivatePhotos::PURPOSE, $this->stored(StoredFile::class)->whereKey($file->id)->sole()->purpose);
            $this->assertSame(['addQueueItemNote'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->pluck('operation_id')->all());

            foreach (['a role' => $role, 'a certification' => $certified, 'a key' => KeysAlone::headers($key), 'a personal token' => $token] as $holder => $as) {
                $this->assertSame(200, $this->setPhoto($this->people->withSignIn(), $as)->getStatusCode(), "{$holder} keeps the photo.");
            }
            $this->callOperation('GET', $this->personPath($pictured, 'privatePhoto'), headers: $role)->assertStatus(200);

            $entries = (int) DB::table('audit_entries')->max('id');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
            });
            $this->assertSame($entries, (int) DB::table('audit_entries')->max('id'), 'Run again, it writes nothing.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Put the database back as the code before the migration kept it: the table and its names, the key
     * held by name, and the purpose of the photos' files.
     *
     * @param  MadeKey  $key  The key given the permission by name.
     * @param  StoredFile  $file  A photo's file.
     */
    private function asBefore(MadeKey $key, StoredFile $file): void
    {
        DB::statement('ALTER TABLE person_private_photos RENAME TO person_orientation_photos');
        DB::statement('ALTER SEQUENCE person_private_photos_id_seq RENAME TO person_orientation_photos_id_seq');
        foreach (DB::select("SELECT conname FROM pg_constraint WHERE conrelid = 'person_orientation_photos'::regclass AND conname LIKE '%private_photo%'") as $row) {
            $old = str_replace('private_photo', 'orientation_photo', $row->conname);
            DB::statement("ALTER TABLE person_orientation_photos RENAME CONSTRAINT {$row->conname} TO {$old}");
        }
        foreach (DB::select("SELECT indexname FROM pg_indexes WHERE tablename = 'person_orientation_photos' AND indexname LIKE '%private_photo%'") as $row) {
            $old = str_replace('private_photo', 'orientation_photo', $row->indexname);
            DB::statement("ALTER INDEX {$row->indexname} RENAME TO {$old}");
        }
        foreach (['role_permissions_apart', 'certification_permissions_apart'] as $table) {
            DB::table($table)->where('permission', Permission::MembersPrivatePhotoEdit->value)->update(['permission' => 'members.orientationPhoto.set']);
        }
        DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE id = ?', ['"'.Permission::MembersPrivatePhotoEdit->value.'"', '"members.orientationPhoto.set"', $key->key->id]);
        DB::table('stored_files')->where('id', $file->id)->update(['purpose' => 'personOrientationPhoto']);
    }

    /**
     * A person who holds a certification that carries the photo's permission everywhere, signed in.
     *
     * @return array<string, string> The header that names them.
     */
    private function certifiedHolder(): array
    {
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Photo taker '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], null, null, true));
        $this->assertInstanceOf(Certification::class, $certification);
        // Held before it carries anything, since a certification that carries permissions is granted by hand alone.
        $person = $this->people->withSignIn();
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $certification, $this->app->make(MembershipDays::class)->today()));
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = $area === PermissionArea::Members ? Level::View : Level::None;
        }
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationPermissions::class)->set($certification, new CertificationPermissionSet(new AreaLevels($levels), [Permission::MembersPrivatePhotoEdit], GivenWithin::Everywhere), ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }

    /**
     * Set a person's private photo.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function setPhoto(Person $person, array $as): TestResponse
    {
        return $this->callOperationWithBody('PUT', $this->personPath($person, 'privatePhoto'), self::png(4, 4), 'image/png', $this->withTagOf('/api/v1/people/'.$person->public_id, $as));
    }
}
