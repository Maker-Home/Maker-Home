<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What keeping a sample picture answers: the file kept.
 */
final readonly class SampleKeptFile
{
    /**
     * @param  string  $fileId  The file's id.
     * @param  string  $type  The type its bytes are.
     * @param  int  $sizeBytes  Its size.
     */
    public function __construct(
        public string $fileId,
        public string $type,
        public int $sizeBytes,
    ) {}
}
