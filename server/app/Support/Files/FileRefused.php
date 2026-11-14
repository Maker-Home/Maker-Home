<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\FileRefusalReason;
use App\Enums\Files\StoredFileType;
use App\Support\Refusal;

/**
 * A file that was not kept, and why (docs/design.md SEC-17, CNT-3): its bytes are of no type its purpose
 * takes, it is too large, or it is empty. Nothing of it was kept anywhere. The operation that took the
 * file answers {@see Refusal()}, with code `fileRefused`.
 */
final readonly class FileRefused
{
    /**
     * @param  FileRefusalReason  $reason  Why.
     * @param  string  $message  Why, in words for the person who sent it.
     */
    public function __construct(
        public FileRefusalReason $reason,
        public string $message,
    ) {}

    /**
     * Refused for its type.
     *
     * @param  FilePurpose  $purpose  What it was sent for.
     */
    public static function typeNotTaken(FilePurpose $purpose): self
    {
        $taken = implode(', ', array_map(static fn (StoredFileType $type): string => $type->extension(), $purpose->types));

        return new self(FileRefusalReason::TypeNotTaken, "That file is not of a type taken here, whatever its name says. Send one of: {$taken}.");
    }

    /**
     * Refused for its size.
     *
     * @param  FilePurpose  $purpose  What it was sent for.
     */
    public static function tooLarge(FilePurpose $purpose): self
    {
        return new self(FileRefusalReason::TooLarge, 'That file is larger than taken here: at most '.self::size($purpose->maxBytes).'.');
    }

    /**
     * Refused as empty.
     */
    public static function empty(): self
    {
        return new self(FileRefusalReason::Empty, 'That file is empty.');
    }

    /**
     * The refusal the operation that took the file answers.
     */
    public function refusal(): Refusal
    {
        return new Refusal(RefusalCode::FileRefused, $this->message, "The file was refused: {$this->reason->value}. Its type is decided from its bytes, not its name.");
    }

    /**
     * A size in words.
     *
     * @param  int  $bytes  The size.
     */
    private static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1 << 20 => round($bytes / (1 << 20), 1).' MB',
            $bytes >= 1 << 10 => round($bytes / (1 << 10), 1).' KB',
            default => $bytes.' bytes',
        };
    }
}
