<?php

declare(strict_types=1);

namespace App\Http\Resources\PrintedCodes;

use App\Models\PrintedCodes\PrintedCode as PrintedCodeRecord;
use App\Support\PublicId;

/**
 * A person's printed code, as the API gives it (docs/design.md ACC-4): its label, when it was made and,
 * once revoked, when that was. Never the code itself, which is shown once, when it is made, and kept
 * nowhere.
 */
final readonly class PrintedCode
{
    /**
     * @param  PublicId  $id  The code's id.
     * @param  string  $label  What the admin called it, such as where it is stuck.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $revokedAt  When it stopped working for good; null while it works.
     */
    public function __construct(
        public PublicId $id,
        public string $label,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $revokedAt,
    ) {}

    /**
     * The answer for a code as stored.
     *
     * @param  PrintedCodeRecord  $code  The code.
     */
    public static function of(PrintedCodeRecord $code): self
    {
        return new self($code->publicId(), $code->label, $code->created_at, $code->revoked_at);
    }
}
