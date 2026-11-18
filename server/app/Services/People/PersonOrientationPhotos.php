<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonOrientationPhoto;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A person's orientation photo (docs/design.md MEM-13, MEM-18, SEC-17): the picture an admin takes at
 * orientation, kept, replaced and given through the stored files under the purpose {@see PURPOSE}, whose
 * files belong to the person's {@see PersonOrientationPhoto} record and are kept encrypted. It is held to
 * the same types, size, width and height as the photo a person gives ({@see PersonPhotos}), and refused
 * alike. A photo replaced keeps its record and loses its earlier file in the same change. Nothing here
 * removes one but a merge that keeps the other person's ({@see removeRecord()}).
 *
 * Its purpose declares the class `admin`: the API layer gives the file only to a caller who sees what
 * admins record of the person, which no household or guardian does, and answers anyone else as not found.
 * The person is given their own by the operation itself ({@see shownDownload()}), and a class's roster
 * gives it to the class's instructors the same way, the registrations part having decided.
 */
final readonly class PersonOrientationPhotos
{
    /** The purpose of the stored files an orientation photo is kept under. */
    public const string PURPOSE = 'personOrientationPhoto';

    /**
     * @param  \Closure(): StoredFiles  $files  Makes the file store that keeps and gives the picture, when a
     *                                          file is first asked for and never when this is made, so the
     *                                          store reads the storage plugin in use then.
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionInterface $database,
    ) {}

    /**
     * The purpose an orientation photo is kept under, which the part declares once.
     */
    public static function purpose(): FilePurpose
    {
        $given = PersonPhotos::purpose();

        return new FilePurpose(self::PURPOSE, PersonOrientationPhoto::class, $given->types, $given->maxBytes, true, VisibilityClass::Admin);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return ($this->files)()->largestBytes(self::PURPOSE);
    }

    /**
     * Keep a picture as a person's orientation photo, in place of the one they had, under a lock on the
     * person; or, for a caller who sets one only where there is none, as an instructor at a class's roster
     * does (CERT-15), only for a person who has none.
     *
     * @param  Person  $person  Whose photo it is.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @param  bool  $onlyWhereNone  Whether one the person has already stays, and the picture is refused.
     * @return StoredFile|FileRefused|Refusal As {@see PersonPhotos::put()}, and a refusal with code
     *                                        `orientationPhotoExists` where only a first is set and the
     *                                        person has one.
     */
    public function put(Person $person, \SplFileObject $picture, bool $onlyWhereNone = false): StoredFile|FileRefused|Refusal
    {
        $measured = new PictureMeasure(PersonPhotos::MAX_BYTES, PersonPhotos::MAX_WIDTH, PersonPhotos::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        return $this->database->transaction(function () use ($person, $picture, $onlyWhereNone): StoredFile|FileRefused|Refusal {
            if (Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() === null) {
                return StandardRefusals::notFound();
            }
            $photo = $this->recordOf($person);
            if ($onlyWhereNone && $photo !== null) {
                return new Refusal(RefusalCode::OrientationPhotoExists, 'This person has an orientation photo already. An admin can replace it from their profile.', 'The person has an orientation photo, and the caller sets one only where there is none.');
            }
            $made = $photo === null;
            if ($photo === null) {
                $photo = new PersonOrientationPhoto(['person_id' => $person->id]);
                $photo->save();
            }
            $earlier = ($this->files)()->of(self::PURPOSE, $photo);
            $kept = ($this->files)()->keep(self::PURPOSE, $photo, $picture);
            if (! $kept instanceof StoredFile) {
                if ($made) {
                    $photo->delete();
                }

                return $kept;
            }
            foreach ($earlier as $file) {
                ($this->files)()->remove(self::PURPOSE, $photo, $file->public_id);
            }
            $photo->touch();

            return $kept;
        });
    }

    /**
     * Remove an orientation photo's files and then the record, inside the caller's transaction: for a
     * merge that keeps the other person's, and for nothing else.
     *
     * @param  PersonOrientationPhoto  $photo  The photo.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeRecord(PersonOrientationPhoto $photo): void
    {
        ($this->files)()->removeAllOf(self::PURPOSE, $photo);
        $photo->delete();
    }

    /**
     * A person's orientation photo record, or null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function recordOf(Person $person): ?PersonOrientationPhoto
    {
        return PersonOrientationPhoto::query()->where('person_id', $person->id)->first();
    }

    /**
     * The file of a person's orientation photo, or null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function fileOf(Person $person): ?StoredFile
    {
        $photo = $this->recordOf($person);
        $files = $photo === null ? [] : ($this->files)()->of(self::PURPOSE, $photo);

        return $files === [] ? null : $files[count($files) - 1];
    }

    /**
     * A person's orientation photo as an answer: an attachment that must not be stored, given by the API
     * layer only to a caller who sees the class its purpose declares of the person.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where they have none;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Person $person): StoredFileDownload|Refusal
    {
        $photo = $this->recordOf($person);
        $file = $photo === null ? null : $this->fileOf($person);
        if ($photo === null || $file === null) {
            return StandardRefusals::notFound();
        }

        return ($this->files)()->download(self::PURPOSE, $photo, $file->public_id, 'photo');
    }

    /**
     * A person's orientation photo as an answer whose caller has been decided already, the person's own
     * or a roster's: naming no person, so no class of theirs is asked.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal As {@see download()}.
     */
    public function shownDownload(Person $person): StoredFileDownload|Refusal
    {
        $download = $this->download($person);

        return $download instanceof Refusal ? $download : new StoredFileDownload($download->file, $download->name);
    }

    /**
     * Which of some people have an orientation photo.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have one.
     */
    public function holders(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $found = [];
        foreach (PersonOrientationPhoto::query()->whereIn('person_id', $personKeys)->pluck('person_id') as $key) {
            $found[(int) $key] = true;
        }

        return $found;
    }
}
