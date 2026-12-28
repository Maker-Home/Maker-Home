<?php

declare(strict_types=1);

namespace Plugins\Twilio\Tests;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Support\Integrations\MemoryPluginCache;
use App\Support\Integrations\PluginManifest;
use Plugins\Twilio\CallSignature;
use Plugins\Twilio\KeptCall;
use Plugins\Twilio\TwilioApi;
use Plugins\Twilio\TwilioCall;
use Plugins\Twilio\TwilioPlugin;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\Integrations\RecordingTextReplies;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;

/**
 * The Twilio plugin as a test drives it: made as the registry makes it, with complete settings unless a
 * test changes them, its store and its memory in memory, Twilio's REST API recorded, and the core's takers
 * of delivery reports and of replies in memory; and calls posted as Twilio's pages document them, a form
 * signed over the address and every field.
 */
final class TwilioHarness
{
    /** The plugin's own address for Twilio's calls, as it is given to Twilio, with the fragment for retries. */
    public const string CALL_URL = 'https://server.example.org:8443/api/v1/incomingWebhooks/twilioPluginId#rc=3&rp=5xx,ct,rt';

    /** The account's primary token, which signs calls; a test looks for it where it must not be. */
    public const string AUTH_TOKEN = 'aUtHtOkEnOfTheAccount0123456789ab';

    /** A number people reply from. */
    public const string PHONE = '+15550104478';

    /** Twilio's REST API, recorded. */
    public readonly RecordedTwilio $twilio;

    /** The core's taker of delivery reports. */
    public readonly RecordingDeliveryReports $reports;

    /** The core's taker of replies. */
    public readonly RecordingTextReplies $replies;

    /** The plugin's own store. */
    public readonly MemoryPluginStore $store;

    /** The plugin's own memory, which lasts the test. */
    public readonly MemoryPluginCache $cache;

    /** The log. */
    public readonly MemoryLogger $log;

    /**
     * Everything the plugin is given, fresh.
     */
    public function __construct()
    {
        $this->twilio = new RecordedTwilio;
        $this->reports = new RecordingDeliveryReports;
        $this->replies = new RecordingTextReplies;
        $this->store = new MemoryPluginStore;
        $this->cache = new MemoryPluginCache;
        $this->log = new MemoryLogger;
    }

    /**
     * Complete settings, as an admin saves them, with the account's token signing calls.
     *
     * @return array<string, string|int>
     */
    public static function settings(): array
    {
        return [
            'accountSid' => RecordedTwilio::ACCOUNT,
            'apiKeySid' => RecordedTwilio::KEY_SID,
            'apiKeySecret' => RecordedTwilio::KEY_SECRET,
            'messagingServiceSid' => RecordedTwilio::SERVICE,
            'webhookUrl' => self::CALL_URL,
            'signingSecret' => self::AUTH_TOKEN,
            'validitySeconds' => 3600,
        ];
    }

    /**
     * The plugin, with the settings changed as given and its manifest's defaults: a null value is a setting left unset.
     *
     * @param  array<string, string|int|null>  $changes  The settings to change.
     * @param  \DateTimeImmutable  $now  The time its clock shows.
     */
    public function plugin(array $changes = [], \DateTimeImmutable $now = new \DateTimeImmutable('@1800000000')): TwilioPlugin
    {
        $settings = array_filter([...self::settings(), ...$changes], static fn (string|int|null $value): bool => $value !== null);

        return new TwilioPlugin(
            new PluginContext('Twilio', new PluginSettings($settings, PluginManifest::read((string) file_get_contents(dirname(__DIR__).'/manifest.json'), 'Twilio')->defaults()), $this->store, $this->cache),
            new TwilioApi($this->twilio->http),
            $this->reports,
            $this->replies,
            new StoppedClock($now),
            $this->log,
        );
    }

    /**
     * A text's delivery state, as Twilio posts it to the status callback.
     *
     * @param  string  $messageSid  The message's id.
     * @param  string  $status  Its status.
     * @param  ?string  $errorCode  Its error code, where it carries one.
     * @param  ?string  $to  The number it was sent to; null for a state that carries none.
     * @return array<string, string> The form's fields.
     */
    public static function state(string $messageSid, string $status, ?string $errorCode = null, ?string $to = RecordedTwilio::MOBILE): array
    {
        return array_filter([
            'AccountSid' => RecordedTwilio::ACCOUNT,
            'ApiVersion' => '2010-04-01',
            'ErrorCode' => $errorCode,
            'From' => '+15017250604',
            'MessageSid' => $messageSid,
            'MessageStatus' => $status,
            'MessagingServiceSid' => RecordedTwilio::SERVICE,
            'SmsSid' => $messageSid,
            'SmsStatus' => $status,
            'To' => $to,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * An incoming message, as Twilio posts it to the service's address for incoming messages.
     *
     * @param  string  $from  The number it came from.
     * @param  string  $body  What the person wrote.
     * @param  string  $messageSid  The message's id.
     * @param  ?string  $optOutType  What Advanced Opt-Out says it is, where it is on.
     * @return array<string, string> The form's fields.
     */
    public static function message(string $from, string $body, string $messageSid, ?string $optOutType = null): array
    {
        return array_filter([
            'AccountSid' => RecordedTwilio::ACCOUNT,
            'ApiVersion' => '2010-04-01',
            'Body' => $body,
            'From' => $from,
            'FromCity' => 'SPRINGFIELD',
            'FromCountry' => 'US',
            'FromState' => 'IL',
            'FromZip' => '62701',
            'MessageSid' => $messageSid,
            'MessagingServiceSid' => RecordedTwilio::SERVICE,
            'NumMedia' => '0',
            'NumSegments' => '1',
            'OptOutType' => $optOutType,
            'SmsMessageSid' => $messageSid,
            'SmsSid' => $messageSid,
            'SmsStatus' => 'received',
            'To' => '+15017250604',
            'ToCountry' => 'US',
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * A call as it arrives at the door, a form signed as Twilio signs it.
     *
     * @param  array<string, string>  $fields  The form's fields.
     * @param  \DateTimeImmutable  $at  When it arrives.
     * @param  ?string  $secret  The secret it is signed with; the account's token when null.
     * @param  array<string, string>  $headers  More headers, by lower-case name.
     * @param  string  $algorithm  The hash it is signed with.
     */
    public static function call(array $fields, \DateTimeImmutable $at, ?string $secret = null, array $headers = [], string $algorithm = 'sha1'): IncomingWebhook
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            $pairs[] = [$name, $value];
        }
        $url = explode('#', self::CALL_URL)[0];

        return new IncomingWebhook(http_build_query($fields), 'application/x-www-form-urlencoded', [
            'x-twilio-signature' => CallSignature::of($url, $pairs, $secret ?? self::AUTH_TOKEN, $algorithm),
            'user-agent' => 'TwilioProxy/1.1',
            ...$headers,
        ], $at);
    }

    /**
     * A call as it is stored: what is kept of its body, its type, and no headers.
     *
     * @param  IncomingWebhook  $call  The call as it arrived.
     */
    public static function stored(IncomingWebhook $call): IncomingWebhook
    {
        return new IncomingWebhook(KeptCall::of(TwilioCall::read($call->body)), $call->contentType, [], $call->receivedAt, 'StoredCallRow00000000001');
    }
}
