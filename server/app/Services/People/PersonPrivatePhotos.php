<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Models\People\PersonPrivatePhoto;
use App\Services\Files\StoredFiles;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\People\PrivatePhotoView;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * A person's private photo (docs/design.md MEM-13, MEM-18, SEC-17): the picture taken by the organization in
 * person, kept, replaced and given through the stored files under the purpose {@see PURPOSE}, whose
 * files belong to the person's {@see PersonPrivatePhoto} record and are kept encrypted. It is held to
 * the same types, size, width and height as the photo a person gives ({@see PersonPhotos}), and refused
 * alike. A photo replaced keeps its record and loses its earlier file in the same change. Nothing here
 * removes one but a merge that keeps the other person's ({@see removeRecord()}).
 *
 * Its purpose declares the class `private`: the API layer gives the file only to a caller who sees that
 * class of the person, by the permission to view people, which no household or guardian holds by a
 * relationship, and answers anyone else as not found.
 * The person is given their own by the operation itself ({@see shownDownload()}), and a session's roster
 * gives it to the session's instructors the same way, the registrations part having decided.
 */
final readonly class PersonPrivatePhotos
{
    /** The purpose of the stored files a private photo is kept under. */
    public const string PURPOSE = 'personPrivatePhoto';

    /**
     * @param  \Closure(): StoredFiles  $files  Makes the file store that keeps and gives the picture, when a
     *                                          file is first asked for and never when this is made, so the
     *                                          store reads the storage plugin in use then.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  TakenColumns  $takenColumns  Whether a photo keeps who took it and when yet.
     * @param  ClockInterface  $clock  When a picture is taken.
     * @param  KeyColumns  $keyColumns  Writes who took it: a person, or an integration key.
     * @param  IntegrationKeyService  $keys  The public id of the key that took one.
     * @param  UnmergedPeople  $standing  Holds the person's row as every write of the person does.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private TakenColumns $takenColumns,
        private ClockInterface $clock,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $keys,
        private UnmergedPeople $standing,
    ) {}

    /**
     * The purpose a private photo is kept under, which the part declares once.
     */
    public static function purpose(): FilePurpose
    {
        $given = PersonPhotos::purpose();

        return new FilePurpose(self::PURPOSE, PersonPrivatePhoto::class, $given->types, $given->maxBytes, true, VisibilityClass::Private);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return ($this->files)()->largestBytes(self::PURPOSE);
    }

    /**
     * Keep a picture as a person's private photo, in place of the one they had, under a lock on the
     * person. Who took it and when are written in the same change, a replacement's in place of the one
     * before, once the columns are there ({@see TakenColumns}): a person or an integration key, at most
     * one of the two. Only this writes when a photo was taken.
     *
     * @param  Person  $person  Whose photo it is.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @param  ?ActedBy  $takenBy  Who took it: a person or an integration key; null where nobody calls.
     * @return StoredFile|FileRefused|Refusal As {@see PersonPhotos::put()}, and the not found refusal
     *                                        for a person merged away.
     */
    public function put(Person $person, \SplFileObject $picture, ?ActedBy $takenBy = null): StoredFile|FileRefused|Refusal
    {
        $withTaker = $this->takenColumns->areThere();
        $takers = $withTaker ? $this->keyColumns->columns($takenBy ?? ActedBy::system(), 'person_private_photos', 'taken') : [];
        $takenAt = CarbonImmutable::instance($this->clock->now());
        $measured = new PictureMeasure(PersonPhotos::MAX_BYTES, PersonPhotos::MAX_WIDTH, PersonPhotos::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        return $this->connections->connection()->transaction(function () use ($person, $picture, $takers, $withTaker, $takenAt): StoredFile|FileRefused|Refusal {
            if (! $this->standing->stands($person)) {
                return StandardRefusals::notFound();
            }
            $photo = $this->recordOf($person);
            $made = $photo === null;
            if ($photo === null) {
                $photo = new PersonPrivatePhoto(['person_id' => $person->id, ...($withTaker ? [...$takers, 'taken_at' => $takenAt] : [])]);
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
            if ($withTaker) {
                $photo->fill($takers);
                $photo->taken_at = $takenAt;
            }
            // Touching saves a replacement's taker and moment with its own, as one change.
            $photo->touch();

            return $kept;
        });
    }

    /**
     * Remove a private photo's files and then the record, inside the caller's transaction: for a
     * merge that keeps the other person's, and for nothing else.
     *
     * @param  PersonPrivatePhoto  $photo  The photo.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function removeRecord(PersonPrivatePhoto $photo): void
    {
        ($this->files)()->removeAllOf(self::PURPOSE, $photo);
        $photo->delete();
    }

    /**
     * A person's private photo record, or null where they have none.
     *
     * @param  Person  $person  The person.
     */
    public function recordOf(Person $person): ?PersonPrivatePhoto
    {
        return PersonPrivatePhoto::query()->where('person_id', $person->id)->first();
    }

    /**
     * The file of a person's private photo, or null where they have none.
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
     * A person's private photo as an answer: an attachment that must not be stored, given by the API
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
     * A person's private photo as an answer whose caller has been decided already, the person's own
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
     * When each of some people's private photo was set and by whom, in two statements however many
     * people are asked about: the photos, then the people who took them. Until the columns are there
     * ({@see TakenColumns}), nobody is recorded as having taken one, and it was taken when its record last
     * changed.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, PrivatePhotoView> By the row keys of those who have one.
     */
    public function viewsOf(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $photos = PersonPrivatePhoto::query()->whereIn('person_id', array_values(array_unique($personKeys)))->get()->all();
        $withTaken = $this->takenColumns->areThere();
        $takerKeys = $withTaken ? array_values(array_unique(array_filter(array_map(static fn (PersonPrivatePhoto $photo): ?int => $photo->taken_by_person_id, $photos), static fn (?int $key): bool => $key !== null))) : [];
        $takers = [];
        foreach ($takerKeys === [] ? [] : Person::query()->whereKey($takerKeys)->get() as $taker) {
            $takers[$taker->id] = $taker;
        }
        $keyIds = $withTaken ? $this->keys->referencesOf(array_values(array_map(static fn (PersonPrivatePhoto $photo): ?int => $photo->taken_by_integration_key_id, $photos))) : [];
        $views = [];
        foreach ($photos as $photo) {
            $takerKey = $takerKeys === [] ? null : $photo->taken_by_person_id;
            $takenAt = $withTaken ? $photo->taken_at : $photo->updated_at;
            $keyKey = $withTaken ? $photo->taken_by_integration_key_id : null;
            $views[$photo->person_id] = new PrivatePhotoView($takenAt->toDateTimeImmutable(), $takerKey === null ? null : ($takers[$takerKey] ?? null), $keyKey === null ? null : ($keyIds[$keyKey] ?? null));
        }

        return $views;
    }

    /**
     * When the private photo on record now of each of some people was kept, in one statement: a photo kept in
     * place of another touches its record.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, \DateTimeImmutable> By the row keys of those who have one.
     */
    public function keptAt(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }
        $found = [];
        foreach (PersonPrivatePhoto::query()->whereIn('person_id', array_values(array_unique($personKeys)))->get(['person_id', 'updated_at']) as $photo) {
            $found[(int) $photo->person_id] = $photo->updated_at->toDateTimeImmutable();
        }

        return $found;
    }

    /**
     * Which of some people have a private photo.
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
        foreach (PersonPrivatePhoto::query()->whereIn('person_id', $personKeys)->pluck('person_id') as $key) {
            $found[(int) $key] = true;
        }

        return $found;
    }
}
