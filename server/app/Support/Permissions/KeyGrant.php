<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * What a key holds now and where it holds it (docs/design.md PRM-12, HW-2, HW-11), as the integration keys
 * part reads it for the permission function, which decides what it allows. A key holds its permissions
 * for every record, or, for the key of a piece of hardware of a type that is pointed at an event, at one
 * event: there the permission function holds each permission an instructor of a class holds over it only
 * at the event the piece reaches now and the records under it, and nowhere while it reaches none, and
 * every other permission for every record.
 */
final readonly class KeyGrant
{
    /**
     * @param  list<Permission>  $granted  What the key holds now.
     * @param  bool  $everyRecord  Whether it holds them all for every record; false where those an instructor
     *                             holds are held at one session alone.
     * @param  ?int  $sessionKey  Where it holds them at one session alone, the row key of the session it reaches
     *                            now; null where it reaches none, or holds them for every record.
     */
    private function __construct(
        public array $granted,
        public bool $everyRecord,
        public ?int $sessionKey,
    ) {}

    /**
     * A key that holds its permissions for every record.
     *
     * @param  list<Permission>  $granted  What it holds.
     */
    public static function everyRecord(array $granted): self
    {
        return new self($granted, true, null);
    }

    /**
     * A key that holds what an instructor of a class holds over it only at the event its hardware reaches
     * now, and the rest of its permissions for every record.
     *
     * @param  list<Permission>  $granted  What it holds.
     * @param  ?int  $sessionKey  The row key of the session; null where it reaches none, and holds those an
     *                            instructor holds nowhere.
     */
    public static function atOneSession(array $granted, ?int $sessionKey): self
    {
        return new self($granted, false, $sessionKey);
    }
}
