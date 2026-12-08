<?php

declare(strict_types=1);

namespace App\Support\Violations;

/**
 * What an admin writes about a violation (docs/design.md VIO-2, VIO-8): what happened, the words for the person,
 * what follows, and the links. For a change, each is null where it is left as it is; an empty text clears an
 * optional one.
 */
final readonly class ViolationText
{
    /**
     * @param  ?string  $happened  What happened, the admins' words.
     * @param  ?string  $wordsForPerson  The words for the person; empty for none.
     * @param  ?string  $consequence  What follows; empty for none.
     * @param  ?list<string>  $links  The https addresses, in order.
     */
    public function __construct(
        public ?string $happened = null,
        public ?string $wordsForPerson = null,
        public ?string $consequence = null,
        public ?array $links = null,
    ) {}
}
