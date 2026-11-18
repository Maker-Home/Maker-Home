<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether a saved view keeps its order and whether it is shared, and whether a run and
 * a schedule keep their order, yet (docs/design.md REP-3, REP-5), and keeps the answer once it is yes: a
 * migration is never taken back, so the columns stay. Until the migration that adds them has run, a run
 * and a schedule keep no order and are read in their list's own, a view is saved and changed without
 * either, and a view is its maker's alone, as it was before views were shared, so a server whose code
 * is newer than its database keeps running reports and keeping views.
 */
final class ReportOrderColumns
{
    /** Whether the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $schema = $this->database->getSchemaBuilder();
            $this->found = $schema->hasColumn('saved_views', 'shared') && $schema->hasColumn('report_runs', 'sort') && $schema->hasColumn('report_schedules', 'sort');
        }

        return $this->found;
    }
}
