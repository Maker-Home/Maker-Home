<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Enums\Contract\StringFormat;
use App\Models\Agreements\Agreement as AgreementRecord;
use App\Models\Agreements\AgreementVersion as AgreementVersionRecord;
use App\Support\Contract\Format;

/**
 * A version of an agreement with its exact text (docs/design.md AGR-1, AGR-2, AGR-3): what a person reads
 * before signing, what a signature of it signed, and whether it requires everyone to sign again. It never
 * changes once published.
 */
final readonly class AgreementVersion
{
    /**
     * @param  string  $agreementKey  The agreement's key.
     * @param  int  $number  Its number, from 1.
     * @param  string  $text  The exact text.
     * @param  \DateTimeInterface  $takesEffectAt  When it took effect.
     * @param  ?string  $signAgainBy  The day by which everyone who signed an earlier version must sign this one. From that day, in the organization's time zone, a signature of an earlier version no longer counts. Null where earlier signatures still count.
     * @param  bool  $current  Whether it is the agreement's current version, the one a person signs now.
     */
    public function __construct(
        public string $agreementKey,
        public int $number,
        public string $text,
        public \DateTimeInterface $takesEffectAt,
        #[Format(StringFormat::Date)] public ?string $signAgainBy,
        public bool $current,
    ) {}

    /**
     * The answer for a version.
     *
     * @param  AgreementRecord  $agreement  Its agreement.
     * @param  AgreementVersionRecord  $version  The version.
     * @param  bool  $current  Whether it is the current one.
     */
    public static function of(AgreementRecord $agreement, AgreementVersionRecord $version, bool $current): self
    {
        return new self($agreement->key, $version->number, $version->text, $version->takes_effect_at, $version->sign_again_by, $current);
    }
}
