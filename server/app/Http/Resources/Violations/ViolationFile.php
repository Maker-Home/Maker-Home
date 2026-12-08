<?php

declare(strict_types=1);

namespace App\Http\Resources\Violations;

use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Support\PublicId;

/**
 * A file kept as evidence of a violation, as the API gives it (docs/design.md VIO-2): a picture or a PDF, kept
 * encrypted, read at its own address by a caller who reads the violation.
 */
final readonly class ViolationFile
{
    /**
     * @param  PublicId  $id  The file's id.
     * @param  StoredFileType  $type  Its type, as read from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     */
    public function __construct(
        public PublicId $id,
        public StoredFileType $type,
        public int $sizeBytes,
        public \DateTimeInterface $createdAt,
    ) {}

    /**
     * The answer for a file.
     *
     * @param  StoredFile  $file  The file.
     */
    public static function of(StoredFile $file): self
    {
        return new self($file->publicId(), $file->file_type, $file->size_bytes, $file->created_at);
    }
}
