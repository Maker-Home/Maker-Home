<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * What a key holds now and where it holds it (docs/design.md PRM-12, HW-2, HW-11), as the integration keys
 * part reads it for the permission function, which decides what it allows. A key holds its permissions
 * for every record, or, for the key of a piece of hardware of a type that is pointed at an event, only at
 * the event the piece reaches now and the records under it, and nowhere while it reaches none.
 */
final readonly class KeyHolding
{
    /**
     * @param  list<Permission>  $held  What the key holds now.
     * @param  bool  $everyRecord  Whether it holds them for every record.
     * @param  ?int  $eventKey  Where it holds them at one event alone, the row key of the event it reaches
     *                          now; null where it reaches none, or holds them for every record.
     */
    private function __construct(
        public array $held,
        public bool $everyRecord,
        public ?int $eventKey,
    ) {}

    /**
     * A key that holds its permissions for every record.
     *
     * @param  list<Permission>  $held  What it holds.
     */
    public static function everyRecord(array $held): self
    {
        return new self($held, true, null);
    }

    /**
     * A key that holds its permissions only at the event its hardware reaches now.
     *
     * @param  list<Permission>  $held  What it holds.
     * @param  ?int  $eventKey  The row key of the event; null where it reaches none, and holds them nowhere.
     */
    public static function atOneEvent(array $held, ?int $eventKey): self
    {
        return new self($held, false, $eventKey);
    }
}
