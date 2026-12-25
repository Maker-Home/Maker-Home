<?php

declare(strict_types=1);

namespace App\Services\Admin\Money;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonPaymentDue;
use App\ApiClient\Refusal;

/**
 * What each instructor is owed and not paid yet, as `listPersonPaymentsDue` answers it, read to its last page
 * (INS-6, PAY-78), so a page that keeps some of it keeps them from the whole list.
 */
final readonly class PaymentsDue
{
    /** The most items a page holds: the largest the API gives. */
    public const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  Reads the pages.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * Every item, by the instructor's name, then the currency; or the refusal of a page.
     *
     * @return list<PersonPaymentDue>|Refusal
     */
    public function every(): array|Refusal
    {
        $items = [];
        $cursor = null;
        do {
            $page = $this->pool->listPersonPaymentsDue(cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $items = [...$items, ...$page->items];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $items;
    }
}
