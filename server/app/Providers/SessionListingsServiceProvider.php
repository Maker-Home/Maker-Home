<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Listeners\SessionListings\CancelListingsOfCanceledSession;
use App\Listeners\SessionListings\ChangeListingsOfChangedSession;
use App\Listeners\SessionListings\PostListingsOfPublishedSession;
use App\Models\SessionListings\SessionListing;
use App\Models\SessionListings\SessionPublisherDefault;
use App\Services\Audit\AuditRecordNames;
use App\Services\Integrations\PluginPathResolver;
use App\Services\SessionListings\ListingsToPostTaskList;
use App\Services\SessionListings\SessionListingChoices;
use App\Services\SessionListings\SessionListingContent;
use App\Services\SessionListings\SessionListingDestinations;
use App\Services\SessionListings\SessionListingNotices;
use App\Services\SessionListings\SessionListingOptions;
use App\Services\SessionListings\SessionListingReferenceHolder;
use App\Services\SessionListings\SessionListingRepository;
use App\Services\SessionListings\SessionListingResources;
use App\Services\SessionListings\SessionListingRun;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Services\SessionListings\SessionPublisherDefaultsTable;
use App\Services\SessionListings\SessionPublisherRecordResource;
use App\Services\Sessions\SessionResources;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Session listings (docs/design.md EVT-13, EVT-38, SLK-5, QUE-3): each published session posted to every place
 * it is posted to, by program where the place allows it, and waiting in a task list for an admin to post by
 * hand where it does not.
 *
 * It keeps one answer of whether the table of the places' defaults is there yet, and hands the sessions'
 * answers where each session is posted at its first use, since what a listing says is itself built from the
 * sessions' answers. It resolves the path parameter `publisherId`, a place by its plugin's id; registers its holder of
 * references to people for a merge; declares the three posts of a session to a destination and the sessions
 * role's task list of listings to post; and listens for a session published, changed and canceled. Its
 * operations are in `routes/api/sessionListings.php`.
 */
final class SessionListingsServiceProvider extends ServiceProvider
{
    /**
     * Bind the guard of the defaults' table, and break the loop between the sessions' answers and a listing's.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SessionPublisherDefaultsTable::class);
        $this->app->when(SessionResources::class)->needs(SessionListingResources::class)->give(static fn (Application $app): SessionListingResources => (new \ReflectionClass(SessionListingResources::class))
            ->newLazyProxy(static fn (): SessionListingResources => $app->make(SessionListingResources::class)));
        $this->app->singleton(SessionListingResources::class);
        $this->app->singleton(SessionListingRepository::class);
        $this->app->singleton(SessionListingChoices::class);
        $this->app->singleton(SessionListingContent::class);
        $this->app->singleton(SessionListingOptions::class);
        $this->app->singleton(SessionListingDestinations::class);
        $this->app->singleton(SessionListingReferenceHolder::class);
        $this->app->singleton(SessionListingRun::class);
        $this->app->singleton(SessionPublisherDefaultRepository::class);
        $this->app->singleton(ListingsToPostTaskList::class);
        $this->app->singleton(SessionPublisherRecordResource::class);
    }

    /**
     * Declare the part's path parameter and the answer of the place it names, its holder, notices and task list,
     * and listen for the sessions' hooks.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(SessionListing::class, SessionPublisherDefault::class);
        $this->app->make(PathRecords::class)->register('publisherId', fn (): PathRecordResolver => $this->app->make(PluginPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(SessionPublisherRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(SessionPublisherRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SessionListingReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (SessionListingNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::ListingsToPost, 'Listings to post', [TaskListKey::ListingsToPost->startingRole()], fn (): TaskListReader => $this->app->make(ListingsToPostTaskList::class)));
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(PostListingsOfPublishedSession::HOOK, PostListingsOfPublishedSession::class);
        $listeners->listen(ChangeListingsOfChangedSession::HOOK, ChangeListingsOfChangedSession::class);
        $listeners->listen(CancelListingsOfCanceledSession::HOOK, CancelListingsOfCanceledSession::class);
    }
}
