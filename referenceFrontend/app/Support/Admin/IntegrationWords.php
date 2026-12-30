<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Audience;
use App\ApiClient\Capability;
use App\ApiClient\Channel;
use App\ApiClient\HookName;
use App\ApiClient\ImportRunState;
use App\ApiClient\ImportRunType;
use App\ApiClient\IncomingWebhookState;
use App\ApiClient\PluginFaultType;
use App\ApiClient\PluginSetting;
use App\ApiClient\PluginSettings;
use App\ApiClient\PluginSettingType;
use App\ApiClient\PluginState;
use App\ApiClient\Timing;
use App\ApiClient\WebhookDeliveryState;
use App\Enums\Tone;
use App\Http\Controllers\Admin\Plugins\ChangePluginSettings;

/**
 * The words the plugins, hooks, notifications and imports screens show for the catalogues' values,
 * in plain words for an admin who has never seen the code. A value this
 * frontend's client does not know, which a newer server may send, is shown in words made from its text,
 * never as the code value.
 */
final readonly class IntegrationWords
{
    /** What a payment plugin can do, by the value the API sends. */
    private const array PAYMENT_ABILITIES = [
        'chargesPaymentMethods' => 'Charges a saved payment method while the payer is away, as for a renewal',
        'listsSavedMethods' => 'Brings in the saved payment methods already in its account',
        'authorizesWithoutCapture' => 'Sets an amount aside on a card and charges it later',
        'refundsInPart' => 'Refunds part of a payment',
        'bankDebit' => 'Takes payments from a bank account',
        'importsSavedMethods' => 'Takes over saved payment methods from another payment company',
        'reportsSettlements' => 'Reports its payouts and fees',
        'reportsDisputes' => 'Reports disputed payments',
        'updatesExpiredCards' => 'Keeps a saved card working when the card is renewed',
        'reportsSubscriptions' => 'Reports the subscriptions it runs itself',
        'cancelsSubscriptions' => 'Cancels a subscription it runs itself',
        'reportsExternalPayments' => 'Reports sales taken outside MakerHome, such as at its register',
        'reportsTransactions' => 'Lists its charges and refunds one by one',
    ];

    /** What a messages plugin can do, by the value the API sends. */
    private const array MESSAGE_ABILITIES = [
        'carriesEmail' => 'Sends email',
        'carriesText' => 'Sends text messages',
        'carriesChat' => 'Sends chat messages',
        'postsToDestinations' => 'Posts to a shared channel or a mailing list',
        'reportsDeliveries' => 'Reports bounces and complaints',
        'findsAccountByEmail' => 'Finds a person\'s account by their email address',
    ];

    /** What an import plugin can do, by the value the API sends. */
    private const array IMPORT_ABILITIES = [
        'readsPeople' => 'Reads people',
        'readsMemberships' => 'Reads memberships',
        'readsInvoices' => 'Reads invoices',
        'readsPayments' => 'Reads payments',
        'readsEvents' => 'Reads sessions',
        'readsLists' => 'Reads mailing lists',
        'readsChangesSince' => 'Can read only what changed since the last run',
    ];

    /** What a backup plugin can do, by the value the API sends. */
    private const array BACKUP_ABILITIES = [
        'downloads' => 'Downloads a backup, to test a restore',
        'lists' => 'Lists the backups it keeps',
        'removes' => 'Deletes old backups',
    ];

    /** What an accounting plugin can do, by the value the API sends (PAY-15, QBO-8, QBO-9). */
    private const array ACCOUNTING_ABILITIES = [
        'reconcilesFeed' => 'Matches what a payment company wrote in the books to the ledger',
        'reportsBalances' => 'Reads each clearing account\'s balance in the books',
    ];

    /**
     * A capability, as what a plugin of it does: a key this client does not know, such as
     * `calendarInterface`, reads "Calendar", and a plugin with none, which only adds a check to access,
     * reads so.
     *
     * @param  Capability|string|null  $capability  The capability, or a value the client does not know; null for a plugin with none.
     */
    public static function capability(Capability|string|null $capability): string
    {
        return match ($capability) {
            null => 'Adds a check to access',
            Capability::PaymentInterface => 'Payments',
            Capability::MessageTransportInterface => 'Messages',
            Capability::SessionPublisherInterface => 'Event listings',
            Capability::ImportSourceInterface => 'Import',
            Capability::StorageInterface => 'Stored files',
            Capability::ChallengeInterface => 'CAPTCHA',
            Capability::BackupDestinationInterface => 'Backups',
            Capability::LearningInterface => 'Programs',
            Capability::AccessControllerInterface => 'Door system',
            Capability::AccountingExporterInterface => 'Accounting',
            Capability::AgreementSignerInterface => 'Agreement signing',
            default => Words::of((string) preg_replace('/Interface$/', '', $capability)),
        };
    }

    /**
     * What a plugin was asked to do when it faulted, from the fault's `action`, `<capability>.<call>`:
     * what the plugin does, then the call, so `messageTransportInterface.send` reads "Messages, send".
     * An action with no capability before its call is the call alone, and an empty one is "Not recorded".
     *
     * @param  string  $action  The action, as the API sent it.
     */
    public static function action(string $action): string
    {
        if ($action === '') {
            return 'Not recorded';
        }
        $dot = strrpos($action, '.');
        if ($dot === false) {
            return Words::of($action);
        }
        $capability = substr($action, 0, $dot);
        $call = substr($action, $dot + 1);
        $doing = self::capability(Capability::tryFrom($capability) ?? $capability);

        return $call === '' ? $doing : $doing.', '.lcfirst(Words::of($call));
    }

    /**
     * A plugin's state, On or Off (INT-15).
     *
     * @param  PluginState|string  $state  The state, or a value the client does not know.
     */
    public static function pluginState(PluginState|string $state): string
    {
        return match ($state) {
            PluginState::InUse => 'On',
            PluginState::Off => 'Off',
            default => Words::of($state),
        };
    }

    /**
     * What a plugin's state means, for the person switching it to that state (INT-15).
     *
     * @param  PluginState  $state  The state.
     */
    public static function pluginStateMeaning(PluginState $state): string
    {
        return match ($state) {
            PluginState::InUse => 'It does its work and takes calls.',
            PluginState::Off => 'It stops at once: nothing is sent to it and it takes no calls. Its settings and records are kept.',
        };
    }

    /**
     * The sentence a page says once a plugin's state was changed (INT-15).
     *
     * @param  PluginState  $state  The state it is now in.
     */
    public static function pluginStateDone(PluginState $state): string
    {
        return match ($state) {
            PluginState::InUse => 'The plugin is now on.',
            PluginState::Off => 'The plugin is now off.',
        };
    }

    /**
     * One thing a plugin can do beyond the basics of its type (INT-4), in a few plain words, or null for
     * one only a developer needs. The same value can mean different things for two types, so the type is
     * given too; a value with no words here reads as its text does.
     *
     * @param  Capability|string|null  $capability  The plugin's type; null for a plugin with none.
     * @param  string  $ability  The value the API sent.
     */
    public static function ability(Capability|string|null $capability, string $ability): ?string
    {
        if (in_array($ability, ['verifiesWithSender', 'respondsWithBody'], true)) {
            return null;
        }
        if ($ability === 'reportsStatus') {
            return 'Tells you a few things about itself on this page';
        }
        if ($ability === 'addsAccessRule') {
            return 'Adds a check to access';
        }
        if ($ability === 'connectsWithOAuth') {
            return 'Connects by signing in at its company, with Connect on this page';
        }
        $words = match ($capability) {
            Capability::PaymentInterface => self::PAYMENT_ABILITIES[$ability] ?? null,
            Capability::MessageTransportInterface => self::MESSAGE_ABILITIES[$ability] ?? null,
            Capability::ImportSourceInterface => self::IMPORT_ABILITIES[$ability] ?? null,
            Capability::ChallengeInterface => $ability === 'passesWithoutAsking' ? 'Asked on every public sign-in and checkout, and lets most people through without asking them anything' : null,
            Capability::BackupDestinationInterface => self::BACKUP_ABILITIES[$ability] ?? null,
            Capability::StorageInterface => $ability === 'lists' ? 'Lists the files it keeps' : null,
            Capability::AccountingExporterInterface => self::ACCOUNTING_ABILITIES[$ability] ?? null,
            default => null,
        };

        return $words ?? Words::of($ability);
    }

    /**
     * Why a plugin that does not fit is not used here, in short: "No dev mode" for one held back only
     * because this is a development site, "No dev mode available" on its own page, and "Not used" for any
     * other reason, which its page gives whole.
     *
     * @param  PluginSettings  $plugin  The settings section of the plugin, which does not fit.
     * @param  bool  $onItsPage  Whether the words stand on the plugin's own page, where there is room to say more.
     */
    public static function notUsed(PluginSettings $plugin, bool $onItsPage = false): string
    {
        if (! $plugin->noDevelopmentMode) {
            return 'Not used';
        }

        return $onItsPage ? 'No dev mode available' : 'No dev mode';
    }

    /**
     * How this site uses a plugin that fits, in short, for the list of plugins: "Dev mode" for one a
     * development site uses in its dev mode, and null for any other.
     *
     * @param  PluginSettings  $plugin  The settings section of the plugin.
     */
    public static function siteUse(PluginSettings $plugin): ?string
    {
        return $plugin->devMode ? 'Dev mode' : null;
    }

    /**
     * What its dev mode is, for the plugin's own page after "Dev mode:"; null for a plugin used as on any
     * site. Its manifest's words on which credentials to give it, where it has them; otherwise the
     * description of the setting the site decides for it; otherwise, for an import source, which only ever
     * reads, that it only reads.
     *
     * @param  PluginSettings  $plugin  The settings section of the plugin.
     * @param  Capability|string|null  $capability  The type of work it does, or a value the client does not know; null for a plugin with none.
     */
    public static function devModeWords(PluginSettings $plugin, Capability|string|null $capability): ?string
    {
        if (! $plugin->devMode) {
            return null;
        }
        if ($plugin->devModeCredentials !== null) {
            return $plugin->devModeCredentials;
        }
        foreach ($plugin->settings as $setting) {
            if (! $setting->changeable) {
                return $setting->description;
            }
        }

        return $capability === Capability::ImportSourceInterface ? 'It only reads, and changes nothing at the outside system.' : null;
    }

    /**
     * A plugin's setting as its page shows it, read-only: a key (a secret setting) only as Set or Not set,
     * since it is never shown; a yes or no as Yes or No; anything else as it was set; Not set where it
     * holds nothing.
     *
     * @param  PluginSetting  $setting  The setting, as the plugin's answer gives it.
     */
    public static function settingValue(PluginSetting $setting): string
    {
        if ($setting->secret) {
            return $setting->hasValue ? 'Set' : 'Not set';
        }
        $value = $setting->value;
        if ($value === null || $value === '') {
            return 'Not set';
        }
        if (is_bool($value) || ChangePluginSettings::fieldType($setting) === PluginSettingType::Boolean) {
            return in_array($value, [true, 1, '1', 'true'], true) ? 'Yes' : 'No';
        }

        return (string) $value;
    }

    /**
     * The tone of a plugin's state.
     */
    public static function pluginStateTone(PluginState|string $state): Tone
    {
        return match ($state) {
            PluginState::InUse => Tone::Success,
            default => Tone::Neutral,
        };
    }

    /**
     * What type of fault a plugin had.
     */
    public static function faultType(PluginFaultType|string $type): string
    {
        return match ($type) {
            PluginFaultType::Threw => 'Error',
            PluginFaultType::TimedOut => 'Timed out',
            PluginFaultType::Nonsense => 'Invalid response',
            default => Words::of($type),
        };
    }

    /**
     * A hook of the catalogue (INT-7) in words: `membership.planChanged` reads "Membership plan changed".
     * The name itself stays beside it on the pages, since the system that receives it reads that.
     *
     * @param  HookName|string  $hook  The hook, or a name the client does not know.
     */
    public static function hook(HookName|string $hook): string
    {
        $name = $hook instanceof HookName ? $hook->value : $hook;

        return Words::of(str_replace('.', ' ', $name));
    }

    /**
     * The hooks an outgoing webhook is told about, in words: the first two, then how many more.
     *
     * @param  list<HookName|string>  $hooks  The hooks.
     */
    public static function hookSummary(array $hooks): string
    {
        $named = array_map(self::hook(...), array_slice($hooks, 0, 2));
        $more = count($hooks) - count($named);

        return match (true) {
            $named === [] => 'Nothing',
            $more > 0 => implode(', ', $named).' and '.$more.' more',
            default => implode(' and ', $named),
        };
    }

    /**
     * The reply an outgoing webhook's address last gave, in words with its number: "OK (200)", or "No
     * reply" where there was none.
     *
     * @param  int|null  $status  The HTTP status it answered with.
     */
    public static function reply(?int $status): string
    {
        if ($status === null) {
            return 'No response';
        }
        $words = match (true) {
            $status === 404 => 'Not found',
            $status === 401, $status === 403 => 'Forbidden',
            $status === 408, $status === 504 => 'Timed out',
            $status === 429 => 'Too many requests',
            $status >= 200 && $status < 300 => 'OK',
            $status >= 300 && $status < 400 => 'Redirected',
            $status >= 400 && $status < 500 => 'Rejected',
            default => 'Server error',
        };

        return $words.' ('.$status.')';
    }

    /**
     * A hook's name as the API wrote it.
     *
     * @param  HookName|string  $hook  The hook, or a name the client does not know.
     */
    public static function hookName(HookName|string $hook): string
    {
        return $hook instanceof HookName ? $hook->value : $hook;
    }

    /**
     * Where a delivery to an outgoing webhook stands.
     */
    public static function deliveryState(WebhookDeliveryState|string $state): string
    {
        return match ($state) {
            WebhookDeliveryState::Waiting => 'Waiting',
            WebhookDeliveryState::Delivered => 'Delivered',
            WebhookDeliveryState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * Where a stored incoming webhook stands.
     */
    public static function incomingState(IncomingWebhookState|string $state): string
    {
        return match ($state) {
            IncomingWebhookState::Waiting => 'Waiting',
            IncomingWebhookState::Processed => 'Processed',
            IncomingWebhookState::Failed => 'Failed',
            IncomingWebhookState::Refused => 'Rejected',
            default => Words::of($state),
        };
    }

    /**
     * The type of record an import could not match, in words: `people` reads "Person".
     *
     * @param  string  $type  The type as the API wrote it.
     */
    public static function importType(string $type): string
    {
        return match ($type) {
            'people' => 'Person',
            'households' => 'Household',
            'memberships' => 'Membership',
            'invoices' => 'Invoice',
            'payments' => 'Payment',
            'refunds' => 'Refund',
            'events' => 'Event',
            'registrations' => 'Registration',
            'groups' => 'Group',
            'plans' => 'Plan',
            'programs' => 'Program',
            'legacySubscriptions' => 'Legacy subscription',
            default => Words::of($type),
        };
    }

    /**
     * A field that differs between a record here and the source, as a line of an import run names it, in the
     * record's own words: `startsAt` reads "Start", and a field with no words of its own reads as its name in
     * sentence case.
     *
     * @param  string  $field  The field as the API wrote it.
     */
    public static function differenceField(string $field): string
    {
        return match ($field) {
            'startsAt' => 'Start',
            'endsAt' => 'End',
            'dueOn' => 'Due',
            'receivedOn' => 'Received',
            'legalName' => 'Legal name',
            'memberPrice' => "Member's price",
            'nonmemberPrice' => "Nonmember's price",
            'accessCard' => 'First access card',
            'secondAccessCard' => 'Second access card',
            default => Words::of($field),
        };
    }

    /**
     * An import run's type: one that reads the whole source, or what changed since a moment.
     */
    public static function importRunType(ImportRunType|string $type): string
    {
        return match ($type) {
            ImportRunType::Full => 'Full',
            ImportRunType::Incremental => 'Incremental',
            default => Words::of($type),
        };
    }

    /**
     * Where an import run stands.
     */
    public static function importState(ImportRunState|string $state): string
    {
        return match ($state) {
            ImportRunState::Waiting => 'Waiting',
            ImportRunState::Running => 'Running',
            ImportRunState::Finished => 'Finished',
            ImportRunState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a state that is done well, done badly or not done yet.
     */
    public static function stateTone(WebhookDeliveryState|IncomingWebhookState|ImportRunState|string $state): Tone
    {
        return match ($state) {
            WebhookDeliveryState::Delivered, IncomingWebhookState::Processed, ImportRunState::Finished => Tone::Success,
            WebhookDeliveryState::Failed, IncomingWebhookState::Failed, IncomingWebhookState::Refused, ImportRunState::Failed => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /**
     * A channel a notification goes by.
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
     */
    public static function timing(Timing|string $timing): string
    {
        return match ($timing) {
            Timing::AtOnce => 'Immediately',
            Timing::DecentHour => 'At a decent hour',
            Timing::DailySummary => 'In a daily summary',
            default => $timing,
        };
    }
}
