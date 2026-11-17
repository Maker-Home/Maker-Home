<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Jobs\Blasts\SendDueBlasts;
use App\Services\Blasts\BlastPathResolver;
use App\Services\Blasts\BlastReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\Blasts\OneClickAddresses;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The blasts part (docs/design.md MSG-4, MSG-5, MSG-7, D102, D206): an admin's message to mailing lists, by
 * email, by text and to shared places, its preview, its test, its one send and what came of it.
 *
 * It gives the one-click unsubscribe address its server's address; resolves the path parameter `blastId`;
 * registers its references to people for a merge; and schedules the run that paces the sends each minute,
 * which a person may also schedule or run by hand. Its operations are in `routes/api/blasts.php`.
 */
final class BlastsServiceProvider extends ServiceProvider
{
    /**
     * Bind the one-click unsubscribe address.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(OneClickAddresses::class, static fn (): OneClickAddresses => new OneClickAddresses((string) config('app.url')));
    }

    /**
     * Declare the path parameter, the references and the run.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('blastId', fn (): PathRecordResolver => $this->app->make(BlastPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(BlastReferenceHolder::class));

        $this->app->make(SchedulableJobs::class)->register(SendDueBlasts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendDueBlasts::class)->name(SendDueBlasts::key())->everyMinute();
        });
    }
}
