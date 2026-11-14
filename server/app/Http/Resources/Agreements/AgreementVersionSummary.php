<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Models\Agreements\AgreementVersion as AgreementVersionRecord;

/**
 * A version of an agreement without its text, as a list names it (docs/design.md AGR-1).
 */
final readonly class AgreementVersionSummary
{
    /**
     * @param  int  $number  Its number, from 1.
     * @param  \DateTimeInterface  $takesEffectAt  When it took effect.
     */
    public function __construct(
        public int $number,
        public \DateTimeInterface $takesEffectAt,
    ) {}

    /**
     * The summary of a version.
     *
     * @param  AgreementVersionRecord  $version  The version.
     */
    public static function of(AgreementVersionRecord $version): self
    {
        return new self($version->number, $version->takes_effect_at);
    }
}
