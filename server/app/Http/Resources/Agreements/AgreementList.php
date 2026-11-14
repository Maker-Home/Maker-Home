<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

/**
 * One page of the agreements, by their keys (docs/design.md AGR-1, API-5).
 */
final readonly class AgreementList
{
    /**
     * @param  list<Agreement>  $items  The agreements, by their keys.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
