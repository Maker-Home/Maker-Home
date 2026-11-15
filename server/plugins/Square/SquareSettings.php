<?php

declare(strict_types=1);

namespace Plugins\Square;

use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\PaymentFields;
use App\Support\Refusal;

/**
 * The plugin's settings as saved, read and checked once for each call (docs/design.md INT-6): the
 * seller's access token, the application's id that the payment form is loaded under, the location its
 * payments are taken at, whether it is Square's sandbox, the API version every call names, the webhook subscription's signature key and
 * notification address, and the locations whose register payments are read in. Nothing here comes from
 * Laravel's configuration or the environment.
 *
 * A setting that is not set, or is not of the form Square gives it, is a refusal that names the setting
 * and never its value. Neither secret is ever shown in a dump.
 *
 * The API version has no default, and none is written in code: it is the version Square shows for the
 * application on its Credentials page, which the plugin's install notes say to set, and the plugin
 * calls nothing until it is set, nor is it put in use (its manifest marks it as needed). A
 * version is the form Square gives one, four digits, two and two, joined by dashes.
 */
final readonly class SquareSettings
{
    /** What an access token looks like. */
    private const string ACCESS_TOKEN = '/^[A-Za-z0-9_-]{20,250}$/';

    /** What an application's id looks like; a sandbox application's begins sandbox-. */
    private const string APPLICATION_ID = '/^(sandbox-)?sq0id[a-z]-[A-Za-z0-9_-]{8,100}$/';

    /** What a location's id looks like. */
    public const string LOCATION_ID = '/^[A-Za-z0-9]{6,40}$/';

    /** What an API version looks like: four digits, two and two, joined by dashes. */
    private const string SQUARE_VERSION = '/^\d{4}-\d{2}-\d{2}\z/';

    /** What a webhook subscription's signature key looks like. */
    private const string SIGNATURE_KEY = '/^[A-Za-z0-9_-]{10,250}$/';

    /**
     * @param  ?string  $accessToken  The seller's access token.
     * @param  ?string  $applicationId  The application's id.
     * @param  ?string  $locationId  The location payments are taken at.
     * @param  bool  $sandbox  Whether every call goes to Square's sandbox.
     * @param  ?string  $signatureKey  The webhook subscription's signature key.
     * @param  ?string  $notificationUrl  The webhook subscription's notification address, exactly as Square holds it.
     * @param  list<string>  $registerLocationIds  The locations whose payments are read in; the payments location when none is set.
     * @param  bool  $registerLocationsReadable  Whether every register location set is of a location id's form.
     * @param  ?string  $squareVersion  The API version every call names in its `Square-Version` header.
     */
    private function __construct(
        #[\SensitiveParameter] public ?string $accessToken,
        public ?string $applicationId,
        public ?string $locationId,
        public bool $sandbox,
        #[\SensitiveParameter] public ?string $signatureKey,
        public ?string $notificationUrl,
        public array $registerLocationIds,
        public bool $registerLocationsReadable,
        public ?string $squareVersion,
    ) {}

    /**
     * Read the settings as saved.
     *
     * @param  PluginSettings  $settings  The plugin's settings.
     */
    public static function read(PluginSettings $settings): self
    {
        $locations = [];
        $readable = true;
        foreach (explode(',', (string) $settings->text('registerLocationIds')) as $location) {
            $location = trim($location);
            if ($location === '') {
                continue;
            }
            if (preg_match(self::LOCATION_ID, $location) !== 1) {
                $readable = false;

                continue;
            }
            $locations[] = $location;
        }

        return new self(
            self::filled($settings->text('accessToken')),
            self::filled($settings->text('applicationId')),
            self::filled($settings->text('locationId')),
            $settings->boolean('sandbox') ?? false,
            self::filled($settings->text('signatureKey')),
            self::filled($settings->text('notificationUrl')),
            array_values(array_unique($locations)),
            $readable,
            self::filled($settings->text('squareVersion')),
        );
    }

    /**
     * Why Square cannot be called with these settings, or null when it can: an access token, an
     * application's id of the same kind of account as the sandbox setting says, a location and the API
     * version.
     */
    public function callRefusal(): ?Refusal
    {
        if ($this->accessToken === null || preg_match(self::ACCESS_TOKEN, $this->accessToken) !== 1) {
            return self::unset('accessToken', 'The access token is not set, or is not one of Square\'s.');
        }
        if ($this->applicationId === null || preg_match(self::APPLICATION_ID, $this->applicationId) !== 1) {
            return self::unset('applicationId', 'The application id is not set, or is not one of Square\'s, which begin sq0id.');
        }
        if (str_starts_with($this->applicationId, 'sandbox-') !== $this->sandbox) {
            return self::unset('sandbox', $this->sandbox ? 'The sandbox is on, and the application id is not a sandbox application\'s.' : 'The application id is a sandbox application\'s, and the sandbox is off.');
        }
        if ($this->locationId === null || preg_match(self::LOCATION_ID, $this->locationId) !== 1) {
            return self::unset('locationId', 'The location id is not set, or is not a location\'s id.');
        }
        if ($this->squareVersion === null || preg_match(self::SQUARE_VERSION, $this->squareVersion) !== 1) {
            return self::unset('squareVersion', 'The API version is not set, or is not of the form Square gives a version.');
        }

        return null;
    }

    /**
     * Why no notification can be proven with these settings, or null when one can: a signature key and
     * the notification address it signs with.
     */
    public function notificationRefusal(): ?string
    {
        if ($this->signatureKey === null || preg_match(self::SIGNATURE_KEY, $this->signatureKey) !== 1) {
            return 'The signature key is not set in the plugin\'s settings, or is not one of Square\'s.';
        }
        if ($this->notificationUrl === null || ! PaymentFields::isAddress($this->notificationUrl)) {
            return 'The notification address is not set in the plugin\'s settings, or is not an HTTPS address.';
        }

        return null;
    }

    /**
     * The locations whose payments are read in: those set, else the payments location.
     *
     * @return list<string>
     */
    public function readLocations(): array
    {
        return $this->registerLocationIds !== [] ? $this->registerLocationIds : ($this->locationId === null ? [] : [$this->locationId]);
    }

    /**
     * Every location the settings name: the payments location first, then those whose payments are read
     * in, each once. Its payouts are read for each, and its own charges looked for in each.
     *
     * @return list<string>
     */
    public function everyLocation(): array
    {
        return array_values(array_unique([...($this->locationId === null ? [] : [$this->locationId]), ...$this->readLocations()]));
    }

    /**
     * The settings without the secrets, for a dump.
     *
     * @return array<string, string|bool|list<string>|null>
     */
    public function __debugInfo(): array
    {
        return ['applicationId' => $this->applicationId, 'locationId' => $this->locationId, 'sandbox' => $this->sandbox, 'notificationUrl' => $this->notificationUrl, 'registerLocationIds' => $this->registerLocationIds, 'squareVersion' => $this->squareVersion];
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
