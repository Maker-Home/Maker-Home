<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

use App\Support\Contract\Derived;

/**
 * What a document is to the caller (docs/design.md CNT-1, CNT-7): whether they may change it.
 */
final readonly class DocumentYours
{
    /**
     * @param  bool  $mayChange  Whether the caller may change it, as the permission function answers for this
     *                           document: true where they may write it and it is not retired. A document that must
     *                           be signed is written by whoever manages agreements, and by nobody else; any other,
     *                           by whoever manages documents.
     */
    public function __construct(#[Derived] public bool $mayChange) {}
}
