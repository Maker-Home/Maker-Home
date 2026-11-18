<?php

/*
 * Nobody is sent a request to save a payment method (docs/design.md PAY-9), and the two job classes that
 * reminded of a request and told that a method was saved are gone. A job of either class that failed
 * stays in the failed jobs, where trying it again would hand a worker a class that no longer exists: each
 * goes. A failed job of any other class stays. A database with none changes nothing.
 */

declare(strict_types=1);

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;

return new class extends Migration
{
    /** The jobs of a reminder and of the notice of a saved method. */
    private const array JOBS = ['App\\Jobs\\Recovery\\SendMethodRequestReminder', 'App\\Jobs\\Recovery\\SendMethodSavedNotice'];

    /**
     * Delete the failed jobs of the two classes.
     */
    public function up(): void
    {
        // A payload's text is searched and never read as JSON: it may hold an escaped NUL, which PostgreSQL's
        // JSON types refuse.
        app(WorkingStore::class)->write(WorkingTable::FailedJobs, static fn (Builder $jobs): int => $jobs->where(static function (Builder $named): void {
            foreach (self::JOBS as $job) {
                $named->orWhereRaw('position(? IN payload) > 0', ['"displayName":'.json_encode($job, JSON_THROW_ON_ERROR)]);
            }
        })->delete());
    }
};
