<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A person's photo as it was kept (docs/design.md MEM-13, SEC-17): its type, as its bytes decided it,
 * and its size. The picture itself is read by its own operation, as a file.
 */
final readonly class PersonPhoto implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $personId  Whose photo it is.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  \DateTimeInterface  $keptAt  When it was kept.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public StoredFileType $type,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $sizeBytes,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $keptAt,
    ) {}

    /**
     * The answer for a person's photo.
     *
     * @param  Person  $person  Whose photo it is.
     * @param  StoredFile  $file  Its file.
     */
    public static function of(Person $person, StoredFile $file): self
    {
        return new self($person->publicId(), $file->file_type, $file->size_bytes, $file->created_at);
    }

    /**
     * The person whose photo it is.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
