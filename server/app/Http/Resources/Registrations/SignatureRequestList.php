<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of a class's signature requests, or of those made for a person (docs/design.md AGR-6, MEM-22), newest first.
 */
final readonly class SignatureRequestList
{
    /**
     * @param  list<SignatureRequest>  $items  The requests.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
