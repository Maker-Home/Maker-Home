<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\FileAnswer;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PictureData;

/**
 * A person's two pictures as the admin's screens draw them into the page (docs/design.md MEM-13, MEM-18):
 * their photo (readPersonPhoto) and their private photo (readPersonPrivatePhoto), each read only where the
 * record says there is one, and drawn as a `data:` address ({@see PictureData}). The person's page and their
 * Edit read them alike; each decides whether the caller is shown them before asking. A page that reads
 * several things at once asks for each with its other reads ({@see self::askPhoto()},
 * {@see self::askPrivatePhoto()}) and draws it from that call ({@see self::shown()}).
 */
final readonly class PersonPictures
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refused read fit to show.
     */
    public function __construct(
        private ApiPool $pool,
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
        return $this->shown($this->askPhoto($person), 'readPersonPhoto');
    }

    /**
     * The person's private photo: the picture as a `data:` address, false where the record says there is
     * none, or the refusal of its read fit to show.
     *
     * @param  Person  $person  The person, as read.
     */
    public function privatePhoto(Person $person): string|false|ShownRefusal
    {
        return $this->shown($this->askPrivatePhoto($person), 'readPersonPrivatePhoto');
    }

    /**
     * Ask, in the request's pool, for the person's photo where the record says there is one. It sends nothing.
     *
     * @param  Person  $person  The person, as read.
     * @return ?PendingCall<FileAnswer> Null where the record says there is none.
     */
    public function askPhoto(Person $person): ?PendingCall
    {
        return $person->hasPhoto === true ? $this->pool->readPersonPhoto($person->id) : null;
    }

    /**
     * Ask, in the request's pool, for the person's private photo where the record says there is one. It
     * sends nothing.
     *
     * @param  Person  $person  The person, as read.
     * @return ?PendingCall<FileAnswer> Null where the record says there is none.
     */
    public function askPrivatePhoto(Person $person): ?PendingCall
    {
        return $person->privatePhoto !== null ? $this->pool->readPersonPrivatePhoto($person->id) : null;
    }

    /**
     * A picture asked for: as a `data:` address, false where none was asked, or the refusal of its read fit to show.
     *
     * @param  ?PendingCall<FileAnswer>  $asked  The read; null where the record says there is none.
     * @param  string  $operation  The operation, for the log.
     */
    public function shown(?PendingCall $asked, string $operation): string|false|ShownRefusal
    {
        if ($asked === null) {
            return false;
        }
        $photo = $asked->answer();

        return $photo instanceof FileAnswer ? PictureData::of($photo) ?? false : $this->refusals->forPerson($photo, $operation);
    }
}
