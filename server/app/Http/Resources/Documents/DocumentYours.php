<?php

declare(strict_types=1);

namespace App\Http\Resources\Documents;

/**
 * What a document is to the caller (docs/design.md CNT-1, CNT-7): whether they may change it.
 */
final readonly class DocumentYours
{
    /**
     * @param  bool  $mayChange  Whether the caller may change it, as the permission function answers: true where
     *                           they hold the permission to manage documents and it is not retired.
     */
    public function __construct(public bool $mayChange) {}
}
