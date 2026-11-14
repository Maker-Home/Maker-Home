<?php

declare(strict_types=1);

namespace App\Http\Resources\Pages;

use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Pages\PageFile as PageFileRecord;
use App\Support\PublicId;

/**
 * A file attached to a page, as the API gives it (docs/design.md CNT-1, CNT-3): the name it was put at,
 * its type as its bytes decided it and its size. Its id is what a page's body names it by, and is the only
 * way to fetch it, through its page, by someone who may see the page.
 */
final readonly class PageFile
{
    /**
     * @param  PublicId  $id  The file's id, which a page's body names it by.
     * @param  string  $name  The name it was put at, unique on its page.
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
     * @param  PageFileRecord  $file  The page file.
     * @param  StoredFile  $stored  The stored file it stands for.
     */
    public static function of(PageFileRecord $file, StoredFile $stored): self
    {
        return new self($file->publicId(), $file->name, $stored->file_type, $stored->size_bytes, $file->updated_at);
    }
}
