<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPhoto;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\People\GivenPhoto;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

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
 * person exported. The website directory gives a photo by its person's own choice instead
 * ({@see shownDownload()}), and asks no class.
 *
 * Where a person gave no photo, their Gravatar, where one is kept and given ({@see PersonGravatars}), is
 * their picture in its place: who has one, when it was kept and its file are read through here, so every
 * read of a photo gives it. Only a photo the person gave is replaced or removed here.
 */
final readonly class PersonPhotos
{
    /** The purpose of the stored files a photo is kept under. */
    public const string PURPOSE = 'personPhoto';

    /** The largest picture taken, in bytes. */
    public const int MAX_BYTES = 10_000_000;

    /** The widest picture taken, in pixels, as its header gives it. */
    public const int MAX_WIDTH = 8192;

    /** The tallest picture taken, in pixels, as its header gives it. */
    public const int MAX_HEIGHT = 8192;

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the picture.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  StandingPeople  $standing  Holds the person's row as every write of the person does.
     * @param  PersonGravatars  $gravatars  The Gravatar given where no photo was.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
        private StandingPeople $standing,
        private PersonGravatars $gravatars,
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
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_WIDTH, self::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        return $this->connections->connection()->transaction(function () use ($person, $picture): StoredFile|FileRefused|Refusal {
            if (! $this->standing->stands($person)) {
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
        return $this->connections->connection()->transaction(function () use ($person): bool {
            if (! $this->standing->stands($person)) {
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
     * A person's photo as an answer: an attachment that must not be stored. Where they gave none, their
     * Gravatar, where one is given.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where they have no picture;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(Person $person): StoredFileDownload|Refusal
    {
        $photo = $this->recordOf($person);
        $file = $photo === null ? null : $this->fileOf($person);
        if ($photo === null || $file === null) {
            return $this->gravatars->download($person);
        }

        return $this->files->download(self::PURPOSE, $photo, $file->public_id, 'photo');
    }

    /**
     * A person's photo as the website directory gives it, by the person's own choice, or as it is given to their
     * instructor, which the operation has decided: an attachment that must not be stored, naming no person, so no class of theirs is asked.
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
     * Which of some people have a picture: a photo they gave, or a Gravatar given in its place.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have one.
     */
    public function holders(array $personKeys): array
    {
        return array_map(static fn (GivenPhoto $photo): true => true, $this->given($personKeys));
    }

    /**
     * The picture each of some people is shown by: the photo they gave, kept when its record was last
     * touched, which each photo kept in place of another does; else their Gravatar, kept when its picture
     * was. One statement reads both who gave a photo and who has a Gravatar picture on record with their
     * switch on, and only where someone without a photo has one is when its file was kept read, so a page
     * of people none of whom has a Gravatar reads no stored file.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, GivenPhoto> By the row keys of those who have one.
     */
    public function given(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $given = [];
        $rest = [];
        $rows = $this->connections->connection()->table('people as p')
            ->leftJoin('person_photos as pp', 'pp.person_id', '=', 'p.id')
            ->leftJoin('person_gravatars as g', static function (JoinClause $join): void {
                $join->on('g.person_id', '=', 'p.id')->whereNotNull('g.picture_sha256')->where('p.use_gravatar', true);
            })
            ->whereIn('p.id', $personKeys)
            ->where(static function (Builder $any): void {
                $any->whereNotNull('pp.id')->orWhereNotNull('g.id');
            })
            ->get(['p.id', 'pp.updated_at']);
        foreach ($rows as $row) {
            if ($row->updated_at !== null) {
                $given[(int) $row->id] = new GivenPhoto(new \DateTimeImmutable((string) $row->updated_at));
            } else {
                $rest[] = (int) $row->id;
            }
        }
        foreach ($this->gravatars->keptAt($rest) as $key => $keptAt) {
            $given[$key] = new GivenPhoto($keptAt);
        }

        return $given;
    }
}
