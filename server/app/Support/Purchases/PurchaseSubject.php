<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseSubjectType;

/**
 * What a purchase buys from (docs/design.md PAY-2): an event or a plan, by its public id, with its name as
 * it is when the purchase is made.
 */
final readonly class PurchaseSubject
{
    /**
     * @param  PurchaseSubjectType  $type  An event or a plan.
     * @param  string  $id  Its public id.
     * @param  string  $name  The event's title or the plan's name.
     *
     * @throws \InvalidArgumentException When the id or the name is blank.
     */
    public function __construct(
        public PurchaseSubjectType $type,
        public string $id,
        public string $name,
    ) {
        if (trim($id) === '' || trim($name) === '') {
            throw new \InvalidArgumentException('What a purchase buys from has an id and a name.');
        }
    }
}
