<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Directory\SetPersonOrientationPhotoRequest;
use App\Http\Resources\Directory\PersonPhoto;
use App\Models\People\Person;
use App\Services\People\CallingPerson;
use App\Services\People\PersonOrientationPhotos;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's orientation photo, in place of the one they had (docs/design.md MEM-13, MEM-18,
 * SEC-17): the picture an admin takes when bringing the person on at orientation, by a permission that
 * stands apart and that no key or personal token holds. Nobody sets their own, whatever they hold, and
 * nothing removes one: a wrong one is replaced. Its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted. Who took it is kept with it, a replacement's taker in place of the one
 * before. It is answered as the photo a person gives is.
 */
final readonly class SetPersonOrientationPhoto
{
    /**
     * @param  PersonOrientationPhotos  $photos  Keeps the photo.
     * @param  CallingPerson  $calling  Who takes it.
     */
    public function __construct(
        private PersonOrientationPhotos $photos,
        private CallingPerson $calling,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetPersonOrientationPhotoRequest  $request  The picture.
     * @param  Person  $personId  The person the path names.
     * @return PersonPhoto|Refusal A refusal with code `ownRecord` for the caller's own record; `fileRefused` for a picture of a type not taken, too
     *                             large or empty; `requestTooLarge` for a body past what one request may
     *                             carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                             arrived than the call stated.
     */
    public function __invoke(SetPersonOrientationPhotoRequest $request, Person $personId): PersonPhoto|Refusal
    {
        if (Caller::of($request)->personId?->equals($personId->publicId()) === true) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot set your own orientation photo. Another admin does.', 'The path names the caller\'s own record, and nobody sets their own orientation photo (MEM-13).');
        }
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($personId, $sent, $this->calling->find($request));
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : PersonPhoto::of($personId, $kept);
    }
}
