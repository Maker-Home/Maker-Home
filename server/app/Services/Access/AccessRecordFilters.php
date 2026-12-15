<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Models\Hardware\Hardware;
use App\Models\People\Person;
use App\Models\Tools\Tool;

/**
 * Which entries of the access record a page keeps (docs/design.md ACC-13, R608): the areas the caller's
 * limits reach, and each filter the caller asked for, every one already found. A filter left null keeps
 * every entry.
 */
final readonly class AccessRecordFilters
{
    /**
     * @param  ?list<int>  $within  Only entries of these areas, by row key, as the caller's limits reach them; null where the caller reaches every entry.
     * @param  ?list<int>  $inAreas  Only entries of these areas, by row key: an area asked for and every area inside it; null for any.
     * @param  ?Person  $person  Only this person's entries; null for anyone.
     * @param  ?Tool  $tool  Only entries made at this tool; null for any.
     * @param  ?Hardware  $hardware  Only entries this piece of hardware asked for; null for any.
     * @param  ?bool  $allowed  Only entries that allowed, or only those that refused; null for both.
     * @param  ?AccessReason  $reason  Only entries refused for this reason; null for any.
     * @param  ?\DateTimeImmutable  $checkedAtFrom  Only entries answered at or after this moment; null for no bound.
     * @param  ?\DateTimeImmutable  $checkedAtBefore  Only entries answered before this moment; null for no bound.
     * @param  ?list<int>  $sessionPasses  Only entries of these session passes, by row key; null for any.
     * @param  ?AccessAction  $action  Only entries made with this action; null for any.
     * @param  ?int  $unlocksOfSession  Beside the entries the other filters keep, the unlock entries naming this session, by its row key; null for none.
     * @param  ?bool  $agreementsNotAsked  Only entries that let in a member the agreements were not asked of (MIG-24), or only the others; null for both.
     */
    public function __construct(
        public ?array $within,
        public ?array $inAreas = null,
        public ?Person $person = null,
        public ?Tool $tool = null,
        public ?Hardware $hardware = null,
        public ?bool $allowed = null,
        public ?AccessReason $reason = null,
        public ?\DateTimeImmutable $checkedAtFrom = null,
        public ?\DateTimeImmutable $checkedAtBefore = null,
        public ?array $sessionPasses = null,
        public ?AccessAction $action = null,
        public ?int $unlocksOfSession = null,
        public ?bool $agreementsNotAsked = null,
    ) {}
}
