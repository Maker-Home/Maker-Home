<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\Blasts\ReadBlast;
use App\Http\Resources\Blasts\Blast as BlastAnswer;
use App\Jobs\Blasts\SendDueBlasts;
use App\Models\Blasts\Blast;
use App\Services\Blasts\BlastAnswers;
use App\Services\Blasts\BlastPathResolver;
use App\Services\Blasts\BlastReferenceHolder;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Blasts\OneClickAddresses;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The blasts part (docs/design.md MSG-4, MSG-5, MSG-7, D102, D206): an admin's message to mailing lists, by
 * email, by text and to shared places, its preview, its test, its one send and what came of it.
 *
 * It gives the one-click unsubscribe address its server's address; resolves the path parameter `blastId`,
 * and answers a blast as its read gives it for the check of a write's `If-Match`; registers its references to people for a merge; and schedules the run that paces the sends each minute,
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
     * Declare the path parameter and its record's answer, the references and the run.
     */
    public function boot(): void
    {
        $paths = $this->app->make(PathRecords::class);
        $paths->register('blastId', fn (): PathRecordResolver => $this->app->make(BlastPathResolver::class));
        $paths->registerAnswer('blastId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'blastId', Blast::class, ReadBlast::class, fn (Blast $blast, Caller $caller): BlastAnswer => $this->app->make(BlastAnswers::class)->one($blast, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(BlastReferenceHolder::class));

        $this->app->make(SchedulableJobs::class)->register(SendDueBlasts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendDueBlasts::class)->name(SendDueBlasts::key())->everyMinute();
        });
    }
}
