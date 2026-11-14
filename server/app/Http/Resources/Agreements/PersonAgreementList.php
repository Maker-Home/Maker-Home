<?php

declare(strict_types=1);

namespace App\Http\Resources\Agreements;

/**
 * One page of where a person stands in each agreement, by the agreements' keys (docs/design.md AGR-3,
 * API-5).
 */
final readonly class PersonAgreementList
{
    /**
     * @param  list<PersonAgreement>  $items  One for each agreement, by its key.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
