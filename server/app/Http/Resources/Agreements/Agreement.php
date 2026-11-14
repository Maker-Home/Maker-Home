<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

use App\Enums\Contract\StringFormat;
use App\Models\Agreements\Agreement as AgreementRecord;
use App\Models\Agreements\AgreementVersion as AgreementVersionRecord;
use App\Support\Contract\Format;

/**
 * An agreement, as the API gives it (docs/design.md AGR-1, AGR-3, MEM-6): its key and name, how long a
 * signature counts, from when it holds a membership at pending until it is signed, and its current
 * version. Its text is read by version.
 */
final readonly class Agreement
{
    /**
     * @param  string  $key  Its key, which names it in a path and never changes.
     * @param  string  $name  Its name.
     * @param  ?string  $holdsMembershipsFrom  The first day, in the organization's time zone, from which a
     *                                         membership whose cover begins is held at pending until this is
     *                                         signed for the person; null where it holds none.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null where signatures never run out.
     * @param  AgreementVersionSummary  $currentVersion  The version a person signs now: the newest.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public string $key,
        public string $name,
        #[Format(StringFormat::Date)] public ?string $holdsMembershipsFrom,
        public ?int $signatureLifetimeDays,
        public AgreementVersionSummary $currentVersion,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for an agreement.
     *
     * @param  AgreementRecord  $agreement  The agreement.
     * @param  AgreementVersionRecord  $current  Its current version.
     */
    public static function of(AgreementRecord $agreement, AgreementVersionRecord $current): self
    {
        return new self(
            $agreement->key,
            $agreement->name,
            $agreement->holds_memberships_from,
            $agreement->signature_lifetime_days,
            AgreementVersionSummary::of($current),
            $agreement->created_at,
            $agreement->updated_at,
        );
    }
}
