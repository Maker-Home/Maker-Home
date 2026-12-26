<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Contract\StringFormat;
use App\Models\Documents\Document as DocumentRecord;
use App\Support\Contract\Example;
use App\Support\Contract\Format;

/**
 * The terms on which a document must be signed, as the API gives them (CNT-7, AGR-1, AGR-4, MEM-6):
 * what it is required for, from which day it holds a membership at pending until it is signed, whether it holds
 * any now, and how long a signature counts. A document that
 * must be signed is an agreement; one that need not be has no terms.
 */
#[Example(['requiredFor' => ['membership'], 'holdsMembershipsFrom' => '2030-01-01', 'signatureLifetimeDays' => 365, 'holding' => true])]
final readonly class DocumentSigning
{
    /**
     * @param  list<AgreementRequiredFor>  $requiredFor  What it is required for, each once, in the order the values
     *                                                   are listed; empty for nothing. `membership` is given while
     *                                                   `holdsMembershipsFrom` is set.
     * @param  ?string  $holdsMembershipsFrom  The first day, in the organization's time zone, from which a
     *                                         membership whose cover begins is held at pending until this is
     *                                         signed for the person; null where it holds none.
     * @param  ?int  $signatureLifetimeDays  Whole days a signature counts; null where signatures never expire.
     * @param  bool  $holding  Whether it holds memberships now: true where `holdsMembershipsFrom` is set and the
     *                         document is for everyone. A document for a set holds nobody, whatever
     *                         `holdsMembershipsFrom` says, since a membership's hold judges a person as they stand
     *                         before it begins.
     */
    public function __construct(
        public array $requiredFor,
        #[Format(StringFormat::Date)] public ?string $holdsMembershipsFrom,
        public ?int $signatureLifetimeDays,
        public bool $holding,
    ) {}

    /**
     * The answer for a document; null where it need not be signed, as every document is while the migration
     * that keeps signing is pending.
     *
     * @param  DocumentRecord  $document  The document.
     */
    public static function of(DocumentRecord $document): ?self
    {
        return $document->mustBeSigned() ? new self($document->requiredFor(), $document->signing_holds_memberships_from, $document->signing_lifetime_days, $document->signing_holds_memberships_from !== null && $document->audience() === null) : null;
    }
}
