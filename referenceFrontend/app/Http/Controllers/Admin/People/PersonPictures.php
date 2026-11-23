<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Person;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PictureData;

/**
 * A person's two pictures as the admin's screens draw them into the page (docs/design.md MEM-13, MEM-18):
 * their photo (readPersonPhoto) and their private photo (readPersonPrivatePhoto), each read only where the
 * record says there is one, and drawn as a `data:` address ({@see PictureData}). The person's page and their
 * Edit read them alike; each decides whether the caller is shown them before asking.
 */
final readonly class PersonPictures
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  Makes a refused read fit to show.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The person's photo: the picture as a `data:` address, false where the record says there is none, or the
     * refusal of its read fit to show.
     *
     * @param  Person  $person  The person, as read.
     */
    public function photo(Person $person): string|false|ShownRefusal
    {
        if ($person->hasPhoto !== true) {
            return false;
        }
        $photo = $this->api->readPersonPhoto($person->id);

        return $photo instanceof FileAnswer ? PictureData::of($photo) ?? false : $this->refusals->forPerson($photo, 'readPersonPhoto');
    }

    /**
     * The person's private photo: the picture as a `data:` address, false where the record says there is
     * none, or the refusal of its read fit to show.
     *
     * @param  Person  $person  The person, as read.
     */
    public function privatePhoto(Person $person): string|false|ShownRefusal
    {
        if ($person->privatePhoto === null) {
            return false;
        }
        $photo = $this->api->readPersonPrivatePhoto($person->id);

        return $photo instanceof FileAnswer ? PictureData::of($photo) ?? false : $this->refusals->forPerson($photo, 'readPersonPrivatePhoto');
    }
}
