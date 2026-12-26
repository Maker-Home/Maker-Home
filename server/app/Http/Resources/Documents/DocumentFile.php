<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Files\StoredFileType;
use App\Models\Documents\DocumentFile as DocumentFileRecord;
use App\Models\Files\StoredFile;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A file attached to a document, as the API gives it (CNT-1, CNT-3): the name it was put at,
 * its type as its bytes decided it and its size. Its id is what a document's body names it by, and is the only
 * way to fetch it, through its document, by someone who may see the document.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'router-settings.png', 'type' => 'png', 'sizeBytes' => 48213, 'putAt' => '2030-05-04T18:30:00Z'])]
final readonly class DocumentFile
{
    /**
     * @param  PublicId  $id  The file's id, which a document's body names it by.
     * @param  string  $name  The name it was put at, unique on its document.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  \DateTimeInterface  $putAt  When it was last put at its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public StoredFileType $type,
        public int $sizeBytes,
        public \DateTimeInterface $putAt,
    ) {}

    /**
     * The answer for a file.
     *
     * @param  DocumentFileRecord  $file  The document file.
     * @param  StoredFile  $stored  The stored file it stands for.
     */
    public static function of(DocumentFileRecord $file, StoredFile $stored): self
    {
        return new self($file->publicId(), $file->name, $stored->file_type, $stored->size_bytes, $file->updated_at);
    }
}
