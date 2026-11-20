<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\People\Person;
use App\Models\Tools\Tool;

/**
 * Which tool sessions a page keeps (docs/design.md ACC-9, ACC-13): the areas the caller's limits reach,
 * and each filter the caller asked for, every one already found. A filter left null keeps every session.
 */
final readonly class ToolSessionFilters
{
    /**
     * @param  ?list<int>  $within  Only sessions at tools of these areas, by row key, as the caller's limits reach them; null where the caller reaches every session.
     * @param  ?Person  $person  Only this person's sessions; null for anyone.
     * @param  ?Tool  $tool  Only sessions at this tool; null for any.
     * @param  ?bool  $open  Only sessions open at the moment of the read, or only those ended; null for both.
     * @param  ?\DateTimeImmutable  $startedAtFrom  Only sessions started at or after this moment; null for no bound.
     * @param  ?\DateTimeImmutable  $startedAtBefore  Only sessions started before this moment; null for no bound.
     */
    public function __construct(
        public ?array $within,
        public ?Person $person = null,
        public ?Tool $tool = null,
        public ?bool $open = null,
        public ?\DateTimeImmutable $startedAtFrom = null,
        public ?\DateTimeImmutable $startedAtBefore = null,
    ) {}
}
