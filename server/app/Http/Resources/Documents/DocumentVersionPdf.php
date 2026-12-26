<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Models\Files\StoredFile;
use App\Support\Contract\Example;

/**
 * The PDF of a version of an agreement given as one, as the API gives it (AGR-1, AGR-2): its size
 * and the SHA-256 of its bytes, read from the file's own record and copied nowhere, so a client knows what it is
 * before it fetches it, and anyone who holds a copy can check it is exactly what was published and signed. The file
 * itself is fetched by readDocumentVersionPdf.
 */
#[Example(['sizeBytes' => 182044, 'sha256' => '9f2c1d7a5b3e8f60a4c2e1b9d7f5a3c18e6b4d2f0a9c7e5b3d1f8a6c4e2b0d9f'])]
final readonly class DocumentVersionPdf
{
    /**
     * @param  int  $sizeBytes  Its size, in bytes.
     * @param  string  $sha256  The SHA-256 of its bytes: 64 lower-case hexadecimal digits.
     */
    public function __construct(
        public int $sizeBytes,
        public string $sha256,
    ) {}

    /**
     * The answer for a version's PDF, from its stored file's record.
     *
     * @param  StoredFile  $file  The PDF's stored file, kept unencrypted with its digest.
     *
     * @throws \LogicException When the record keeps no digest, which a version's PDF, never encrypted, always keeps.
     */
    public static function of(StoredFile $file): self
    {
        return new self($file->size_bytes, $file->sha256 ?? throw new \LogicException('A version\'s PDF is kept with the digest of its bytes.'));
    }
}
