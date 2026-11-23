<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Requests\People\SetPersonPhotoRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonViews;
use App\Support\Api\Caller;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's photo, in place of the one they had (docs/design.md MEM-13, SEC-17): the person keeps
 * their own, a guardian a child's, and an admin anyone's. Its type is read from its bytes, whatever it is
 * said to be, and it is kept encrypted. It shows in the website directory only where the person chooses so.
 */
final readonly class SetPersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Keeps the photo.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private PersonPhotos $photos,
        private PersonViews $views,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetPersonPhotoRequest  $request  The picture.
     * @param  PersonRecord  $personId  The person the path names.
     * @return Person|Refusal The person, as their read now gives them; A refusal with code `fileRefused` for a picture of a type not taken, too
     *                        large or empty; `requestTooLarge` for a body past what one request may
     *                        carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                        arrived than the call stated.
     */
    public function __invoke(SetPersonPhotoRequest $request, PersonRecord $personId): Person|Refusal
    {
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($personId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : Person::of($this->views->of($personId, Caller::of($request)));
    }
}
