<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What taking a sample text answers: the length and the SHA-256 of the text it read, so that a test
 * compares the text without printing it.
 */
final readonly class SampleTextTaken
{
    /**
     * @param  int  $length  The text's length in bytes.
     * @param  string  $sha256  The text's SHA-256, in hexadecimal.
     */
    public function __construct(
        public int $length,
        public string $sha256,
    ) {}
}
