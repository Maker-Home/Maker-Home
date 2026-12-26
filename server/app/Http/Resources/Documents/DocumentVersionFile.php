<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Files\StoredFileType;
use App\Models\Documents\DocumentVersionFile as DocumentVersionFileRecord;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A file a version of a document held, as the API gives it (CNT-4): the name it was put at, its
 * type and its size when the version was made. A version keeps its files whole: the bytes it held are read
 * through the version (readDocumentVersionFile), whatever the document holds now.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'router-settings.png', 'type' => 'png', 'sizeBytes' => 48213])]
final readonly class DocumentVersionFile
{
    /**
     * @param  PublicId  $id  The id the file had on the document, which the version's body names it by.
     * @param  string  $name  The name it was put at.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public StoredFileType $type,
        public int $sizeBytes,
    ) {}

    /**
     * The answer for one file a version held.
     *
     * @param  DocumentVersionFileRecord  $file  The file, as the version keeps it.
     *
     * @throws \LogicException When the id it had on the document is not a public id, which no id stored here is.
     */
    public static function of(DocumentVersionFileRecord $file): self
    {
        $id = PublicId::fromText($file->document_file);

        return new self($id instanceof PublicId ? $id : throw new \LogicException('A stored id is a public id.'), $file->name, $file->file_type, $file->size_bytes);
    }
}
