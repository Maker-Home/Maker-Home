<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Listeners\EventListings\CancelListingsOfCanceledEvent;
use App\Listeners\EventListings\ChangeListingsOfChangedEvent;
use App\Listeners\EventListings\PostListingsOfPublishedEvent;
use App\Services\EventListings\EventListingNotices;
use App\Services\EventListings\EventListingReferenceHolder;
use App\Services\EventListings\ListingsToPostQueue;
use App\Services\Integrations\PluginPathResolver;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * Event listings (docs/design.md EVT-13, EVT-38, SLK-5, QUE-3): each published event posted to every place
 * it is posted to, by program where the place allows it, and waiting in a queue for an admin to post by
 * hand where it does not.
 *
 * It resolves the path parameter `publisherId`, a place by its plugin's id; registers its holder of
 * references to people for a merge; declares the three posts of an event to a shared place and the events
 * role's queue of listings to post; and listens for an event published, changed and canceled. Its
 * operations are in `routes/api/eventListings.php`.
 */
final class EventListingsServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter, holder, notices and queue, and listen for the events' hooks.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('publisherId', fn (): PathRecordResolver => $this->app->make(PluginPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventListingReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (EventListingNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::ListingsToPost, 'Listings to post', [QueueKey::ListingsToPost->startingRole()], fn (): QueueReader => $this->app->make(ListingsToPostQueue::class)));
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(PostListingsOfPublishedEvent::HOOK, PostListingsOfPublishedEvent::class);
        $listeners->listen(ChangeListingsOfChangedEvent::HOOK, ChangeListingsOfChangedEvent::class);
        $listeners->listen(CancelListingsOfCanceledEvent::HOOK, CancelListingsOfCanceledEvent::class);
    }
}
