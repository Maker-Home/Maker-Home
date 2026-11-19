<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Directory\SetPersonOrientationPhotoRequest;
use App\Http\Resources\Directory\PersonPhoto;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Services\People\PersonOrientationPhotos;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Keep a person's orientation photo, in place of the one they had (docs/design.md MEM-13, MEM-18,
 * SEC-17): the picture an admin takes when bringing the person on at orientation, by a permission that
 * stands apart. Nobody sets their own, whatever they hold, and an integration key never sets its
 * maker's, since it acts within its maker's authority; nothing removes one: a wrong one is replaced. Its type is read from its bytes, whatever it is said to
 * be, and it is kept encrypted. Who took it is kept with it, a replacement's taker in place of the one
 * before: a person, or the integration key that took it (API-22). Until the migration that keeps the key
 * has run, a key is refused as unavailable. It is answered as the photo a person gives is.
 */
final readonly class SetPersonOrientationPhoto
{
    /**
     * @param  PersonOrientationPhotos  $photos  Keeps the photo.
     * @param  ActedByCaller  $actors  Who takes it: the caller's person, or an integration key.
     * @param  ResponsiblePerson  $responsible  Whether the record is the caller's own, or a key's maker's.
     * @param  KeyColumns  $keyColumns  Whether a photo keeps the key yet.
     */
    public function __construct(
        private PersonOrientationPhotos $photos,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetPersonOrientationPhotoRequest  $request  The picture.
     * @param  Person  $personId  The person the path names.
     * @return PersonPhoto|Refusal A refusal with code `ownRecord` for the caller's own record, or a key's maker's; `fileRefused` for a picture of a type not taken, too
     *                             large or empty; `requestTooLarge` for a body past what one request may
     *                             carry; `unavailable` when no file can be kept now, or when fewer bytes
     *                             arrived than the call stated, or for a key while the update that
     *                             keeps it has not run.
     */
    public function __invoke(SetPersonOrientationPhotoRequest $request, Person $personId): PersonPhoto|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($caller->personId?->equals($personId->publicId()) === true || ($by !== null && $by->isKey() && $this->responsible->is($by, $personId->id))) {
            return new Refusal(RefusalCode::OwnRecord, 'You cannot set your own orientation photo. Another admin does.', 'The path names the caller\'s own record, and nobody sets their own orientation photo (MEM-13).');
        }
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'set orientation photos', ['person_orientation_photos.taken_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $sent = $request->sentFile($this->photos->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->photos->put($personId, $sent, $by);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : PersonPhoto::of($personId, $kept);
    }
}
