<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Models\Files\StoredFile;
use App\Services\Access\RosterPhotos;
use App\Support\Api\ResponseWithheld;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Read the photo of a person on the roster of who is in the building, as the file (docs/design.md HW-10,
 * HW-14, MEM-13, SEC-62): the photo a person known to be 18 or older gave, by the id of its file that the
 * roster carries, under the roster's own permission, so a wall display showing who's here reads it with its
 * own key. A file that is not such a photo of a person on the roster now is not found, the same in every
 * case.
 */
final readonly class ReadPresencePhoto
{
    /**
     * @param  RosterPhotos  $photos  The photos the roster shows.
     * @param  ClockInterface  $clock  The moment it is read at.
     */
    public function __construct(
        private RosterPhotos $photos,
        private ClockInterface $clock,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, marked where the photo is withheld.
     * @param  StoredFile  $presencePhotoId  The file the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the file is not the photo of a
     *                                    person on the roster who is shown by it; `unavailable` when it
     *                                    cannot be given now.
     */
    public function __invoke(Request $request, StoredFile $presencePhotoId): StoredFileDownload|Refusal
    {
        $download = $this->photos->download($presencePhotoId, \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($download instanceof Refusal) {
            ResponseWithheld::mark($request);
        }

        return $download;
    }
}
