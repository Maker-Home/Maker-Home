<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\People\PersonRepository;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Catalogue\Area;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessWords;
use App\Support\Files\FileRefused;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The photos the roster of who is in the building shows: an adult's shown photo, read by a wall display with its
 * own key, and none for a person under 18 (HW-10, HW-14, MEM-13).
 */
final class PresencePhotosTest extends AreasTestCase
{
    use CountsStatements;
    use LocalStorageInTest;

    /** The settings the store is named in. */
    protected SettingFixture $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->make(SettingFixture::class);
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->freezeTime();
        $this->settings->set(AccessSettings::BUILDING_PRESENCE_SECONDS, AccessSettings::DEFAULT_BUILDING_PRESENCE_SECONDS);
        $this->app->make(StoredSettings::class)->refresh();
    }

    public function test_a_wall_display_is_given_an_adults_photo_by_its_id_and_nobody_elses(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $building = $this->area($admin['headers']);
        $adult = $this->inside($building, CarbonImmutable::now()->subYears(30));
        $child = $this->inside($building, CarbonImmutable::now()->subYears(12));
        $unknown = $this->inside($building, null);
        $plain = $this->inside($building, CarbonImmutable::now()->subYears(40));
        $bytes = $this->photo($adult);
        $this->photo($child);
        $this->photo($unknown);
        $headers = $this->withKey($this->screen($admin['headers']));

        $items = [];
        foreach ($this->callOperation('GET', '/api/v1/presences?limit=100', headers: $headers)->assertStatus(200)->json('items') as $item) {
            $items[$item['name']] = $item['photoUrl'];
        }
        $photoUrl = $items[AccessWords::shortName($adult->display_name)];
        $this->assertIsString($photoUrl);
        $this->assertStringStartsWith((string) config('app.url').'/api/v1/presencePhotos/', $photoUrl, 'The address is readPresencePhoto\'s on this server.');
        foreach ([$child, $unknown, $plain] as $person) {
            $this->assertNull($items[AccessWords::shortName($person->display_name)]);
        }
        $response = $this->callOperation('GET', (string) parse_url($photoUrl, PHP_URL_PATH), headers: $headers)->assertStatus(200);
        $this->assertSame($bytes, $response->streamedContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_page_of_four_adults_with_photos_costs_the_statements_of_one(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $building = $this->area($admin['headers']);
        $headers = $this->withKey($this->screen($admin['headers']));
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/presences?areaId='.$building, headers: $headers)->assertStatus(200);
        $this->photo($this->inside($building, CarbonImmutable::now()->subYears(30)));
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $this->photo($this->inside($building, CarbonImmutable::now()->subYears(30 + $more)));
        }

        $this->assertNotContains(null, array_column((array) $page()->assertJsonCount(4, 'items')->json('items'), 'photoUrl'));
        $this->assertSame($one, $this->statementCount($page), 'Four people inside, each with a photo of their own, cost what one does.');
    }

    public function test_a_file_that_is_not_a_shown_photo_on_the_roster_now_is_not_found(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $building = $this->area($admin['headers']);
        $adult = $this->inside($building, CarbonImmutable::now()->subYears(30));
        $child = $this->inside($building, CarbonImmutable::now()->subYears(12));
        $this->photo($adult);
        $replaced = $this->fileOf($adult);
        $this->photo($adult);
        $this->photo($child);
        $headers = $this->withKey($this->screen($admin['headers']));

        foreach (['a replaced photo' => $replaced, "a child's photo" => $this->fileOf($child)] as $case => $fileId) {
            $this->callOperation('GET', '/api/v1/presencePhotos/'.$fileId, headers: $headers)->assertStatus(404);
        }
        $current = $this->fileOf($adult);
        $this->callOperation('GET', '/api/v1/presencePhotos/'.$current, headers: $headers)->assertStatus(200);
        $this->travel(AccessSettings::DEFAULT_BUILDING_PRESENCE_SECONDS + 60)->seconds();
        $this->callOperation('GET', '/api/v1/presencePhotos/'.$current, headers: $headers)->assertStatus(404);
    }

    /**
     * A person, born when given, with an allowed scan at an area a minute ago.
     *
     * @param  string  $areaId  The area.
     * @param  ?CarbonImmutable  $born  Their date of birth; null for none on record.
     */
    private function inside(string $areaId, ?CarbonImmutable $born): Person
    {
        $id = $this->ids->next()->value;
        $person = $this->app->make(PersonRepository::class)->create(new NewPerson('Pat Sample '.$id, $born?->toDateTimeImmutable(), "person-{$id}@example.org"));
        $area = $this->stored(AreaRecord::class)->where('public_id', $areaId)->firstOrFail();
        DB::transaction(static function () use ($person, $area): void {
            (new AccessRecord(['action' => AccessAction::Start, 'person_id' => $person->id, 'credential_type' => AccessCredentialType::Badge, 'allowed' => true, 'reason' => null, 'checked_at' => CarbonImmutable::now()->subMinute(), 'area_id' => $area->id, 'agreements_not_asked' => false]))->save();
        });

        return $person;
    }

    /**
     * Keep a photo the person gives, as a small PNG.
     *
     * @param  Person  $person  The person.
     * @return string Its bytes.
     */
    private function photo(Person $person): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", 2), 2))).$chunk('IEND', '').random_bytes(600);
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $this->assertInstanceOf(StoredFile::class, DB::transaction(fn (): StoredFile|FileRefused|Refusal => $this->app->make(PersonPhotos::class)->put($person, $file)));

        return $bytes;
    }

    /**
     * The id of a person's photo file now.
     *
     * @param  Person  $person  The person.
     */
    private function fileOf(Person $person): string
    {
        return (string) $this->app->make(PersonPhotos::class)->fileOf($person)?->public_id;
    }

    /**
     * A wall display added and set up through the operations, showing who's here: its key.
     *
     * @param  array<string, string>  $as  The admin's headers.
     */
    private function screen(array $as): string
    {
        $added = $this->callOperation('POST', '/api/v1/hardware', ['name' => 'Screen '.$this->ids->next()->value, 'type' => 'wallDisplay'], $as)->assertStatus(201);
        $key = $this->keyFor((string) $added->json('id'));
        $this->callOperationFromRead('PUT', '/api/v1/hardware/'.$added->json('id').'/screen', ['layout' => 'whosHere', 'values' => new \stdClass], $as)->assertStatus(200);

        return $key;
    }
}
