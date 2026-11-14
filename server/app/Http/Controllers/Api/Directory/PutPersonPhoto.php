<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Requests\Directory\PutPersonPhotoRequest;
use App\Http\Resources\Directory\PersonPhoto;
use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's photo, in place of the one they had (docs/design.md MEM-13, SEC-17): the person keeps
 * their own, a guardian a child's, and an admin anyone's. Its type is read from its bytes, whatever it is
 * said to be, and it is kept encrypted. It shows in the directory only where the person chooses so.
 */
final readonly class PutPersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Keeps the photo.
     */
    public function __construct(private PersonPhotos $photos) {}

    /**
     * Keep it.
     *
     * @param  PutPersonPhotoRequest  $request  The picture.
     * @param  Person  $personId  The person the path names.
     * @return PersonPhoto|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                             large or empty; `requestTooLarge` for a body past what one request may
     *                             carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                             arrived than the call stated.
     */
    public function __invoke(PutPersonPhotoRequest $request, Person $personId): PersonPhoto|Refusal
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
