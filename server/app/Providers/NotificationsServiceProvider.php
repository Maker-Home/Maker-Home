<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\Notifier;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\ChatAccounts as PeopleChatAccounts;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\Channel;
use App\Jobs\Notifications\MatchChatAccounts;
use App\Listeners\Notifications\MatchChatAccountsOnSignInAddress;
use App\Listeners\Notifications\SendHookNotifications;
use App\Listeners\Notifications\SendInsteadOfBounced;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\Message;
use App\Models\Notifications\UntiedChatAccount;
use App\Services\Integrations\PluginDependents;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\ChatAccountMatches;
use App\Services\Notifications\ChatAccountPoints;
use App\Services\Notifications\ChatAccountService;
use App\Services\Notifications\DefaultNotificationPreferences;
use App\Services\Notifications\DeliveryReportService;
use App\Services\Notifications\DoNotSendList;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\NotificationPathResolver;
use App\Services\Notifications\NotificationReferenceHolder;
use App\Services\Notifications\QueuedJobTries;
use App\Services\Notifications\WordingVersionColumn;
use App\Services\Queues\Facts\Unreachable;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Hooks\HookListeners;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\RecordNames;
use App\Support\Notifications\SecurityNotices;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The notifications part (docs/design.md section 14, NTF-1 to NTF-9, MSG-1, MSG-2, MSG-6, MSG-8, SLK-2,
 * SLK-9): the catalogue of notifications, sending them on Laravel's notification system, the record of
 * every message, the do-not-send list and the taker of delivery reports, and people's chat accounts.
 *
 * A part declares its notifications in its own service provider's `boot()`:
 *
 *     $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(...));
 *
 * Here the security notices and the merge notice are declared, the part's contracts bound (the taker of
 * delivery reports in place of the stand-in the integrations part leaves, and the people part's reader of
 * chat accounts in place of its stand-in), the cap declared,
 * `notificationKey` resolved and described, the part's references to people moved by a merge, and,
 * once every part has booted, the part's listener registered for every hook a notification names, and
 * the one that sends a bounced notice on the next channel, and the one that finds a person's chat accounts
 * by a new sign-in address, beside the run every ten minutes that finds those of people who have none
 * ({@see ChatAccountMatches}). Each queued job a worker starts tells
 * {@see QueuedJobTries} whether it has a try left, so a message it cannot hand over is given up on its
 * last try.
 */
final class NotificationsServiceProvider extends ServiceProvider
{
    /**
     * Bind the catalogue and the part's contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(NotificationCatalogue::class);
        $this->app->singleton(RecordNames::class);
        $this->app->singleton(NotificationPreferences::class, DefaultNotificationPreferences::class);
        $this->app->singleton(Notifier::class, CatalogueNotifier::class);
        $this->app->singleton(DoNotSend::class, DoNotSendList::class);
        $this->app->singleton(ChatAccounts::class, ChatAccountService::class);
        $this->app->singleton(PeopleChatAccounts::class, ChatAccountPoints::class);
        $this->app->singleton(DeliveryReports::class, DeliveryReportService::class);
        $this->app->singleton(QueuedJobTries::class);
        $this->app->singleton(WordingVersionColumn::class);
    }

    /**
     * Follow the tries of the job a message is sent in; declare the setting, the path parameter and the
     * notices; register the holder of references, the records' person fields and, once every part has
     * booted, the listener.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (NotificationSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(NotificationSettings::OPTIONAL_PER_DAY, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(NotificationSettings::UNCONFIRMED_PER_DAY, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(NotificationSettings::EMAIL_TRANSPORT, fn (string|int|bool|array $value): ?string => NotificationSettings::emailTransportProblem($value)
            ?? (is_string($value) ? $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Email) : null));
        $settings->declare(ChatAccountMatches::declaration());
        $this->app->make(SettingChecks::class)->add(ChatAccountMatches::PER_RUN_SETTING, SettingChecks::between(1, ChatAccountMatches::MOST_PER_RUN));
        $this->app->make(SchedulableJobs::class)->register(MatchChatAccounts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(MatchChatAccounts::class)->name(MatchChatAccounts::key())->everyTenMinutes();
        });
        Event::listen(JobProcessing::class, [QueuedJobTries::class, 'starting']);
        Event::listen([JobProcessed::class, JobReleasedAfterException::class, JobFailed::class], [QueuedJobTries::class, 'ended']);

        $this->app->make(PathRecords::class)->register('notificationKey', fn (): PathRecordResolver => $this->app->make(NotificationPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare(
            'notificationKey',
            'The notification\'s key in the catalogue of notifications.',
            pattern: trim(NotificationEntry::KEY_PATTERN, '/'),
            maxLength: NotificationEntry::KEY_MAX_LENGTH,
        );

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (SecurityNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NotificationReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(Message::class, ChatAccount::class, UntiedChatAccount::class);
        // A chat transport people's accounts are tied to still serves them (INT-15), until it is history
        // only, when its ties are about the past.
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $tied = $plugin->recordId === null || $plugin->state === PluginState::HistoryOnly ? 0 : $this->app->make(ChatAccountService::class)->countAt($plugin->recordId);

            return $tied === 0 ? null : "{$tied} people's chat accounts are tied to it; untie them, or wind it down to history only, first.";
        });
        // The transport email goes by still serves sign-in links and every notice (INT-13, INT-15): the one
        // the setting names, or, while it names none, the one transport in use that carries email.
        $this->app->make(PluginDependents::class)->namedBySetting(
            NotificationSettings::EMAIL_TRANSPORT,
            static fn (InstalledPlugin $plugin): bool => MessageTransports::carries($plugin, Channel::Email),
            'that carries email',
        );
        $this->app->make(PluginDependents::class)->choosingSetting(NotificationSettings::EMAIL_TRANSPORT, fn (string $value): ?string => $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Email));

        $this->app->booted(function (): void {
            $listeners = $this->app->make(HookListeners::class);
            foreach ($this->app->make(NotificationCatalogue::class)->hooks() as $hook) {
                $listeners->listen($hook, SendHookNotifications::class);
            }
            $listeners->listen(HookName::MessageBounced, SendInsteadOfBounced::class);
            $listeners->listen(MatchChatAccountsOnSignInAddress::HOOK, MatchChatAccountsOnSignInAddress::class);
        });

        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::Unreachable, 'Unreachable', [QueueKey::Unreachable->startingRole()], fn (): QueueReader => $this->app->make(Unreachable::class)));
    }
}
