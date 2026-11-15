<?php

declare(strict_types=1);

namespace Plugins\Twilio;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read and checked once for each call (docs/design.md INT-6): the
 * account, the API key that sends, the Messaging Service texts are sent from, the plugin's own address
 * for Twilio's calls, the secret those calls are signed with and, where it is a signing key of the
 * account's own, that key's id, and how long a text may wait at Twilio. Nothing here comes from
 * Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form Twilio gives it, is a refusal that names the setting
 * and never its value. Neither secret is ever shown in a dump.
 */
final readonly class TwilioSettings
{
    /** What an account's id looks like. */
    public const string ACCOUNT_SID = '/^AC[0-9a-fA-F]{32}$/';

    /** What a Messaging Service's id looks like. */
    public const string SERVICE_SID = '/^MG[0-9a-fA-F]{32}$/';

    /** What an API key's id looks like: letters and digits; its exact form is Twilio's. */
    private const string KEY_SID = '/^[A-Za-z0-9]{2,64}$/';

    /** What a signing key's id looks like. */
    private const string SIGNING_KEY_ID = '/^[A-Za-z0-9_-]{1,100}$/';

    /** The seconds a text may wait at Twilio when the setting is empty. */
    public const int DEFAULT_VALIDITY_SECONDS = 14_400;

    /** The fewest seconds Twilio takes as a text's validity. */
    public const int FEWEST_VALIDITY_SECONDS = 1;

    /** The most seconds Twilio takes as a text's validity. */
    public const int MOST_VALIDITY_SECONDS = 36_000;

    /**
     * @param  ?string  $accountSid  The account's id.
     * @param  ?string  $apiKeySid  The API key's id, which opens nothing alone.
     * @param  ?string  $apiKeySecret  The API key's secret.
     * @param  ?string  $messagingServiceSid  The Messaging Service's id.
     * @param  ?string  $callAddress  The plugin's own address for Twilio's calls, as it is given to Twilio.
     * @param  ?string  $signingSecret  The secret Twilio signs its calls with.
     * @param  ?string  $signingKeyId  The id of a signing key of the account's own; null for the account's token.
     * @param  ?int  $validitySeconds  How long a text may wait at Twilio; null when the setting is not
     *                                 1 to {@see MOST_VALIDITY_SECONDS}.
     */
    private function __construct(
        public ?string $accountSid,
        public ?string $apiKeySid,
        #[\SensitiveParameter] public ?string $apiKeySecret,
        public ?string $messagingServiceSid,
        public ?string $callAddress,
        #[\SensitiveParameter] public ?string $signingSecret,
        public ?string $signingKeyId,
        public ?int $validitySeconds,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $validity = $settings->integer('validitySeconds') ?? ($settings->has('validitySeconds') ? 0 : self::DEFAULT_VALIDITY_SECONDS);

        return new self(
            self::filled($settings->text('accountSid')),
            self::filled($settings->text('apiKeySid')),
            self::filled($settings->text('apiKeySecret')),
            self::filled($settings->text('messagingServiceSid')),
            self::filled($settings->text('callAddress')),
            self::filled($settings->text('signingSecret')),
            self::filled($settings->text('signingKeyId')),
            $validity >= self::FEWEST_VALIDITY_SECONDS && $validity <= self::MOST_VALIDITY_SECONDS ? $validity : null,
        );
    }

    /**
     * Why a text cannot be sent with these settings, or null when it can.
     */
    public function sendingRefusal(): ?Refusal
    {
        $faults = $this->sendingFaults();
        $key = array_key_first($faults);

        return $key === null ? null : self::unset($key, $faults[$key]);
    }

    /**
     * What of the settings for sending is missing or of the wrong form, by setting, in words for an admin.
     *
     * @return array<string, string>
     */
    public function sendingFaults(): array
    {
        $faults = [];
        if ($this->accountSid === null || preg_match(self::ACCOUNT_SID, $this->accountSid) !== 1) {
            $faults['accountSid'] = 'The account\'s id is not set, or is not one, which begins AC.';
        }
        if ($this->apiKeySid === null || preg_match(self::KEY_SID, $this->apiKeySid) !== 1) {
            $faults['apiKeySid'] = 'The API key\'s id is not set, or is not one.';
        }
        if ($this->apiKeySecret === null) {
            $faults['apiKeySecret'] = 'The API key\'s secret is not set.';
        }
        if ($this->messagingServiceSid === null || preg_match(self::SERVICE_SID, $this->messagingServiceSid) !== 1) {
            $faults['messagingServiceSid'] = 'The Messaging Service\'s id is not set, or is not one, which begins MG.';
        }
        $address = $this->addressFault();
        if ($address !== null) {
            $faults['callAddress'] = $address;
        }
        if ($this->validitySeconds === null) {
            $faults['validitySeconds'] = 'How long a text may wait is not a whole number of seconds from '.self::FEWEST_VALIDITY_SECONDS.' to '.self::MOST_VALIDITY_SECONDS.'.';
        }

        return $faults;
    }

    /**
     * Why no call can be proven with these settings, or null when one can.
     */
    public function callsRefusal(): ?string
    {
        if ($this->accountSid === null || preg_match(self::ACCOUNT_SID, $this->accountSid) !== 1) {
            return 'The account\'s id is not set in the plugin\'s settings, or is not one.';
        }
        $address = $this->addressFault();
        if ($address !== null) {
            return $address;
        }
        if ($this->signingSecret === null) {
            return 'The secret Twilio signs its calls with is not set in the plugin\'s settings.';
        }
        if ($this->signingKeyId !== null && preg_match(self::SIGNING_KEY_ID, $this->signingKeyId) !== 1) {
            return 'The signing key\'s id in the plugin\'s settings is not one.';
        }

        return null;
    }

    /**
     * The address as Twilio signs it: the setting without its fragment.
     */
    public function signedAddress(): string
    {
        $address = (string) $this->callAddress;
        $at = strpos($address, '#');

        return $at === false ? $address : substr($address, 0, $at);
    }

    /**
     * The settings without the secrets, for a dump.
     *
     * @return array{accountSid: ?string, messagingServiceSid: ?string, signingKeyId: ?string, validitySeconds: ?int}
     */
    public function __debugInfo(): array
    {
        return ['accountSid' => $this->accountSid, 'messagingServiceSid' => $this->messagingServiceSid, 'signingKeyId' => $this->signingKeyId, 'validitySeconds' => $this->validitySeconds];
    }

    /**
     * Why the address for calls is not one Twilio can be given, or null when it is: an https address
     * with a host and no query, since the door refuses a query.
     */
    private function addressFault(): ?string
    {
        $address = $this->signedAddress();
        $parts = $this->callAddress === null ? false : parse_url($address);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['query']) || isset($parts['user']) || filter_var($address, FILTER_VALIDATE_URL) === false) {
            return 'The plugin\'s address for Twilio\'s calls is not set, or is not an https address with no query.';
        }

        return null;
    }

    /**
     * A text that is set and not blank, else null.
     *
     * @param  ?string  $value  The value as saved.
     */
    private static function filled(#[\SensitiveParameter] ?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * The refusal of a setting that is missing or of the wrong form.
     *
     * @param  string  $key  The setting.
     * @param  string  $why  Why, for an admin.
     */
    private static function unset(string $key, string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why.' Set it on the plugin\'s settings.', 'The plugin\'s settings are not complete.', [$key => $why]);
    }
}
