<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\Person;
use App\Support\Files\StoredFileDownload;
use App\Support\People\GivenPhoto;
use App\Support\Refusal;

/**
 * A person's two photos as the other parts give them (docs/design.md MEM-13, EVT-11, POR-12): the photo a
 * person gives, which a session's page shows of its instructors, and the photo a roster shows, the
 * private photo or where there is none the one the person gave. The part that asks has decided the
 * caller may be given it, so each file is answered naming no person and no class of theirs is asked.
 */
interface PersonPhotoFiles
{
    /**
     * Which of some people have given a photo.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    public function getGivenPhotoHolders(array $personKeys): array;

    /**
     * The picture each of some people is shown by, the photo they gave or their Gravatar in its place, and
     * when the one on file now was kept: a replaced picture is kept anew.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, GivenPhoto> By the row keys of those who have one.
     */
    public function getGivenPhotos(array $personKeys): array;

    /**
     * The photo a person gave, as an attachment that must not be stored.
     *
     * @param  Person  $person  The person.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where they gave none;
     *                                    `unavailable` when it cannot be given now.
     */
    public function downloadGivenPhoto(Person $person): StoredFileDownload|Refusal;

    /**
     * Which of some people have a photo a roster shows: a private photo or one they gave.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    public function getRosterPhotoHolders(array $personKeys): array;

    /**
     * Which of some people have a private photo.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have.
     */
    public function getPrivatePhotoHolders(array $personKeys): array;

    /**
     * When the private photo on record now of each of some people was kept: a replaced photo is kept anew.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, \DateTimeImmutable> By the row keys of those who have one.
     */
    public function getPrivatePhotosUpdatedAt(array $personKeys): array;

    /**
     * The photo a roster shows of a person, as an attachment that must not be stored: their private
     * photo, or where there is none the one they gave.
     *
     * @param  int  $personKey  The person's row key.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where they have neither, or are
     *                                    not on file; `unavailable` when it cannot be given now.
     */
    public function downloadRosterPhoto(int $personKey): StoredFileDownload|Refusal;
}
