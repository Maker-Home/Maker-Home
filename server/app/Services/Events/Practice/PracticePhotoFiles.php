<?php

declare(strict_types=1);

namespace App\Services\Events\Practice;

use App\Contracts\People\PersonPhotoFiles;
use App\Models\People\Person;
use App\Support\Files\StoredFileDownload;
use App\Support\People\GivenPhoto;
use App\Support\Refusal;

/**
 * The people's photos as the answer writer reads them beside a mention in an answer of the practice class
 * (docs/design.md EVT-48): a made-up person of the class, whose row key is below one, gave none, and a person on
 * record is read as the people's own files read them. The roster photo of the class's person who has one is
 * served by the practice class itself, never from here.
 */
final readonly class PracticePhotoFiles implements PersonPhotoFiles
{
    /**
     * @param  PersonPhotoFiles  $photos  The people's own photo files.
     */
    public function __construct(private PersonPhotoFiles $photos) {}

    /**
     * Who among some people gave a photo: none of the made-up people.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    #[\Override]
    public function givenHolders(array $personKeys): array
    {
        return $this->photos->givenHolders(self::onRecord($personKeys));
    }

    /**
     * The photos some people gave: none of the made-up people's.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return array<int, GivenPhoto> By the row keys of those who have one.
     */
    #[\Override]
    public function givenPhotos(array $personKeys): array
    {
        return $this->photos->givenPhotos(self::onRecord($personKeys));
    }

    /**
     * The photo a person on record gave.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function givenDownload(Person $person): StoredFileDownload|Refusal
    {
        return $this->photos->givenDownload($person);
    }

    /**
     * Who among some people has a photo a roster shows: none of the made-up people, whose one is the practice class's own.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    #[\Override]
    public function rosterHolders(array $personKeys): array
    {
        return $this->photos->rosterHolders(self::onRecord($personKeys));
    }

    /**
     * Who among some people has a private photo: none of the made-up people.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    #[\Override]
    public function privatePhotoHolders(array $personKeys): array
    {
        return $this->photos->privatePhotoHolders(self::onRecord($personKeys));
    }

    /**
     * When some people's private photos were kept: none of the made-up people's.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return array<int, \DateTimeImmutable> By the row keys of those who have one.
     */
    #[\Override]
    public function privatePhotosKeptAt(array $personKeys): array
    {
        return $this->photos->privatePhotosKeptAt(self::onRecord($personKeys));
    }

    /**
     * The photo a roster shows of a person on record.
     *
     * @param  int  $personKey  The row key.
     */
    #[\Override]
    public function rosterDownload(int $personKey): StoredFileDownload|Refusal
    {
        return $this->photos->rosterDownload($personKey);
    }

    /**
     * The row keys of people on record among some: every key from one.
     *
     * @param  list<int>  $personKeys  The row keys.
     * @return list<int>
     */
    private static function onRecord(array $personKeys): array
    {
        return array_values(array_filter($personKeys, static fn (int $key): bool => $key > 0));
    }
}
