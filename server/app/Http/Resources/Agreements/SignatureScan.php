<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * The scan of an agreement signed on paper, as it was kept (docs/design.md AGR-7, SEC-17): its type, as
 * its bytes decided it, and its size. It belongs to the person the signature is for, and is given whole to
 * a caller who may see that person's name. The scan itself is read by its own operation, as a file.
 */
final readonly class SignatureScan implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $agreementSignatureId  The signature it is the scan of.
     * @param  PublicId  $personId  Whom the signature is for.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  \DateTimeInterface  $keptAt  When it was kept.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $agreementSignatureId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $personId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public StoredFileType $type,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public int $sizeBytes,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $keptAt,
    ) {}

    /**
     * The answer for a signature's scan.
     *
     * @param  PublicId  $signatureId  The signature's id.
     * @param  PublicId  $personId  Whom the signature is for.
     * @param  StoredFile  $file  The scan's file.
     */
    public static function of(PublicId $signatureId, PublicId $personId, StoredFile $file): self
    {
        return new self($signatureId, $personId, $file->file_type, $file->size_bytes, $file->created_at);
    }

    /**
     * The person the signature is for.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->personId;
    }
}
