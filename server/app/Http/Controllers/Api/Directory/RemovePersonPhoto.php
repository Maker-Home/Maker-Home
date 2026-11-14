<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Remove a person's photo (docs/design.md MEM-13): its file and its record, and with them its place in
 * the directory. A person the caller may not see is not found, and so is a photo that is not there.
 */
final readonly class RemovePersonPhoto
{
    /**
     * @param  PersonPhotos  $photos  Removes the photo.
     */
    public function __construct(private PersonPhotos $photos) {}

    /**
     * Remove it.
     *
     * @param  Person  $personId  The person the path names.
     * @return Refusal|null A refusal with code `notFound` where the person has no photo.
     */
    public function __invoke(Person $personId): ?Refusal
    {
        return $this->photos->remove($personId) ? null : StandardRefusals::notFound();
    }
}
