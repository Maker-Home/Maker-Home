<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Audience;
use App\ApiClient\Capability;
use App\ApiClient\Channel;
use App\ApiClient\ImportRunState;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\PluginFaultKind;
use App\ApiClient\PluginState;
use App\ApiClient\Timing;
use App\ApiClient\WebhookDeliveryState;

/**
 * The words the plugins, hooks, notifications and imports screens show for the catalogues' values,
 * in the project's words (docs/design.md section 4). A value this frontend's client does not know, which
 * a newer server may send, is shown as the API wrote it.
 */
final readonly class IntegrationWords
{
    /**
     * A capability.
     *
     * @param  Capability|string  $capability  The capability, or a value the client does not know.
     */
    public static function capability(Capability|string $capability): string
    {
        return match ($capability) {
            Capability::PaymentInterface => 'Payments',
            Capability::MessageTransportInterface => 'Messages',
            Capability::EventPublisherInterface => 'Event publishing',
            Capability::ImportSourceInterface => 'Import source',
            Capability::StorageInterface => 'File storage',
            Capability::ChallengeInterface => 'Challenges',
            Capability::BackupDestinationInterface => 'Backup destination',
            Capability::LearningInterface => 'Learning',
            Capability::AccessControllerInterface => 'Access control',
            Capability::AccountingExporterInterface => 'Accounting export',
            Capability::AgreementSignerInterface => 'Agreement signing',
            default => $capability,
        };
    }

    /**
     * A plugin's state (INT-15).
     *
     * @param  PluginState|string  $state  The state, or a value the client does not know.
     */
    public static function pluginState(PluginState|string $state): string
    {
        return match ($state) {
            PluginState::InUse => 'In use',
            PluginState::Closing => 'Closing',
            PluginState::HistoryOnly => 'History only',
            PluginState::Off => 'Off',
            default => $state,
        };
    }

    /**
     * What a plugin's state means, for the person choosing it (INT-15).
     *
     * @param  PluginState  $state  The state.
     */
    public static function pluginStateMeaning(PluginState $state): string
    {
        return match ($state) {
            PluginState::InUse => 'Takes on new work.',
            PluginState::Closing => 'Takes on nothing new and goes on serving what it already has.',
            PluginState::HistoryOnly => 'Does nothing new and can still be asked about the past.',
            PluginState::Off => 'Does nothing. Only once nothing still depends on it.',
        };
    }

    /**
     * The badge class of a plugin's state.
     *
     * @param  PluginState|string  $state  The state.
     */
    public static function pluginStateBadge(PluginState|string $state): string
    {
        return match ($state) {
            PluginState::InUse => 'bg-success-lt',
            PluginState::Closing, PluginState::HistoryOnly => 'bg-warning-lt',
            default => 'bg-secondary-lt',
        };
    }

    /**
     * What kind of fault a plugin had.
     *
     * @param  PluginFaultKind|string  $kind  The kind.
     */
    public static function faultKind(PluginFaultKind|string $kind): string
    {
        return match ($kind) {
            PluginFaultKind::Threw => 'Failed',
            PluginFaultKind::TimedOut => 'Timed out',
            PluginFaultKind::Nonsense => 'Answered nonsense',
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
            Channel::Text => 'Text message',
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
