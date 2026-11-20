<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether an invitation keeps the membership of their own that a person's accept ended yet
 * (docs/design.md MEM-2; docs/codingStandards.md, Code survives a pending migration), by asking for
 * `membership_invitations.ended_membership_id`, and keeps the answer once it is yes: a migration is never taken
 * back, so the column stays. Until the migration has run, a
 * person who pays for a membership of their own is refused the place as before and is shown no membership of
 * their own to end, so a server whose code is newer than its database keeps answering invitations.
 */
final class EndedMembershipColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the column is there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasColumn('membership_invitations', 'ended_membership_id');
        }

        return $this->found;
    }
}
