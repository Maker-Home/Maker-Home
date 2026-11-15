<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

/**
 * A page of one person's registrations for events, the oldest first (docs/design.md POR-8).
 */
final readonly class RegistrationList
{
    /**
     * @param  list<Registration>  $items  The registrations, canceled ones included.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
