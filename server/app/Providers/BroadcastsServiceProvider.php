<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Broadcasts\BroadcastInclude;
use App\Http\Controllers\Api\Broadcasts\ReadBroadcast;
use App\Http\Resources\Broadcasts\Broadcast as BroadcastResource;
use App\Jobs\Broadcasts\SendDueBroadcasts;
use App\Models\Broadcasts\Broadcast;
use App\Models\Broadcasts\BroadcastDestination;
use App\Models\Broadcasts\BroadcastList;
use App\Services\Audit\AuditRecordNames;
use App\Services\Broadcasts\BroadcastAudience;
use App\Services\Broadcasts\BroadcastHandOver;
use App\Services\Broadcasts\BroadcastMailingListsInclude;
use App\Services\Broadcasts\BroadcastPathResolver;
use App\Services\Broadcasts\BroadcastPreviews;
use App\Services\Broadcasts\BroadcastRecipients;
use App\Services\Broadcasts\BroadcastReferenceHolder;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Services\Broadcasts\BroadcastResults;
use App\Services\Broadcasts\BroadcastSending;
use App\Services\Broadcasts\BroadcastSendOrders;
use App\Services\Broadcasts\BroadcastTests;
use App\Services\Broadcasts\BroadcastWords;
use App\Services\Includes\RecordIncludes;
use App\Services\Notifications\MessageOrigins;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Broadcasts\OneClickUrls;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The broadcasts part (MSG-4, MSG-5, MSG-7, MSG-9): an admin's message to mailing lists, by email, by
 * text and to destinations, its preview, its test, its one send and what came of it.
 *
 * The one-click unsubscribe address is the server's own. The run that paces the sends goes each minute,
 * and a person may also schedule it or run it by hand.
 */
final class BroadcastsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once, the one-click unsubscribe address on the server's own.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(OneClickUrls::class, static fn (): OneClickUrls => new OneClickUrls((string) config('app.url')));
        $this->app->singleton(BroadcastResources::class);
        $this->app->singleton(BroadcastMailingListsInclude::class);
        $this->app->singleton(BroadcastAudience::class);
        $this->app->singleton(BroadcastRepository::class);
        $this->app->singleton(BroadcastHandOver::class);
        $this->app->singleton(BroadcastPathResolver::class);
        $this->app->singleton(BroadcastPreviews::class);
        $this->app->singleton(BroadcastRecipients::class);
        $this->app->singleton(BroadcastReferenceHolder::class);
        $this->app->singleton(BroadcastResults::class);
        $this->app->singleton(BroadcastSendOrders::class);
        $this->app->singleton(BroadcastSending::class);
        $this->app->singleton(BroadcastTests::class);
        $this->app->singleton(BroadcastWords::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        // The mailing lists a broadcast goes to, an include of its read (API-25).
        $this->app->make(RecordIncludes::class)->add(BroadcastInclude::MailingLists, fn (): RecordInclude => $this->app->make(BroadcastMailingListsInclude::class));
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(BroadcastDestination::class, BroadcastList::class);
        $this->app->make(AuditRecordNames::class)->add(Broadcast::class);
        // Who each message of a broadcast is from, for the one list of messages (MSG-8).
        $this->app->make(MessageOrigins::class)->addForBroadcasts(fn (): MessageOriginReader => $this->app->make(BroadcastRepository::class));
        $paths = $this->app->make(PathRecords::class);
        $paths->register('broadcastId', fn (): PathRecordResolver => $this->app->make(BroadcastPathResolver::class));
        $paths->registerResource('broadcastId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'broadcastId', Broadcast::class, ReadBroadcast::class, fn (Broadcast $broadcast, Caller $caller): BroadcastResource => $this->app->make(BroadcastResources::class)->one($broadcast, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(BroadcastReferenceHolder::class));

        $this->app->make(SchedulableJobs::class)->register(SendDueBroadcasts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendDueBroadcasts::class)->name(SendDueBroadcasts::key())->everyMinute();
        });
    }
}
