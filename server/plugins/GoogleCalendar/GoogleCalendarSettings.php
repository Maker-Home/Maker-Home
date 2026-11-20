<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendar;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read and checked once for each call (docs/design.md INT-6): the whole
 * JSON key file of a Google Cloud service account, and the ID of the one calendar it writes to. Nothing here
 * comes from Laravel's configuration or the environment.
 *
 * Of the key file, only its `type`, `client_email`, `private_key` and `private_key_id` are read. Its
 * `token_uri` and every other address it holds are never read: the plugin calls Google's fixed addresses
 * alone. A setting that is not set, or is not of the form Google gives it, is a refusal with code
 * `unavailable` that names the setting and never its value. The private key is never shown in a dump.
 */
final readonly class GoogleCalendarSettings
{
    /** What an address of a service account, and a calendar's ID, look like. */
    public const string ADDRESS = '/^[A-Za-z0-9._%+-]{1,200}@[A-Za-z0-9.-]{1,200}$/';

    /** What the id of a key looks like, which Google names in the key file. */
    private const string KEY_ID = '/^[A-Za-z0-9_-]{1,200}$/';

    /**
     * @param  ?string  $clientEmail  The service account's address; null where the key is not taken.
     * @param  ?string  $privateKey  The service account's private key, in PEM; null where the key is not taken.
     * @param  ?string  $privateKeyId  The id of that key, which the token names; null where the key is not taken.
     * @param  ?string  $calendarId  The calendar's ID; null where it is not taken.
     * @param  ?Refusal  $refusal  Why Google cannot be called with these settings; null where it can.
     */
    private function __construct(
        public ?string $clientEmail,
        #[\SensitiveParameter] public ?string $privateKey,
        public ?string $privateKeyId,
        public ?string $calendarId,
        private ?Refusal $refusal,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $calendarId = self::filled($settings->text('calendarId'));
        $calendarTaken = $calendarId !== null && preg_match(self::ADDRESS, $calendarId) === 1 ? $calendarId : null;
        $key = self::key($settings->text('serviceAccountKey'));
        if (! is_array($key)) {
            return new self(null, null, null, $calendarTaken, self::unset('serviceAccountKey', $key));
        }
        if ($calendarTaken === null) {
            return new self($key['clientEmail'], $key['privateKey'], $key['privateKeyId'], null, self::unset('calendarId', 'The calendar ID is not set, or is not a calendar\'s ID, such as abc123@group.calendar.google.com.'));
        }

        return new self($key['clientEmail'], $key['privateKey'], $key['privateKeyId'], $calendarTaken, null);
    }

    /**
     * Why Google cannot be called with these settings, or null when it can.
     */
    public function callRefusal(): ?Refusal
    {
        return $this->refusal;
    }

    /**
     * The settings without the private key, for a dump.
     *
     * @return array{clientEmail: ?string, privateKeyId: ?string, calendarId: ?string}
     */
    public function __debugInfo(): array
    {
        return ['clientEmail' => $this->clientEmail, 'privateKeyId' => $this->privateKeyId, 'calendarId' => $this->calendarId];
    }

    /**
     * The parts of the key file the plugin uses, or why it is not taken, in words that hold nothing of it.
     *
     * @param  ?string  $saved  The key file as saved.
     * @return array{clientEmail: string, privateKey: string, privateKeyId: string}|string
     */
    private static function key(#[\SensitiveParameter] ?string $saved): array|string
    {
        $saved = self::filled($saved);
        if ($saved === null) {
            return 'The service account\'s key is not set.';
        }
        try {
            $file = json_decode($saved, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'The service account\'s key is not JSON. Paste the whole key file, as Google downloads it.';
        }
        if (! is_array($file) || ($file['type'] ?? null) !== 'service_account') {
            return 'The service account\'s key is not the JSON key file of a service account. Paste the whole key file, as Google downloads it.';
        }
        $email = $file['client_email'] ?? null;
        if (! is_string($email) || preg_match(self::ADDRESS, $email) !== 1) {
            return 'The service account\'s key holds no address of a service account.';
        }
        $keyId = $file['private_key_id'] ?? null;
        if (! is_string($keyId) || preg_match(self::KEY_ID, $keyId) !== 1) {
            return 'The service account\'s key holds no key id.';
        }
        $privateKey = $file['private_key'] ?? null;
        if (! is_string($privateKey) || openssl_pkey_get_private($privateKey) === false) {
            // OpenSSL keeps an error queue of its own; it is emptied so that nothing of the key lingers there.
            while (openssl_error_string() !== false) {
            }

            return 'The service account\'s key holds no private key that can be read.';
        }

        return ['clientEmail' => $email, 'privateKey' => $privateKey, 'privateKeyId' => $keyId];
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
