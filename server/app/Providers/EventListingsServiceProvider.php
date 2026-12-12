<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Listeners\EventListings\CancelListingsOfCanceledEvent;
use App\Listeners\EventListings\ChangeListingsOfChangedEvent;
use App\Listeners\EventListings\PostListingsOfPublishedEvent;
use App\Services\EventListings\EventListingChoices;
use App\Services\EventListings\EventListingContent;
use App\Services\EventListings\EventListingDestinations;
use App\Services\EventListings\EventListingNotices;
use App\Services\EventListings\EventListingOptions;
use App\Services\EventListings\EventListingReferenceHolder;
use App\Services\EventListings\EventListingRepository;
use App\Services\EventListings\EventListingResources;
use App\Services\EventListings\EventListingRun;
use App\Services\EventListings\EventPublisherDefaultRepository;
use App\Services\EventListings\EventPublisherDefaultsTable;
use App\Services\EventListings\EventPublisherRecordResource;
use App\Services\EventListings\ListingsToPostTaskList;
use App\Services\Events\EventResources;
use App\Services\Integrations\PluginPathResolver;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Event listings (docs/design.md EVT-13, EVT-38, SLK-5, QUE-3): each published event posted to every place
 * it is posted to, by program where the place allows it, and waiting in a task list for an admin to post by
 * hand where it does not.
 *
 * It keeps one answer of whether the table of the places' defaults is there yet, and hands the events'
 * answers where each event is posted at its first use, since what a listing says is itself built from the
 * events' answers. It resolves the path parameter `publisherId`, a place by its plugin's id; registers its holder of
 * references to people for a merge; declares the three posts of an event to a destination and the events
 * role's task list of listings to post; and listens for an event published, changed and canceled. Its
 * operations are in `routes/api/eventListings.php`.
 */
final class EventListingsServiceProvider extends ServiceProvider
{
    /**
     * Bind the guard of the defaults' table, and break the loop between the events' answers and a listing's.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(EventPublisherDefaultsTable::class);
        $this->app->when(EventResources::class)->needs(EventListingResources::class)->give(static fn (Application $app): EventListingResources => (new \ReflectionClass(EventListingResources::class))
            ->newLazyProxy(static fn (): EventListingResources => $app->make(EventListingResources::class)));
        $this->app->singleton(EventListingResources::class);
        $this->app->singleton(EventListingRepository::class);
        $this->app->singleton(EventListingChoices::class);
        $this->app->singleton(EventListingContent::class);
        $this->app->singleton(EventListingOptions::class);
        $this->app->singleton(EventListingDestinations::class);
        $this->app->singleton(EventListingReferenceHolder::class);
        $this->app->singleton(EventListingRun::class);
        $this->app->singleton(EventPublisherDefaultRepository::class);
        $this->app->singleton(ListingsToPostTaskList::class);
        $this->app->singleton(EventPublisherRecordResource::class);
    }

    /**
     * Declare the part's path parameter and the answer of the place it names, its holder, notices and task list,
     * and listen for the events' hooks.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('publisherId', fn (): PathRecordResolver => $this->app->make(PluginPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(EventPublisherRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(EventPublisherRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventListingReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (EventListingNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::ListingsToPost, 'Listings to post', [TaskListKey::ListingsToPost->startingRole()], fn (): TaskListReader => $this->app->make(ListingsToPostTaskList::class)));
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(PostListingsOfPublishedEvent::HOOK, PostListingsOfPublishedEvent::class);
        $listeners->listen(ChangeListingsOfChangedEvent::HOOK, ChangeListingsOfChangedEvent::class);
        $listeners->listen(CancelListingsOfCanceledEvent::HOOK, CancelListingsOfCanceledEvent::class);
    }
}
