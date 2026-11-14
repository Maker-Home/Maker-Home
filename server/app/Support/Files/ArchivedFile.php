<?php

declare(strict_types=1);

namespace App\Support\Files;

/**
 * One stored file as a backup holds it (docs/design.md OPS-30, OPS-35): which provider kept it and where,
 * the size and SHA-256 its record held of what is kept, what the backup said of the bytes it read, and the
 * size and SHA-256 of the bytes the backup holds.
 */
final readonly class ArchivedFile
{
    /**
     * @param  int  $providerRecordId  The record of the provider that kept it.
     * @param  string  $location  Where that provider kept it.
     * @param  int  $sizeBytes  The size of what is kept, as its record said.
     * @param  string  $sha256  The SHA-256 of what is kept, in hex, as its record said.
     * @param  string  $status  {@see FileArchiveWriter::WHOLE}, {@see FileArchiveWriter::NOT_AS_RECORDED} or
     *                          {@see FileArchiveWriter::NOT_READ}.
     * @param  int  $heldBytes  The size of the bytes the backup holds.
     * @param  string  $heldSha256  The SHA-256 of the bytes the backup holds, in hex.
     */
    public function __construct(
        public int $providerRecordId,
        public string $location,
        public int $sizeBytes,
        public string $sha256,
        public string $status,
        public int $heldBytes,
        public string $heldSha256,
    ) {}

    /**
     * Whether the backup holds its bytes as its record said them, proven by what was read now.
     */
    public function isWhole(): bool
    {
        return $this->status === FileArchiveWriter::WHOLE && $this->heldBytes === $this->sizeBytes && hash_equals($this->sha256, $this->heldSha256);
    }

    /**
     * The key it is matched to a record by: the provider's record and the location.
     */
    public function key(): string
    {
        return $this->providerRecordId.'/'.$this->location;
    }
}
