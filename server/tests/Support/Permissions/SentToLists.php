<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\LimitedRecord;
use App\Enums\Catalogue\HoldingLimitKind;
use App\Support\Permissions\HoldingLimit;

/**
 * A record sent to some mailing lists, as a blast is: under a list's limit only when every list it goes
 * to is that list.
 */
final readonly class SentToLists implements LimitedRecord
{
    /**
     * @param  list<string>  $listIds  The lists' public ids.
     */
    public function __construct(private array $listIds) {}

    /**
     * Whether every list it goes to is the limit's.
     *
     * @param  HoldingLimit  $limit  The limit.
     */
    #[\Override]
    public function isUnderLimit(HoldingLimit $limit): bool
    {
        return $this->listIds !== [] && array_filter($this->listIds, static fn (string $listId): bool => ! $limit->equals(new HoldingLimit(HoldingLimitKind::MailingList, $listId))) === [];
    }
}
