<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\ClassRequests\ListPersonClassRequests;
use App\Http\Resources\ClassRequests\ClassRequest as ClassRequestResource;
use App\Listeners\ClassRequests\ReopenClassRequestsOfCanceledClass;
use App\Listeners\ClassRequests\TellClassRequestsOfPublishedClass;
use App\Models\ClassRequests\ClassRequest;
use App\Services\ClassRequests\ClassRequestAuthorization;
use App\Services\ClassRequests\ClassRequestMessageNotices;
use App\Services\ClassRequests\ClassRequestMessageResources;
use App\Services\ClassRequests\ClassRequestMessages;
use App\Services\ClassRequests\ClassRequestNotices;
use App\Services\ClassRequests\ClassRequestPathResolver;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\ClassRequests\ClassRequestReferenceHolder;
use App\Services\ClassRequests\ClassRequestResources;
use App\Services\ClassRequests\ClassRequests;
use App\Services\ClassRequests\ClassRequestStewards;
use App\Services\ClassRequests\ClassSuggestionReceivers;
use App\Services\ClassRequests\CourseAsks;
use App\Services\ClassRequests\LastClasses;
use App\Services\ClassRequests\NextClasses;
use App\Services\Notifications\MessageOrigins;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\ClassRequests\ClassRequestSettings;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * Class requests (docs/design.md EVT-17): a person's ask for a course to be scheduled, or suggestion of a
 * class that does not exist yet, and telling the people who asked first when a class of the course is
 * published.
 *
 * It resolves the path parameter `classRequestId`, registers its holder of references to people for a
 * merge, and declares the setting of who may ask, with its check, its three notices and the two of a
 * suggestion's thread, whose writers the one list of messages reads (MSG-8). It listens to
 * `event.published`, to end the course's open requests and tell each person, and to `event.canceled`, to
 * open again the requests a canceled class ended.
 */
final class ClassRequestsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClassRequestResources::class);
        $this->app->singleton(ClassRequestMessageResources::class);
        $this->app->singleton(ClassRequestMessageNotices::class);
        $this->app->singleton(ClassRequestMessages::class);
        $this->app->singleton(ClassRequestNotices::class);
        $this->app->singleton(ClassRequestPathResolver::class);
        $this->app->singleton(ClassRequestAuthorization::class);
        $this->app->singleton(ClassRequestReader::class);
        $this->app->singleton(ClassRequestReferenceHolder::class);
        $this->app->singleton(ClassRequestStewards::class);
        $this->app->singleton(ClassRequests::class);
        $this->app->singleton(ClassSuggestionReceivers::class);
        $this->app->singleton(CourseAsks::class);
        $this->app->singleton(LastClasses::class);
        $this->app->singleton(NextClasses::class);
    }

    /**
     * Declare the part's path parameter, holder, setting, listeners and notices.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('classRequestId', fn (): PathRecordResolver => $this->app->make(ClassRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('classRequestId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'classRequestId', ClassRequest::class, ListPersonClassRequests::class, fn (ClassRequest $request): ClassRequestResource => $this->app->make(ClassRequestResources::class)->of([$request])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ClassRequestReferenceHolder::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ClassRequestSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(ClassRequestSettings::CLASS_REQUESTS_FROM, ClassRequestSettings::check());
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(TellClassRequestsOfPublishedClass::HOOK, TellClassRequestsOfPublishedClass::class);
        $listeners->listen(ReopenClassRequestsOfCanceledClass::HOOK, ReopenClassRequestsOfCanceledClass::class);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...ClassRequestNotices::entries(), ...ClassRequestMessageNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(MessageOrigins::class)->add([ClassRequestMessageNotices::FROM_MEMBER, ClassRequestMessageNotices::FROM_STEWARD], fn (): MessageOriginReader => $this->app->make(ClassRequestMessages::class));
    }
}
