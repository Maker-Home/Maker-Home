<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Requests\Directory\SetPersonOrientationPhotoRequest;
use App\Http\Resources\Directory\PersonPhoto;
use App\Models\People\Person;
use App\Services\People\PersonOrientationPhotos;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's orientation photo, in place of the one they had (docs/design.md MEM-13, MEM-18,
 * SEC-17): the picture an admin takes when bringing the person on at orientation, by a permission that
 * stands apart and that no key or personal token holds. The person does not set or remove their own, and
 * nothing removes one: a wrong one is replaced. Its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted. It is answered as the photo a person gives is.
 */
final readonly class SetPersonOrientationPhoto
{
    /**
     * @param  PersonOrientationPhotos  $photos  Keeps the photo.
     */
    public function __construct(private PersonOrientationPhotos $photos) {}

    /**
     * Keep it.
     *
     * @param  SetPersonOrientationPhotoRequest  $request  The picture.
     * @param  Person  $personId  The person the path names.
     * @return PersonPhoto|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                             large or empty; `requestTooLarge` for a body past what one request may
     *                             carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                             arrived than the call stated.
     */
    public function __invoke(SetPersonOrientationPhotoRequest $request, Person $personId): PersonPhoto|Refusal
    {
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($personId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : PersonPhoto::of($personId, $kept);
    }
}
