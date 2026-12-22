<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\SessionRequests\ListPersonSessionRequests;
use App\Http\Resources\SessionRequests\SessionRequest as SessionRequestResource;
use App\Listeners\SessionRequests\ReopenSessionRequestsOfCanceledSession;
use App\Listeners\SessionRequests\TellSessionRequestsOfPublishedSession;
use App\Models\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Services\Audit\AuditRecordNames;
use App\Services\Notifications\MessageOrigins;
use App\Services\SessionRequests\LastSessions;
use App\Services\SessionRequests\NextSessions;
use App\Services\SessionRequests\ProgramAsks;
use App\Services\SessionRequests\ProgramSuggestionReceivers;
use App\Services\SessionRequests\SessionRequestAuthorization;
use App\Services\SessionRequests\SessionRequestMessageNotices;
use App\Services\SessionRequests\SessionRequestMessageResources;
use App\Services\SessionRequests\SessionRequestMessages;
use App\Services\SessionRequests\SessionRequestNotices;
use App\Services\SessionRequests\SessionRequestPathResolver;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\SessionRequests\SessionRequestReferenceHolder;
use App\Services\SessionRequests\SessionRequestResources;
use App\Services\SessionRequests\SessionRequests;
use App\Services\SessionRequests\SessionRequestStewards;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Hooks\HookListeners;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\SessionRequests\SessionRequestSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * Session requests (docs/design.md EVT-17): a person's ask for a program to be scheduled, or suggestion of a
 * class that does not exist yet, and telling the people who asked first when a session of the program is
 * published.
 *
 * It resolves the path parameter `sessionRequestId`, registers its holder of references to people for a
 * merge, and declares the setting of who may ask, with its check, its three notices and the two of a
 * suggestion's thread, whose writers the one list of messages reads (MSG-8). It listens to
 * `session.published`, to end the program's open requests and tell each person, and to `session.canceled`, to
 * open again the requests a canceled session ended.
 */
final class SessionRequestsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SessionRequestResources::class);
        $this->app->singleton(SessionRequestMessageResources::class);
        $this->app->singleton(SessionRequestMessageNotices::class);
        $this->app->singleton(SessionRequestMessages::class);
        $this->app->singleton(SessionRequestNotices::class);
        $this->app->singleton(SessionRequestPathResolver::class);
        $this->app->singleton(SessionRequestAuthorization::class);
        $this->app->singleton(SessionRequestReader::class);
        $this->app->singleton(SessionRequestReferenceHolder::class);
        $this->app->singleton(SessionRequestStewards::class);
        $this->app->singleton(SessionRequests::class);
        $this->app->singleton(ProgramSuggestionReceivers::class);
        $this->app->singleton(ProgramAsks::class);
        $this->app->singleton(LastSessions::class);
        $this->app->singleton(NextSessions::class);
    }

    /**
     * Declare the part's path parameter, holder, setting, listeners and notices.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A request is named by its person and its program.
        $recordNames->addNamedBy(SessionRequest::class, $recordNames->joining(SessionRequest::class, 'person_id', ' for ', 'program_id'));
        $recordNames->addThroughParent(SessionRequestMessage::class);
        $this->app->make(PathRecords::class)->register('sessionRequestId', fn (): PathRecordResolver => $this->app->make(SessionRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('sessionRequestId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'sessionRequestId', SessionRequest::class, ListPersonSessionRequests::class, fn (SessionRequest $request): SessionRequestResource => $this->app->make(SessionRequestResources::class)->of([$request])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SessionRequestReferenceHolder::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SessionRequestSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $this->app->make(SettingChecks::class)->add(SessionRequestSettings::CLASS_REQUESTS_FROM, SessionRequestSettings::check());
        $listeners = $this->app->make(HookListeners::class);
        $listeners->listen(TellSessionRequestsOfPublishedSession::HOOK, TellSessionRequestsOfPublishedSession::class);
        $listeners->listen(ReopenSessionRequestsOfCanceledSession::HOOK, ReopenSessionRequestsOfCanceledSession::class);
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...SessionRequestNotices::entries(), ...SessionRequestMessageNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(MessageOrigins::class)->add([SessionRequestMessageNotices::FROM_STEWARD], fn (): MessageOriginReader => $this->app->make(SessionRequestMessages::class));
    }
}
