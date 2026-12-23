<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\Capabilities\TextReplies;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Notifications\ChatAccounts;
use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\Notifications\NotificationPreferences;
use App\Contracts\Notifications\NotificationSwitches;
use App\Contracts\Notifications\Notifier;
use App\Contracts\Notifications\SuppressionList;
use App\Contracts\Notifications\TextConsents;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\ChatAccounts as PeopleChatAccounts;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\SettingsReader;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Jobs\Notifications\MatchChatAccounts;
use App\Jobs\Notifications\SendDueSequenceSteps;
use App\Listeners\Notifications\MatchChatAccountsOnSignInAddress;
use App\Listeners\Notifications\SendHookNotifications;
use App\Listeners\Notifications\SendInsteadOfBounced;
use App\Models\Notifications\AdminMessage;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\Message;
use App\Models\Notifications\NotificationDestination;
use App\Models\Notifications\NotificationPreference;
use App\Models\Notifications\NotificationSwitch;
use App\Models\Notifications\NotificationWording;
use App\Models\Notifications\SuppressedAddress;
use App\Models\Notifications\TextConsent;
use App\Models\Notifications\UnlinkedChatAccount;
use App\Services\Activity\ActivitySources;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginDependents;
use App\Services\Notifications\AdminMessageNotices;
use App\Services\Notifications\AdminMessages;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\ChannelChoice;
use App\Services\Notifications\ChatAccountMatches;
use App\Services\Notifications\ChatAccountPoints;
use App\Services\Notifications\ChatAccountService;
use App\Services\Notifications\DeliveryReportService;
use App\Services\Notifications\Destinations;
use App\Services\Notifications\MessageActivitySource;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageOrigins;
use App\Services\Notifications\MessagePathResolver;
use App\Services\Notifications\MessageQuery;
use App\Services\Notifications\MessageRecords;
use App\Services\Notifications\MessageResources;
use App\Services\Notifications\MessageSources;
use App\Services\Notifications\MessageTransports;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationChoicesReferenceHolder;
use App\Services\Notifications\NotificationGroupPathResolver;
use App\Services\Notifications\NotificationListing;
use App\Services\Notifications\NotificationPathResolver;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Notifications\NotificationPreferenceResource;
use App\Services\Notifications\NotificationRecordResource;
use App\Services\Notifications\NotificationReferenceHolder;
use App\Services\Notifications\NotificationRoles;
use App\Services\Notifications\NotificationWordings;
use App\Services\Notifications\PersonalNotificationListing;
use App\Services\Notifications\PersonMessagesInclude;
use App\Services\Notifications\PhoneCodeFingerprints;
use App\Services\Notifications\PhoneCodeLimits;
use App\Services\Notifications\PhoneConfirmationCodes;
use App\Services\Notifications\PhoneConfirmationReferenceHolder;
use App\Services\Notifications\PhoneConfirmations;
use App\Services\Notifications\PostDestinations;
use App\Services\Notifications\QueuedJobTries;
use App\Services\Notifications\Receivers\EntryDestinations;
use App\Services\Notifications\Receivers\KeyMakerOfHook;
use App\Services\Notifications\Receivers\MergeReceivers;
use App\Services\Notifications\Receivers\MessageAddressChangeReceivers;
use App\Services\Notifications\Receivers\PersonOfHook;
use App\Services\Notifications\Receivers\RoleHoldersOfEntry;
use App\Services\Notifications\Receivers\SignInAddressChangeReceivers;
use App\Services\Notifications\RecordedNotificationPreferences;
use App\Services\Notifications\RecordedNotificationSwitches;
use App\Services\Notifications\Sequences;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Notifications\SuppressionListService;
use App\Services\Notifications\TestRecipients;
use App\Services\Notifications\TextConsentRepository;
use App\Services\Notifications\TextConsentResource;
use App\Services\Notifications\TextHours;
use App\Services\Notifications\TextReplyService;
use App\Services\Notifications\WordingVersionColumn;
use App\Services\Tasks\Details\Unreachable;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\Audit\KeyWords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Hooks\HookListeners;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\AdminMessageSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\NotificationSettings;
use App\Support\Notifications\PhoneNumbers;
use App\Support\Notifications\RecordNames;
use App\Support\Notifications\SecurityNotices;
use App\Support\Notifications\SequenceStepChannels;
use App\Support\Notifications\TextNoticeGuard;
use App\Support\Notifications\TextSettings;
use App\Support\Notifications\WordingRenderer;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * The notifications part (NTF-1 to NTF-9, MSG-1, MSG-2, MSG-6, MSG-8, SLK-2, SLK-9): the catalogue of
 * notifications, sending them on Laravel's notification system, the record of every message, the
 * do-not-send list and the taker of delivery reports, people's chat accounts, their preferences and
 * their consent to texts, and the sequences of notifications.
 *
 * A part declares its notifications in its own service provider's `boot()`, as below. The taker of
 * delivery reports stands in place of the stand-in the integrations part leaves, and the people part's
 * reader of chat accounts in place of its stand-in. Each queued job a worker starts tells
 * {@see QueuedJobTries} whether it has a try left, so a message it cannot hand over is given up on its
 * last try. A person's chat accounts are found by a new sign-in address, and every ten minutes for the
 * people who have none ({@see ChatAccountMatches}); the steps of sequences are sent every ten minutes
 * ({@see SendDueSequenceSteps}). Once every part has booted, the part listens for every hook a
 * notification names, and the guard that only the notices MSG-9 names go by text and the check of every
 * sequence's default steps each stop the application at its start.
 *
 *     $this->app->make(NotificationCatalogue::class)->declare(new NotificationEntry(...));
 *
 * Here the security notices, the merge notice and the notice of a message an admin wrote to a person
 * ({@see AdminMessageNotices}) are declared, with that message's two settings and the reader of who wrote each
 * of its deliveries ({@see MessageOrigins}), `messageId` resolved for the read of one message, the part's contracts bound (the taker of
 * delivery reports in place of the stand-in the integrations part leaves, and the people part's reader of
 * chat accounts in place of its stand-in), the cap declared,
 * `notificationKey` and `notificationGroupKey` resolved and described, each notification's switch for the
 * whole organization ({@see NotificationSwitches}), the part's references to people moved by a merge, and,
 * once every part has booted, the part's listener registered for every hook a notification names, and
 * the one that sends a bounced notice on the next channel, and the one that finds a person's chat accounts
 * by a new sign-in address, beside the run every ten minutes that finds those of people who have none
 * ({@see ChatAccountMatches}). Each queued job a worker starts tells
 * {@see QueuedJobTries} whether it has a try left, so a message it cannot hand over is given up on its
 * last try.
 *
 * Here too what people choose: their preferences for each notification, read in place of the defaults,
 * and their consent to texts, with the settings of texts, the transport texts go by among the things a
 * plugin serves, and the taker of the replies a text transport hears of; the sequences of notifications,
 * whose steps a run every ten minutes sends ({@see SendDueSequenceSteps}); and, once every part has
 * booted, the guard that only the notices MSG-9 names go by text, and the check of every sequence's
 * default steps, either of which stops the application at its start.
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
        $this->app->singleton(NotificationPreferences::class, RecordedNotificationPreferences::class);
        $this->app->singleton(NotificationSwitches::class, RecordedNotificationSwitches::class);
        $this->app->singleton(NotificationSequences::class);
        $this->app->singleton(SequenceStepChannels::class);
        $this->app->singleton(TextConsents::class, TextConsentRepository::class);
        $this->app->singleton(TextReplies::class, TextReplyService::class);
        $this->app->singleton(Notifier::class, CatalogueNotifier::class);
        $this->app->singleton(SuppressionList::class, SuppressionListService::class);
        $this->app->singleton(ChatAccounts::class, ChatAccountService::class);
        $this->app->singleton(PeopleChatAccounts::class, ChatAccountPoints::class);
        $this->app->singleton(DeliveryReports::class, DeliveryReportService::class);
        $this->app->singleton(QueuedJobTries::class);
        $this->app->singleton(WordingVersionColumn::class);
        $this->app->singleton(AdminMessageNotices::class);
        $this->app->singleton(AdminMessages::class);
        $this->app->singleton(CatalogueNotifier::class);
        $this->app->singleton(ChannelChoice::class);
        $this->app->singleton(ChatAccountMatches::class);
        $this->app->singleton(ChatAccountPoints::class);
        $this->app->singleton(ChatAccountService::class);
        $this->app->singleton(DeliveryReportService::class);
        $this->app->singleton(Destinations::class);
        $this->app->singleton(SuppressionListService::class);
        $this->app->singleton(KeyMakerOfHook::class);
        $this->app->singleton(MergeReceivers::class);
        $this->app->singleton(MessageAddressChangeReceivers::class);
        $this->app->singleton(MessageResources::class);
        $this->app->singleton(MessageDelivery::class);
        $this->app->singleton(MessagePathResolver::class);
        $this->app->singleton(MessageQuery::class);
        $this->app->singleton(MessageRecords::class);
        $this->app->singleton(MessageSources::class);
        $this->app->singleton(MessageTransports::class);
        $this->app->singleton(NoticeValues::class);
        $this->app->singleton(NotificationChoicesReferenceHolder::class);
        $this->app->singleton(NotificationGroupPathResolver::class);
        $this->app->singleton(NotificationListing::class);
        $this->app->singleton(NotificationPathResolver::class);
        $this->app->singleton(NotificationPreferenceRepository::class);
        $this->app->singleton(NotificationReferenceHolder::class);
        $this->app->singleton(NotificationRoles::class);
        $this->app->singleton(NotificationWordings::class);
        $this->app->singleton(PersonMessagesInclude::class);
        $this->app->singleton(PersonOfHook::class);
        $this->app->singleton(PersonalNotificationListing::class);
        $this->app->singleton(PhoneCodeFingerprints::class);
        $this->app->singleton(PhoneCodeLimits::class);
        $this->app->singleton(PhoneConfirmationCodes::class);
        $this->app->singleton(PhoneConfirmationReferenceHolder::class);
        $this->app->singleton(PhoneConfirmations::class);
        $this->app->singleton(PhoneNumbers::class);
        $this->app->singleton(PostDestinations::class);
        $this->app->singleton(RecordedNotificationPreferences::class);
        $this->app->singleton(RecordedNotificationSwitches::class);
        $this->app->singleton(RoleHoldersOfEntry::class);
        $this->app->singleton(SequenceStepSends::class);
        $this->app->singleton(Sequences::class);
        $this->app->singleton(EntryDestinations::class);
        $this->app->singleton(SignInAddressChangeReceivers::class);
        $this->app->singleton(TestRecipients::class);
        $this->app->singleton(TextConsentRepository::class);
        $this->app->singleton(TextHours::class);
        $this->app->singleton(TextReplyService::class);
        $this->app->singleton(WordingRenderer::class);
        $this->app->singleton(NotificationPreferenceResource::class);
        $this->app->singleton(NotificationRecordResource::class);
        $this->app->singleton(TextConsentResource::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A suppressed address is named by the person of the message that suppressed it, never by the address.
        $recordNames->addNamedBy(NotificationWording::class, AuditRecordNames::each(static fn (NotificationWording $wording): string => $wording->notification_key));
        $recordNames->addNamedBy(NotificationSwitch::class, AuditRecordNames::each(static fn (NotificationSwitch $switch): string => $switch->notification_key));
        $recordNames->addNamedBy(Message::class, AuditRecordNames::each(static fn (Message $message): string => match (true) {
            $message->notification_key !== null => KeyWords::of($message->notification_key).' by '.$message->channel->words(),
            $message->broadcast_id !== null => 'Broadcast by '.$message->channel->words(),
            default => Str::ucfirst($message->channel->words()),
        }));
        $recordNames->addNamedBy(SuppressedAddress::class, $recordNames->byWayOf(SuppressedAddress::class, 'message_id', 'person_id'));
        $recordNames->addThroughParent(AdminMessage::class, NotificationDestination::class, NotificationPreference::class, TextConsent::class, UnlinkedChatAccount::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(ChatAccount::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Messages, fn (): RecordInclude => $this->app->make(PersonMessagesInclude::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Message, fn (): ActivitySource => $this->app->make(MessageActivitySource::class, ['caller' => function (): Caller {
            try {
                return Caller::of($this->app->make(Request::class));
            } catch (\LogicException) {
                return Caller::nobody();
            }
        }]));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (NotificationSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Communications);
        }
        $this->app->make(SettingChecks::class)->add(NotificationSettings::OPTIONAL_PER_DAY, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(NotificationSettings::UNCONFIRMED_PER_DAY, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(NotificationSettings::EMAIL_TRANSPORT, fn (string|int|bool|array $value): ?string => NotificationSettings::emailTransportProblem($value)
            ?? (is_string($value) ? $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Email) : null));
        foreach (AdminMessageSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Communications);
        }
        foreach (AdminMessageSettings::checks() as $name => $check) {
            $this->app->make(SettingChecks::class)->add($name, $check);
        }
        $this->app->make(MessageOrigins::class)->add([AdminMessageNotices::KEY], fn (): MessageOriginReader => $this->app->make(AdminMessages::class));
        $settings->declare(ChatAccountMatches::declaration(), SettingGroup::Communications);
        $this->app->make(SettingChecks::class)->add(ChatAccountMatches::PER_RUN_SETTING, SettingChecks::between(1, ChatAccountMatches::MOST_PER_RUN));
        $this->app->make(SchedulableJobs::class)->register(MatchChatAccounts::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(MatchChatAccounts::class)->name(MatchChatAccounts::key())->everyTenMinutes();
        });
        Event::listen(JobProcessing::class, [QueuedJobTries::class, 'starting']);
        Event::listen([JobProcessed::class, JobReleasedAfterException::class, JobFailed::class], [QueuedJobTries::class, 'ended']);

        $paths = $this->app->make(PathRecords::class);
        $paths->register('notificationKey', fn (): PathRecordResolver => $this->app->make(NotificationPathResolver::class));
        $paths->register('notificationGroupKey', fn (): PathRecordResolver => $this->app->make(NotificationGroupPathResolver::class));
        $paths->register('messageId', fn (): PathRecordResolver => $this->app->make(MessagePathResolver::class));
        $paths->registerResource(NotificationRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(NotificationRecordResource::class));
        $paths->registerResource(TextConsentResource::NAME, fn (): PathRecordResource => $this->app->make(TextConsentResource::class));
        $paths->registerResource(NotificationPreferenceResource::NAME, fn (): PathRecordResource => $this->app->make(NotificationPreferenceResource::class));
        $this->app->make(PathParameterSchemas::class)->declare(
            'notificationKey',
            'The notification\'s key in the catalogue of notifications.',
            pattern: trim(NotificationEntry::KEY_PATTERN, '/'),
            maxLength: NotificationEntry::KEY_MAX_LENGTH,
        );
        $this->app->make(PathParameterSchemas::class)->declare('notificationGroupKey', 'The key of a group of notifications.', enum: NotificationGroup::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...SecurityNotices::entries(), ...AdminMessageNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NotificationReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(Message::class, ChatAccount::class, UnlinkedChatAccount::class);
        // The transport email goes by still serves sign-in links and every notice (INT-13, INT-15): the one
        // the setting names, or, while it names none, the one transport in use that carries email.
        $this->app->make(PluginDependents::class)->namedBySetting(
            NotificationSettings::EMAIL_TRANSPORT,
            static fn (InstalledPlugin $plugin): bool => MessageTransports::carries($plugin, Channel::Email),
            'that carries email',
        );
        $this->app->make(PluginDependents::class)->choosingSetting(NotificationSettings::EMAIL_TRANSPORT, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Email)));

        $this->app->booted(function (): void {
            $listeners = $this->app->make(HookListeners::class);
            foreach ($this->app->make(NotificationCatalogue::class)->hooks() as $hook) {
                $listeners->listen($hook, SendHookNotifications::class);
            }
            $listeners->listen(HookName::MessageBounced, SendInsteadOfBounced::class);
            $listeners->listen(MatchChatAccountsOnSignInAddress::HOOK, MatchChatAccountsOnSignInAddress::class);
        });

        $this->bootChoicesAndTexts();

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::Unreachable, 'Unreachable', [TaskListKey::Unreachable->startingRole()], fn (): TaskListReader => $this->app->make(Unreachable::class)));
    }

    /**
     * Declare the settings of texts with their checks, and join the registries the choices, the consents
     * and the sequences take part in.
     */
    private function bootChoicesAndTexts(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (TextSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Communications);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(TextSettings::TRANSPORT, fn (string|int|bool|array $value): ?string => TextSettings::transportProblem($value)
            ?? (is_string($value) ? $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Text) : null));
        foreach ([TextSettings::CONSENT_WORDING, TextSettings::HELP_REPLY, TextSettings::STOP_REPLY] as $words) {
            $checks->add($words, TextSettings::wordsProblem(...));
        }
        $checks->add(TextSettings::COUNTRY_CODE, TextSettings::countryCodeProblem(...));
        // Each decent hour is checked against the other as stored, under one lock both writers take first.
        $stored = fn (string $name): \Closure => fn (): int => $this->app->make(SettingsReader::class)->storedInteger($name);
        $checks->add(TextSettings::DECENT_FROM, static fn (string|int|bool|array $value): ?string => TextSettings::decentFromProblem($value, $stored(TextSettings::DECENT_UNTIL)));
        $checks->add(TextSettings::DECENT_UNTIL, static fn (string|int|bool|array $value): ?string => TextSettings::decentUntilProblem($value, $stored(TextSettings::DECENT_FROM)));
        $checks->lockFirst(TextSettings::DECENT_FROM, TextSettings::DECENT_HOURS_LOCK);
        $checks->lockFirst(TextSettings::DECENT_UNTIL, TextSettings::DECENT_HOURS_LOCK);

        $this->app->make(SchedulableJobs::class)->register(SendDueSequenceSteps::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SendDueSequenceSteps::class)->name(SendDueSequenceSteps::key())->everyTenMinutes();
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NotificationChoicesReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(TextConsent::class);
        // The transport texts go by still serves every text the system sends (INT-13, INT-15): the one the
        // setting names, or, while it names none, the one transport in use that carries text.
        $this->app->make(PluginDependents::class)->namedBySetting(
            TextSettings::TRANSPORT,
            static fn (InstalledPlugin $plugin): bool => MessageTransports::carries($plugin, Channel::Text),
            'that carries text',
        );
        $this->app->make(PluginDependents::class)->choosingSetting(TextSettings::TRANSPORT, PluginDependents::ofText(fn (string $value): ?string => $this->app->make(MessageTransports::class)->settingProblem($value, Channel::Text)));

        $this->app->booted(function (): void {
            $problems = [
                ...TextNoticeGuard::problems($this->app->make(NotificationCatalogue::class)),
                ...$this->app->make(NotificationSequences::class)->defaultProblems(),
            ];
            if ($problems !== []) {
                throw new \LogicException(implode(' ', $problems));
            }
        });
    }
}
