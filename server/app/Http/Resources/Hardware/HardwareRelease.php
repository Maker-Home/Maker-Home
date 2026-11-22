<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A release, as the API gives it (docs/design.md HW-15): one program for one type of hardware at one
 * version, with its size and SHA-256, who uploaded it and when. One shape for a row of the list and for the
 * answer of an upload. It is never changed: a corrected program is a new release at a new version.
 */
final readonly class HardwareRelease
{
    /**
     * @param  PublicId  $id  The release's id.
     * @param  HardwareType  $type  The type of hardware it is for, a key of x-catalogues.hardwareTypes.
     * @param  string  $version  Its version, exactly as it was uploaded: numbers with dots, such as 0.4.0. Two versions are one where they are equal part by part as numbers, a missing part counting as zero.
     * @param  int  $sizeBytes  The program's size, in bytes.
     * @param  string  $sha256  The SHA-256 of the program, in lower-case hex.
     * @param  \DateTimeInterface  $createdAt  When it was uploaded.
     * @param  ?PersonSummary  $uploadedBy  Who uploaded it; null where an integration key did, they are gone, or the caller may not see their name.
     * @param  bool  $inUse  Whether some piece of hardware of its type that is not retired states that it runs this version now. Derived.
     * @param  ?PublicId  $uploadedByIntegrationKeyId  The integration key that uploaded it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public PublicId $id,
        public HardwareType $type,
        public string $version,
        public int $sizeBytes,
        public string $sha256,
        public \DateTimeInterface $createdAt,
        public ?PersonSummary $uploadedBy,
        #[Derived] public bool $inUse,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $uploadedByIntegrationKeyId = null,
    ) {}
}
