<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Enums\Contract\StringFormat;
use App\Models\Agreements\AgreementVersion as AgreementVersionRecord;
use App\Support\Contract\Format;

/**
 * A version of an agreement without its text, as a list names it (docs/design.md AGR-1, AGR-3).
 */
final readonly class AgreementVersionSummary
{
    /**
     * @param  int  $number  Its number, from 1.
     * @param  \DateTimeInterface  $takesEffectAt  When it took effect.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version must sign this one. From that day, in the organization's time zone, a signature of an earlier version no longer counts. Null where earlier signatures still count.
     */
    public function __construct(
        public int $number,
        public \DateTimeInterface $takesEffectAt,
        #[Format(StringFormat::Date)] public ?string $signAgainBy,
    ) {}

    /**
     * The summary of a version.
     *
     * @param  AgreementVersionRecord  $version  The version.
     */
    public static function of(AgreementVersionRecord $version): self
    {
        return new self($version->number, $version->takes_effect_at, $version->sign_again_by);
    }
}
