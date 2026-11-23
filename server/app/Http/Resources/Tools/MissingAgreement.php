<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Support\Access\AgreementNotCurrent;
use App\Support\PublicId;

/**
 * An agreement a place requires that the caller is not current in (docs/design.md ACC-30, ACC-2 step 5,
 * ACC-3, P11), so they can see what to sign.
 */
final readonly class MissingAgreement
{
    /**
     * @param  PublicId  $id  The agreement's id.
     * @param  string  $title  Its title at its current version.
     */
    public function __construct(
        public PublicId $id,
        public string $title,
    ) {}

    /**
     * The answer for an agreement not current in.
     *
     * @param  AgreementNotCurrent  $agreement  What the decider found.
     */
    public static function of(AgreementNotCurrent $agreement): self
    {
        return new self($agreement->id, $agreement->title);
    }
}
