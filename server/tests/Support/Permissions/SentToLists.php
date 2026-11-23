<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\LimitedRecord;
use App\Enums\Catalogue\HoldingLimitType;
use App\Support\Permissions\HoldingLimit;

/**
 * A record sent to some mailing lists, as a broadcast is: under some lists' limits only when every list it
 * goes to is one of them.
 */
final readonly class SentToLists implements LimitedRecord
{
    /**
     * @param  list<string>  $listIds  The lists' public ids.
     */
    public function __construct(private array $listIds) {}

    /**
     * Whether every list it goes to is one of the limits'.
     *
     * @param  list<HoldingLimit>  $limits  The limits.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $covered = static fn (string $listId): bool => array_filter($limits, static fn (HoldingLimit $limit): bool => $limit->equals(new HoldingLimit(HoldingLimitType::MailingList, $listId))) !== [];

        return $this->listIds !== [] && array_filter($this->listIds, static fn (string $listId): bool => ! $covered($listId)) === [];
    }
}
