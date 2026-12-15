<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonPhotoFiles;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\People\GivenPhoto;
use App\Support\Refusal;

/**
 * A person's two photos as the other parts give them (docs/design.md MEM-13, EVT-11, POR-12), read from
 * the photo a person gives ({@see PersonPhotos}) and the private photo
 * ({@see PersonPrivatePhotos}). Each is made when a photo is first asked for, never when this reader is
 * made, so a part that takes the reader, such as the sessions' answers, does not make the file store as it is
 * made, and the store is made when a file is asked for, with the storage plugin in use then.
 */
final readonly class PersonPhotoFileReader implements PersonPhotoFiles
{
    /**
     * @param  \Closure(): PersonPhotos  $given  Makes the photo a person gives, when first asked.
     * @param  \Closure(): PersonPrivatePhotos  $privatePhotos  Makes the private photo, when first asked.
     */
    public function __construct(
        private \Closure $given,
        private \Closure $privatePhotos,
    ) {}

    /**
     * Which of some people have given a photo.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true>
     */
    #[\Override]
    public function getGivenPhotoHolders(array $personKeys): array
    {
        return ($this->given)()->holders($personKeys);
    }

    /**
     * The picture each of some people is shown by, and when it was kept.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, GivenPhoto>
     */
    #[\Override]
    public function getGivenPhotos(array $personKeys): array
    {
        return ($this->given)()->given($personKeys);
    }

    /**
     * The photo a person gave.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function downloadGivenPhoto(Person $person): StoredFileDownload|Refusal
    {
        return ($this->given)()->shownDownload($person);
    }

    /**
     * Which of some people have a private photo or one they gave.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true>
     */
    #[\Override]
    public function getRosterPhotoHolders(array $personKeys): array
    {
        return ($this->privatePhotos)()->holders($personKeys) + ($this->given)()->holders($personKeys);
    }

    /**
     * Which of some people have a private photo.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true>
     */
    #[\Override]
    public function getPrivatePhotoHolders(array $personKeys): array
    {
        return ($this->privatePhotos)()->holders($personKeys);
    }

    /**
     * When the private photo of each of some people was kept.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, \DateTimeImmutable>
     */
    #[\Override]
    public function getPrivatePhotosUpdatedAt(array $personKeys): array
    {
        return ($this->privatePhotos)()->keptAt($personKeys);
    }

    /**
     * The private photo, or the one the person gave.
     *
     * @param  int  $personKey  The person's row key.
     */
    #[\Override]
    public function downloadRosterPhoto(int $personKey): StoredFileDownload|Refusal
    {
        $person = Person::query()->whereKey($personKey)->first();
        if ($person === null) {
            return StandardRefusals::notFound();
        }

        $privatePhotos = ($this->privatePhotos)();

        return $privatePhotos->recordOf($person) !== null ? $privatePhotos->shownDownload($person) : ($this->given)()->shownDownload($person);
    }
}
