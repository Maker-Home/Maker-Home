<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Support\Refusal;

/**
 * Starting a purchase of an item was refused after an earlier purchase was let go (docs/design.md POR-20,
 * SEC-13): thrown inside the start's own transaction so letting the earlier one go is undone with the rest,
 * and caught by the items part, which answers the refusal. It never leaves that part.
 */
final class ItemPurchaseRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
