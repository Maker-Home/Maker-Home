<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Audience;
use App\ApiClient\Channel;
use App\ApiClient\ImportRunState;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\ListedCapability;
use App\ApiClient\ProviderFaultKind;
use App\ApiClient\ProviderState;
use App\ApiClient\Timing;
use App\ApiClient\WebhookDeliveryState;

/**
 * The words the providers, hooks, notifications and imports screens show for the catalogues' values,
 * in the project's words (docs/design.md section 4). A value this frontend's client does not know, which
 * a newer server may send, is shown as the API wrote it.
 */
final readonly class IntegrationWords
{
    /**
     * A capability.
     *
     * @param  ListedCapability|string  $capability  The capability, or a value the client does not know.
     */
    public static function capability(ListedCapability|string $capability): string
    {
        return match ($capability) {
            ListedCapability::PaymentProvider => 'Payments',
            ListedCapability::MessageTransport => 'Messages',
            ListedCapability::EventPublisher => 'Event publishing',
            ListedCapability::ImportSource => 'Import source',
            ListedCapability::StorageProvider => 'File storage',
            ListedCapability::ChallengeProvider => 'Challenges',
            ListedCapability::BackupDestination => 'Backup destination',
            ListedCapability::LearningProvider => 'Learning',
            ListedCapability::AccessController => 'Access control',
            ListedCapability::AccountingExporter => 'Accounting export',
            ListedCapability::AgreementSigner => 'Agreement signing',
            default => $capability,
        };
    }

    /**
     * A provider's state (INT-15).
     *
     * @param  ProviderState|string  $state  The state, or a value the client does not know.
     */
    public static function providerState(ProviderState|string $state): string
    {
        return match ($state) {
            ProviderState::InUse => 'In use',
            ProviderState::Closing => 'Closing',
            ProviderState::HistoryOnly => 'History only',
            ProviderState::Off => 'Off',
            default => $state,
        };
    }

    /**
     * What a provider's state means, for the person choosing it (INT-15).
     *
     * @param  ProviderState  $state  The state.
     */
    public static function providerStateMeaning(ProviderState $state): string
    {
        return match ($state) {
            ProviderState::InUse => 'Takes on new work.',
            ProviderState::Closing => 'Takes on nothing new and goes on serving what it already has.',
            ProviderState::HistoryOnly => 'Does nothing new and can still be asked about the past.',
            ProviderState::Off => 'Does nothing. Only once nothing still depends on it.',
        };
    }

    /**
     * The badge class of a provider's state.
     *
     * @param  ProviderState|string  $state  The state.
     */
    public static function providerStateBadge(ProviderState|string $state): string
    {
        return match ($state) {
            ProviderState::InUse => 'bg-success-lt',
            ProviderState::Closing, ProviderState::HistoryOnly => 'bg-warning-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * What kind of fault a provider had.
     *
     * @param  ProviderFaultKind|string  $kind  The kind.
     */
    public static function faultKind(ProviderFaultKind|string $kind): string
    {
        return match ($kind) {
            ProviderFaultKind::Threw => 'Failed',
            ProviderFaultKind::TimedOut => 'Timed out',
            ProviderFaultKind::Nonsense => 'Answered nonsense',
            default => $kind,
        };
    }

    /**
     * Where a delivery to an outgoing webhook stands.
     *
     * @param  WebhookDeliveryState|string  $state  The state.
     */
    public static function deliveryState(WebhookDeliveryState|string $state): string
    {
        return match ($state) {
            WebhookDeliveryState::Waiting => 'Waiting',
            WebhookDeliveryState::Delivered => 'Delivered',
            WebhookDeliveryState::Failed => 'Failed',
            default => $state,
        };
    }

    /**
     * Where a stored incoming webhook stands.
     *
     * @param  IncomingWebhookState|string  $state  The state.
     */
    public static function incomingState(IncomingWebhookState|string $state): string
    {
        return match ($state) {
            IncomingWebhookState::Waiting => 'Waiting',
            IncomingWebhookState::Processed => 'Processed',
            IncomingWebhookState::Failed => 'Failed',
            IncomingWebhookState::Refused => 'Refused',
            default => $state,
        };
    }

    /**
     * Where an import run stands.
     *
     * @param  ImportRunState|string  $state  The state.
     */
    public static function importState(ImportRunState|string $state): string
    {
        return match ($state) {
            ImportRunState::Waiting => 'Waiting',
            ImportRunState::Running => 'Running',
            ImportRunState::Finished => 'Finished',
            ImportRunState::Failed => 'Failed',
            default => $state,
        };
    }

    /**
     * The badge class of a state that is done well, done badly or not done yet.
     *
     * @param  WebhookDeliveryState|IncomingWebhookState|ImportRunState|string  $state  The state.
     */
    public static function stateBadge(WebhookDeliveryState|IncomingWebhookState|ImportRunState|string $state): string
    {
        return match ($state) {
            WebhookDeliveryState::Delivered, IncomingWebhookState::Processed, ImportRunState::Finished => 'bg-success-lt',
            WebhookDeliveryState::Failed, IncomingWebhookState::Failed, IncomingWebhookState::Refused, ImportRunState::Failed => 'bg-danger-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * A channel a notification goes by.
     *
     * @param  Channel|string  $channel  The channel.
     */
    public static function channel(Channel|string $channel): string
    {
        return match ($channel) {
            Channel::Email => 'Email',
            Channel::ChatDirectMessage => 'Chat direct message',
            Channel::ChatChannel => 'Chat channel',
            default => $channel,
        };
    }

    /**
     * Who a notification tells.
     *
     * @param  Audience|string  $audience  The audience.
     */
    public static function audience(Audience|string $audience): string
    {
        return match ($audience) {
            Audience::Person => 'The person concerned',
            Audience::Payer => 'The payer',
            Audience::Role => 'A role',
            Audience::Channel => 'A shared channel',
            default => $audience,
        };
    }

    /**
     * When a notification goes.
     *
     * @param  Timing|string  $timing  The timing.
     */
    public static function timing(Timing|string $timing): string
    {
        return match ($timing) {
            Timing::AtOnce => 'At once',
            Timing::DecentHour => 'At a decent hour',
            Timing::DailySummary => 'In a daily summary',
            default => $timing,
        };
    }
}
