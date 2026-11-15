<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\FileRefusalReason;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A person's one photo (docs/design.md MEM-13, SEC-17, decision 51 of the plan): kept, replaced, removed
 * and given through the stored files, under the purpose {@see PURPOSE}, whose files belong to the
 * person's {@see PersonPhoto} record and are kept encrypted. The picture's type is decided from its
 * bytes, and its width and height are read from its own header: a picture whose header gives none, or
 * gives more than {@see MAX_WIDTH} by {@see MAX_HEIGHT}, is refused. A picture is not decoded here, so a
 * photo is kept as it was sent, whatever its header records of where and when it was taken. A photo
 * replaced keeps its record and loses its earlier file in the same change; a photo removed loses its file
 * first and then its record, since a record that holds a file is never deleted.
 *
 * A photo is part of its person's profile (MEM-13), so its purpose declares the class `profile`: the API
 * layer gives the file only to a caller who sees that class of the person, the person, a guardian and the
 * roles that see contact details, and answers anyone else as not found, and a key's pull of it is one
 * person exported. The directory gives a photo by its person's own choice instead
 * ({@see shownDownload()}), and asks no class.
 */
final readonly class PersonPhotos
{
    /** The purpose of the stored files a photo is kept under. */
    public const string PURPOSE = 'personPhoto';

    /** The largest picture taken, in bytes. */
    public const int MAX_BYTES = 5_000_000;

    /** The widest picture taken, in pixels, as its header gives it. */
    public const int MAX_WIDTH = 8192;

    /** The tallest picture taken, in pixels, as its header gives it. */
    public const int MAX_HEIGHT = 8192;

    /** The types of picture PHP reads a header of, by the stored type each is. */
    private const array HEADER_TYPES = [\IMAGETYPE_PNG => StoredFileType::Png, \IMAGETYPE_JPEG => StoredFileType::Jpeg, \IMAGETYPE_WEBP => StoredFileType::Webp];

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the picture.
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionInterface $database,
    ) {}

    /**
     * The purpose a photo is kept under, which the part declares once.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, PersonPhoto::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, true, VisibilityClass::Profile);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Keep a picture as a person's photo, in place of the one they had, under a lock on the person.
     *
     * @param  Person  $person  Whose photo it is.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return StoredFile|FileRefused|Refusal The file kept; refused for its type, its size, its width and
     *                                        height, or as empty, and nothing changed; a refusal with code
     *                                        `unavailable` when no storage plugin can take it now, and
     *                                        `notFound` where the person was merged into another while the
     *                                        call waited for the lock (MEM-14), and nothing changed.
     */
    public function put(Person $person, \SplFileObject $picture): StoredFile|FileRefused|Refusal
    {
        $measured = $this->measured($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        return $this->database->transaction(function () use ($person, $picture): StoredFile|FileRefused|Refusal {
            if (! $this->locked($person)) {
                return StandardRefusals::notFound();
            }
            $photo = $this->recordOf($person);
            $made = $photo === null;
            if ($photo === null) {
                $photo = new PersonPhoto(['person_id' => $person->id]);
                $photo->save();
            }
            $earlier = $this->files->of(self::PURPOSE, $photo);
            $kept = $this->files->keep(self::PURPOSE, $photo, $picture);
            if (! $kept instanceof StoredFile) {
                if ($made) {
                    $photo->delete();
                }

                return $kept;
            }
            foreach ($earlier as $file) {
                $this->files->remove(self::PURPOSE, $photo, $file->public_id);
            }
            $photo->touch();

            return $kept;
        });
    }

    /**
     * Remove a person's photo: its file, then its record.
     *
     * @param  Person  $person  Whose photo it is.
     * @return bool Whether there was one to remove; false too where the person was merged into another
     *              while the call waited for the lock (MEM-14).
     */
    public function remove(Person $person): bool
    {
        return $this->database->transaction(function () use ($person): bool {
            if (! $this->locked($person)) {
                return false;
            }
            $photo = $this->recordOf($person);
            if ($photo === null) {
                return false;
            }
            $this->removeRecord($photo);

            return true;
        });
    }

    /**
     * Remove a photo's files and then the record, inside the caller's transaction: for a merge that keeps
     * the other person's photo.
     *
     * @param  PersonPhoto  $photo  The photo.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeRecord(PersonPhoto $photo): void
    {
        $this->files->removeAllOf(self::PURPOSE, $photo);
        $photo->delete();
    }

    /**
     * A person's photo record, or null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function recordOf(Person $person): ?PersonPhoto
    {
        return PersonPhoto::query()->where('person_id', $person->id)->first();
    }

    /**
     * The file of a person's photo, or null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function fileOf(Person $person): ?StoredFile
    {
        $photo = $this->recordOf($person);
        $files = $photo === null ? [] : $this->files->of(self::PURPOSE, $photo);

        return $files === [] ? null : $files[count($files) - 1];
    }

    /**
     * A person's photo as an answer: an attachment that must not be stored.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where they have no photo;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Person $person): StoredFileDownload|Refusal
    {
        $photo = $this->recordOf($person);
        $file = $photo === null ? null : $this->fileOf($person);
        if ($photo === null || $file === null) {
            return StandardRefusals::notFound();
        }

        return $this->files->download(self::PURPOSE, $photo, $file->public_id, 'photo');
    }

    /**
     * A person's photo as the directory gives it, by the person's own choice, which the directory has
     * decided: an attachment that must not be stored, naming no person, so no class of theirs is asked.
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
     * Which of some people have a photo.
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
        foreach (PersonPhoto::query()->whereIn('person_id', $personKeys)->pluck('person_id') as $key) {
            $found[(int) $key] = true;
        }

        return $found;
    }

    /**
     * Lock a person's row, where they are still on file and not merged into another.
     *
     * @param  Person  $person  The person.
     * @return bool Whether they were.
     */
    private function locked(Person $person): bool
    {
        return Person::query()->whereKey($person->id)->whereNull('merged_into_person_id')->lockForUpdate()->first() !== null;
    }

    /**
     * Refuse a picture whose header gives no width and height of a type taken here, or more than the
     * largest taken; null for one that passes, or for one the stored files will refuse anyway, empty or
     * too large. The picture is read from its start and left at its start.
     *
     * @param  \SplFileObject  $picture  The picture.
     */
    private function measured(\SplFileObject $picture): ?FileRefused
    {
        $picture->rewind();
        $bytes = $picture->fread(self::MAX_BYTES + 1);
        $picture->rewind();
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $size = getimagesizefromstring($bytes);
        if ($size === false || ! isset(self::HEADER_TYPES[$size[2]]) || $size[0] < 1 || $size[1] < 1) {
            return new FileRefused(FileRefusalReason::TypeNotTaken, 'That file is not a picture whose width and height can be read. Send a PNG, JPEG or WebP picture.');
        }
        if ($size[0] > self::MAX_WIDTH || $size[1] > self::MAX_HEIGHT) {
            return new FileRefused(FileRefusalReason::TooLarge, 'That picture is larger than taken here: at most '.self::MAX_WIDTH.' by '.self::MAX_HEIGHT.' pixels.');
        }

        return null;
    }
}
