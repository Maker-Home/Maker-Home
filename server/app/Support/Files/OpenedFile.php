<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Files\StoredFileType;

/**
 * A stored file opened through the record it belongs to (docs/design.md SEC-17, CNT-3, HW-15): what its
 * record says of it and its bytes as a stream, decrypted as they are read where it was kept encrypted. The
 * bytes are read once, from the start, even where only those from a byte part way are given; what is
 * read is held to the size and the fingerprint its record holds, so a file changed where it is kept is
 * never taken for the one that was stored. A file kept encrypted has no plain fingerprint on its record:
 * its sealed stream, which tells a part changed, cut short or carrying more, proves it instead.
 */
final readonly class OpenedFile
{
    /** How many bytes are read at a time from a file kept as it is. */
    private const int CHUNK_BYTES = 65536;

    /**
     * @param  string  $fileId  The stored file's id.
     * @param  StoredFileType  $type  Its type.
     * @param  int  $sizeBytes  Its own size.
     * @param  ?string  $sha256  The SHA-256 of its own bytes, in hex; null for a file kept encrypted.
     * @param  \SplFileObject  $kept  What the storage plugin gave back.
     * @param  ?string  $key  Its own key, when it was kept encrypted.
     *
     * @throws \InvalidArgumentException When a file kept as it is has no fingerprint to be held to.
     */
    public function __construct(
        public string $fileId,
        public StoredFileType $type,
        public int $sizeBytes,
        public ?string $sha256,
        private \SplFileObject $kept,
        #[\SensitiveParameter] private ?string $key,
    ) {
        if ($sha256 === null && $key === null) {
            throw new \InvalidArgumentException('A file kept as it is is held to its fingerprint.');
        }
    }

    /**
     * Its bytes, a part at a time, from the start or from a byte inside it. The whole file is read and
     * held to its record from its first byte whatever byte is asked for, so a file read from part way is
     * still proved whole; only the bytes from that one on are given. The last part is given only once the
     * whole file has been found to be the one stored.
     *
     * @param  int  $from  The first byte to give, from 0; the start where none is named.
     * @return \Generator<int, string>
     *
     * @throws StoredFileDamaged When what is kept is not the file stored.
     * @throws \InvalidArgumentException When the byte asked for is not inside the file.
     */
    public function parts(int $from = 0): \Generator
    {
        if ($from < 0 || ($from > 0 && $from >= $this->sizeBytes)) {
            throw new \InvalidArgumentException('The first byte given is inside the file.');
        }
        $digest = hash_init('sha256');
        $size = 0;
        $waiting = null;
        foreach ($this->raw() as $part) {
            hash_update($digest, $part);
            $start = $size;
            $size += strlen($part);
            if ($size > $this->sizeBytes) {
                throw new StoredFileDamaged('The stored file is larger than its record says.');
            }
            if ($size <= $from) {
                continue;
            }
            if ($waiting !== null) {
                yield $waiting;
            }
            $waiting = $start >= $from ? $part : substr($part, $from - $start);
        }
        if ($size !== $this->sizeBytes || ($this->sha256 !== null && hash_final($digest) !== $this->sha256)) {
            throw new StoredFileDamaged('The stored file is not the one its record holds the fingerprint of.');
        }
        if ($waiting !== null) {
            yield $waiting;
        }
    }

    /**
     * Its bytes whole, for a file small enough to hold in memory.
     *
     * @throws StoredFileDamaged When what is kept is not the file stored.
     */
    public function contents(): string
    {
        return implode('', iterator_to_array($this->parts(), false));
    }

    /**
     * The bytes as kept, decrypted where they were kept encrypted.
     *
     * @return \Generator<int, string>
     *
     * @throws StoredFileDamaged When what is kept does not decrypt.
     * @throws \RuntimeException When it cannot be read.
     */
    private function raw(): \Generator
    {
        if ($this->key !== null) {
            yield from EncryptedFileReader::parts($this->kept, $this->key);

            return;
        }
        $this->kept->rewind();
        while (! $this->kept->eof()) {
            $part = $this->kept->fread(self::CHUNK_BYTES);
            if ($part === false) {
                throw new \RuntimeException('The stored file could not be read.');
            }
            if ($part !== '') {
                yield $part;
            }
        }
    }
}
