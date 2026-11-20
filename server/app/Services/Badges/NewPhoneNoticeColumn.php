<?php

declare(strict_types=1);

namespace App\Services\Badges;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `badge_enrollment_uses` keeps whether the notice of a new phone is still
 * owed yet (docs/design.md ACC-26), and keeps the answer once it is yes: a migration is never taken
 * back, so the column stays. Until the migration that adds it has run, a badge's code is claimed as it
 * was before, the notice told at the first accepted code whoever took it, so a server whose code is
 * newer than its database keeps checking badges.
 */
final class NewPhoneNoticeColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('badge_enrollment_uses', 'new_phone_notice_owed');
        }

        return $this->found;
    }
}
