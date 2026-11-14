<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a person's photo, as the file (docs/design.md MEM-13, SEC-17, SEC-62): an attachment that nothing
 * along the way may keep. Whoever may see the person's name reads it. A person the caller may not see is
 * not found, and so is a photo that is not there.
 */
final readonly class ReadPersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Gives the photo.
     */
    public function __construct(private PersonPhotos $photos) {}

    /**
     * The photo.
     *
     * @param  Person  $personId  The person the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the person has no photo;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Person $personId): StoredFileDownload|Refusal
    {
        return $this->photos->download($personId);
    }
}
