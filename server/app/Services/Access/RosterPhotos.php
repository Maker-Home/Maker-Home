<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\People\PersonAges;
use App\Models\Files\StoredFile;
use App\Models\People\PersonPhoto;
use App\Services\Files\StoredFiles;
use App\Services\People\PersonPhotos;
use App\Support\Access\RosterEntry;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The photos the roster of who is in the building shows (docs/design.md HW-10, HW-14, MEM-13): the photo a
 * person gave, for a person known to be 18 or older, named by the id of its file. A person under 18, one
 * with no date of birth on record and one who gave no photo are shown by none, and a Gravatar is not used.
 * A file is given only while it is the photo of a person on the roster now who is shown so; any other file
 * is not found, the same in every case. A replaced photo is a new file, so a file's bytes never change
 * under its id. The photo is given by the roster's own permission, so no class of the person is asked, and
 * the answer is never stored along the way (SEC-62).
 */
final readonly class RosterPhotos
{
    /**
     * @param  BuildingRoster  $roster  Who is on the roster.
     * @param  PersonAges  $ages  Who is known to be an adult.
     * @param  StoredFiles  $files  Gives the file.
     */
    public function __construct(
        private BuildingRoster $roster,
        private PersonAges $ages,
        private StoredFiles $files,
    ) {}

    /**
     * The id of the photo file each of some roster entries is shown by.
     *
     * @param  list<RosterEntry>  $entries  The entries.
     * @return array<int, PublicId> The file's public id, by the person's row key, for those shown by one.
     */
    public function fileIdsOf(array $entries): array
    {
        $adults = [];
        foreach ($entries as $entry) {
            if ($this->ages->isKnownAdult($entry->person)) {
                $adults[] = $entry->person->id;
            }
        }
        if ($adults === []) {
            return [];
        }
        $photos = PersonPhoto::query()->whereIn('person_id', $adults)->pluck('person_id', 'id')->all();
        if ($photos === []) {
            return [];
        }
        $ids = [];
        $files = StoredFile::query()->where('purpose', PersonPhotos::PURPOSE)->whereIn('owner_id', array_keys($photos))->orderBy('id')->get(['owner_id', 'public_id']);
        foreach ($files as $file) {
            $ids[(int) $photos[$file->owner_id]] = $file->publicId();
        }

        return $ids;
    }

    /**
     * A photo file as the roster gives it, at a moment.
     *
     * @param  StoredFile  $file  The file the path names.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the file is not the photo of a
     *                                    person on the roster who is shown by it; `unavailable` when it
     *                                    cannot be given now.
     */
    public function download(StoredFile $file, \DateTimeImmutable $at): StoredFileDownload|Refusal
    {
        $photo = $file->purpose === PersonPhotos::PURPOSE ? PersonPhoto::query()->find($file->owner_id) : null;
        if ($photo === null) {
            return StandardRefusals::notFound();
        }
        $entry = null;
        foreach ($this->roster->at($at) as $onRoster) {
            if ($onRoster->person->id === $photo->person_id) {
                $entry = $onRoster;
                break;
            }
        }
        if ($entry === null || ($this->fileIdsOf([$entry])[$entry->person->id] ?? null)?->value !== $file->public_id) {
            return StandardRefusals::notFound();
        }
        $download = $this->files->download(PersonPhotos::PURPOSE, $photo, $file->public_id, 'photo');

        return $download instanceof Refusal ? $download : new StoredFileDownload($download->file, $download->name);
    }
}
