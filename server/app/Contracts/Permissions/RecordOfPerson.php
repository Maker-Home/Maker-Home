<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

/**
 * A record that belongs to one person (docs/design.md PRM-15, SEC-10): a membership, a holding of a
 * role, a message sent. The permission function reads the caller's relationship to that person, and
 * the permission's relationships decide whether the caller reaches the record through it. A record
 * that is the person, or a household, needs no such method: the permission function knows both.
 */
interface RecordOfPerson
{
    /**
     * The row key of the person the record belongs to: a key the server keeps, never one that leaves it.
     */
    public function personKey(): int;
}
