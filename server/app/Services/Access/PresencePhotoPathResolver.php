<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\PathRecordResolver;
use App\Models\Files\StoredFile;
use App\Services\People\PersonPhotos;

/**
 * Resolves `presencePhotoId` in a path (docs/design.md SEC-10, HW-10): a file kept as a person's photo, by
 * its public id. Whether the roster shows it now is the operation's to answer, as not found, the same as an
 * id of no file.
 */
final readonly class PresencePhotoPathResolver implements PathRecordResolver
{
    /**
     * The photo file an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?StoredFile
    {
        return StoredFile::query()->where('purpose', PersonPhotos::PURPOSE)->where('public_id', $value)->first();
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
