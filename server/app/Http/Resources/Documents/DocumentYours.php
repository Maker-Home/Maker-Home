<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\Contract\Derived;
use App\Support\Contract\Example;

/**
 * What a document is to the caller (CNT-1, CNT-7): which of its acts they may take, one flag for
 * each act's permission, as the permission function answers for this document. Each is false for a retired
 * document, which is changed no more. A document that must be signed is written by whoever manages agreements,
 * and by nobody else; any other, by whoever holds the act's permission, and by a steward of a certification it
 * goes with. It also says whether the caller is in the document's audience (CNT-2), by the audience alone, no
 * permission counted, which the member's list draws by.
 */
#[Example(['mayChange' => true, 'mayPublish' => true, 'mayRetire' => true, 'mayDeleteVersions' => false, 'inAudience' => true])]
final readonly class DocumentYours
{
    /**
     * @param  bool  $mayChange  Whether the caller may change it (`changeDocument`).
     * @param  bool  $mayPublish  Whether the caller may publish a new version of it (`publishDocumentVersion`).
     * @param  bool  $mayRetire  Whether the caller may retire it (`retireDocument`).
     * @param  bool  $mayDeleteVersions  Whether the caller may delete a version of it nobody signed that is not
     *                                   current (`removeDocumentVersion`).
     * @param  bool  $inAudience  Whether the caller is in the document's audience, by the audience alone: true for a
     *                            document for everyone, false for a caller with no person and for a retired document.
     */
    public function __construct(
        #[Derived] public bool $mayChange,
        #[Derived] public bool $mayPublish,
        #[Derived] public bool $mayRetire,
        #[Derived] public bool $mayDeleteVersions,
        #[Derived] public bool $inAudience,
    ) {}
}
