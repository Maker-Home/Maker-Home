<?php

declare(strict_types=1);

namespace Tests\Feature\Directory;

use App\Contracts\People\PersonPhotoFiles;
use App\Models\Files\StoredFile;
use App\Services\People\PersonOrientationPhotos;
use App\Support\Files\FileRefused;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The orientation photo and the reader the other parts take make the file store only when a file is asked
 * for (docs/design.md MEM-13, SEC-17): one made before a storage plugin was put in use keeps a photo with
 * that plugin and gives it back, as a worker that ran before an admin switched one on would.
 */
final class PhotoStoreInUseLaterTest extends MembershipsTestCase
{
    use LocalStorageInTest;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
    }

    public function test_a_storage_plugin_put_in_use_after_the_photo_services_were_made_is_used_by_them(): void
    {
        $orientation = $this->app->make(PersonOrientationPhotos::class);
        $reader = $this->app->make(PersonPhotoFiles::class);
        $person = $this->people->person();
        $this->placeLocalStorage();
        $picture = new \SplTempFileObject;
        $picture->fwrite("\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0).pack('N', crc32('IHDR'.pack('NNCCCCC', 2, 2, 8, 2, 0, 0, 0))).random_bytes(300));
        $picture->rewind();

        $this->assertInstanceOf(StoredFile::class, DB::transaction(static fn (): StoredFile|FileRefused|Refusal => $orientation->put($person, $picture)));
        $this->assertSame([$person->id => true], $reader->rosterHolders([$person->id]));
        $this->assertNotInstanceOf(Refusal::class, $reader->rosterDownload($person->id));
    }
}
