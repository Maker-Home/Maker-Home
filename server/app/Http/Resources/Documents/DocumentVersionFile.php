<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Files\StoredFileType;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A file a version of a document held, as the API gives it (docs/design.md CNT-4): the name it was put at, its
 * type and its size when the version was made, and whether its bytes are still kept. A file's bytes are
 * kept only while the document as it stands holds them: once the file is replaced at its name or taken off,
 * or the document retired, the versions that held it still list it, and say its bytes are not kept.
 */
final readonly class DocumentVersionFile
{
    /**
     * @param  PublicId  $id  The id the file had on the document, which the version's body names it by.
     * @param  string  $name  The name it was put at.
     * @param  StoredFileType  $type  Its type, decided from its bytes.
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  bool  $bytesKept  Whether these bytes are still kept, as the file the document holds now under
     *                           this id: false once it was replaced or removed, when nobody can fetch them.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public StoredFileType $type,
        public int $sizeBytes,
        #[Derived] public bool $bytesKept,
    ) {}
}
