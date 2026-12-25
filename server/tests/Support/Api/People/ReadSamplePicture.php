<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Models\People\Person;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a person's newest sample picture, as the file itself.
 *
 * A file of the tests, answered as an attachment as any stored file is.
 */
final readonly class ReadSamplePicture
{
    /**
     * @param  StoredFiles  $files  Gives the file.
     */
    public function __construct(private StoredFiles $files) {}

    /**
     * The picture, as an attachment; not found when the person has none.
     *
     * @param  Person  $personId  Whose it is.
     */
    public function __invoke(Person $personId): StoredFileDownload|Refusal
    {
        $kept = $this->files->of(KeepSamplePicture::PURPOSE, $personId);
        $newest = $kept === [] ? null : $kept[count($kept) - 1];

        return $newest === null ? StandardRefusals::notFound() : $this->files->download(KeepSamplePicture::PURPOSE, $personId, $newest->public_id, 'picture of '.$personId->public_id);
    }
}
